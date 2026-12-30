<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Datasource\EntityInterface;
use DOMDocument;
use DOMElement;
use Laminas\Diactoros\Stream;
use Ramsey\Uuid\Uuid;
use ZipStream\ZipStream;

/**
 * BCF XML 2.1. Stable IDs let a recipient recognise an issue across repeated exports.
 */
final class BcfExport
{
    /**
     * @param iterable<\Cake\Datasource\EntityInterface> $events Annotated comments, in review order.
     * @param array<string, string> $names
     */
    public static function archive(EntityInterface $revision, iterable $events, array $names): Stream
    {
        $stream = fopen('php://temp', 'w+b');
        $zip = new ZipStream(outputStream: $stream, sendHttpHeaders: false, defaultEnableZeroHeader: false);
        $zip->addFile('bcf.version', '<?xml version="1.0" encoding="UTF-8"?>' .
            '<Version VersionId="2.1"><DetailedVersion>2.1</DetailedVersion></Version>');
        $file = basename($revision->storage_path);
        foreach ($events as $event) {
            $index = $event->pin_number;
            $id = Uuid::uuid5($revision->id, 'topic-' . $event->id)->toString();
            $zip->addDirectory($id);
            $viewKey = $event->snapshot_id === $event->id ? 'view' : 'view-' . $event->snapshot_id;
            $view = Uuid::uuid5($id, $viewKey)->toString();
            $anchor = $event->anchor;
            $author = $names[$event->actor_id] ?? $event->actor_id;
            $time = $event->created->format(DATE_ATOM);
            $xml = new DOMDocument('1.0', 'UTF-8');
            $root = $xml->appendChild($xml->createElement('Markup'));
            $topic = self::element($root, 'Topic');
            $topic->setAttribute('Guid', $id);
            $topic->setAttribute('TopicType', 'Issue');
            $topic->setAttribute('TopicStatus', $event->resolved ? 'Closed' : 'Open');
            $label = sprintf('%s · R%02d · #%d', $file, $revision->number, $index);
            self::element($topic, 'Title', $label . ' · ' . mb_substr(strtok($event->comment, "\r\n"), 0, 100));
            self::element($topic, 'Index', (string)$index);
            self::element($topic, 'CreationDate', $time);
            self::element($topic, 'CreationAuthor', $author);
            if ($event->changed_at) {
                self::element($topic, 'ModifiedDate', $event->changed_at->format(DATE_ATOM));
                self::element($topic, 'ModifiedAuthor', $author);
            }
            $model = isset($anchor['point']);
            $location = $model ? 'IFC (m) · ' . implode(', ', $anchor['point']) : sprintf(
                'Page %d · X %.3f%% · Y %.3f%% (top left)',
                $anchor['page'],
                $anchor['x'] * 100,
                $anchor['y'] * 100,
            );
            self::element($topic, 'Description', $label . "\n" . $location . "\n\n" . $event->comment);
            $comment = self::element($root, 'Comment');
            $comment->setAttribute('Guid', Uuid::uuid5($id, 'comment')->toString());
            self::element($comment, 'Date', $time);
            self::element($comment, 'Author', $author);
            self::element($comment, 'Comment', $event->comment);
            foreach ($event->replies as $reply) {
                $response = self::element($root, 'Comment');
                $response->setAttribute('Guid', Uuid::uuid5($id, 'reply-' . $reply->id)->toString());
                self::element($response, 'Date', $reply->created->format(DATE_ATOM));
                self::element($response, 'Author', $names[$reply->actor_id] ?? $reply->actor_id);
                self::element($response, 'Comment', $reply->comment);
            }
            if ($model || $event->snapshot) {
                self::element($comment, 'Viewpoint')->setAttribute('Guid', $view);
                $entry = self::element($root, 'Viewpoints');
                $entry->setAttribute('Guid', $view);
                if ($model) {
                    self::element($entry, 'Viewpoint', 'viewpoint.bcfv');
                    $zip->addFile($id . '/viewpoint.bcfv', self::viewpoint($view, $anchor));
                }
                if ($event->snapshot) {
                    self::element($entry, 'Snapshot', 'snapshot.png');
                    $zip->addFile($id . '/snapshot.png', stream_get_contents($event->snapshot));
                }
            }
            $zip->addFile($id . '/markup.bcf', $xml->saveXML());
        }
        $zip->finish();
        rewind($stream);

        return new Stream($stream);
    }

    /**
     * Aim at the marked surface, keeping world Z upright even for a near-vertical view.
     */
    private static function viewpoint(string $id, array $anchor): string
    {
        $xml = new DOMDocument('1.0', 'UTF-8');
        $root = $xml->appendChild($xml->createElement('VisualizationInfo'));
        $root->setAttribute('Guid', $id);
        if ($anchor['guid']) {
            $components = self::element($root, 'Components');
            $item = self::element(self::element($components, 'Selection'), 'Component');
            $item->setAttribute('IfcGuid', $anchor['guid']);
            self::element($components, 'Visibility')->setAttribute('DefaultVisibility', 'true');
        }
        $camera = self::element($root, 'PerspectiveCamera');
        [$x, $y, $z] = array_map(fn($p, $e) => $p - $e, $anchor['point'], $anchor['eye']);
        $horizontal = hypot($x, $y);
        $length = hypot($horizontal, $z);
        $up = $horizontal > 0
            ? [-$z / $length * $x / $horizontal, -$z / $length * $y / $horizontal, $horizontal / $length]
            : [0, 1, 0];
        self::vector($camera, 'CameraViewPoint', $anchor['eye']);
        self::vector($camera, 'CameraDirection', [$x / $length, $y / $length, $z / $length]);
        self::vector($camera, 'CameraUpVector', $up);
        // Three.js stores vertical FOV. BCF 2.1 uses horizontal FOV in the range 45–60°.
        $horizontalFov = rad2deg(2 * atan(tan(deg2rad($anchor['fov']) / 2) * $anchor['aspect']));
        self::element($camera, 'FieldOfView', (string)max(45, min(60, $horizontalFov)));
        if (isset($anchor['axis'])) {
            $plane = self::element(self::element($root, 'ClippingPlanes'), 'ClippingPlane');
            $axis = strpos('XYZ', $anchor['axis']);
            $location = $direction = [0, 0, 0];
            $location[$axis] = $anchor['cut'];
            $direction[$axis] = $anchor['flip'] ? -1 : 1;
            self::vector($plane, 'Location', $location);
            self::vector($plane, 'Direction', $direction);
        }

        return $xml->saveXML();
    }

    /**
     * Write a BCF point or direction as three ordered components.
     */
    private static function vector(DOMElement $parent, string $name, array $values): void
    {
        $element = self::element($parent, $name);
        foreach (['X', 'Y', 'Z'] as $index => $axis) {
            self::element($element, $axis, (string)$values[$index]);
        }
    }

    /**
     * Keep review text as character data and omit control characters forbidden in XML 1.0.
     */
    private static function element(DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        $element = $parent->ownerDocument->createElement($name);
        if ($value !== null) {
            $element->textContent = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', $value);
        }
        $parent->appendChild($element);

        return $element;
    }
}
