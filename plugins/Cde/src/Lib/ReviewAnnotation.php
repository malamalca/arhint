<?php
declare(strict_types=1);

namespace Cde\Lib;

use RuntimeException;

final readonly class ReviewAnnotation
{
    /**
     * @param array<string, mixed> $anchor
     * @param string|null $snapshot Re-encoded PNG for BCF.
     */
    private function __construct(public array $anchor, public ?string $snapshot)
    {
    }

    /**
     * Replay the ordered internal history. Pin numbers and BCF topic IDs belong to the
     * original comment. A text change leaves the last marked snapshot intact.
     */
    public static function current(array $events): array
    {
        $threads = $numbers = [];
        foreach ($events as $event) {
            if ($event->action === 'comment') {
                $note = clone $event;
                $note->resolved = false;
                $note->replies = [];
                $note->last_event = $event->id;
                if ($note->anchor !== null) {
                    $note->snapshot_id = $event->id;
                    $numbers[$event->id] = count($numbers) + 1;
                    $note->pin_number = $numbers[$event->id];
                }
                $threads[$event->id] = $note;
                continue;
            }
            $id = $event->annotation_id;
            if ($id === null || !isset($threads[$id])) {
                continue;
            }
            $note = $threads[$id];
            $note->last_event = $event->id;
            if ($event->action === 'note_removed') {
                unset($threads[$id]);
            } elseif ($event->action === 'note_reply') {
                $note->replies[] = $event;
            } elseif (in_array($event->action, ['note_resolved', 'note_reopened'], true)) {
                $note->resolved = $event->action === 'note_resolved';
                $note->status_event = $event;
            } elseif (in_array($event->action, ['note_edited', 'note_moved'], true)) {
                $note->comment = $event->comment;
                $note->changed_at = $event->created;
                if ($event->action === 'note_moved') {
                    $note->anchor = $event->anchor;
                    $note->snapshot_id = $event->id;
                }
            }
        }

        return [
            'threads' => $threads, 'pinNumbers' => $numbers,
            'notes' => array_filter($threads, static fn($note) => $note->anchor !== null),
        ];
    }

    /**
     * Only persist the fields belonging to the protected revision's viewer.
     */
    public static function parse(string $path, mixed $input): self
    {
        $error = new StorageException(__d('cde', 'Select a point on the submitted document.'));
        if (!is_string($input) || strlen($input) > 1500000) {
            throw $error;
        }
        $data = json_decode($input, true, 6);
        if (!is_array($data)) {
            throw $error;
        }
        $snapshot = null;
        if (isset($data['snapshot'])) {
            $png = is_string($data['snapshot']) ? base64_decode($data['snapshot'], true) : false;
            if (!$png || strlen($png) > 1048576) {
                throw $error;
            }
            try {
                $snapshot = ImagePreview::capture($png);
            } catch (RuntimeException) {
                throw $error;
            }
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'pdf' || ImagePreview::supports($path)) {
            $x = $data['x'] ?? null;
            $y = $data['y'] ?? null;
            $page = $data['page'] ?? null;
            if (
                !self::number($x, 0, 1) || !self::number($y, 0, 1) ||
                !is_int($page) || $page < 1 || $page > ($ext === 'pdf' ? 1000000 : 1)
            ) {
                throw $error;
            }

            return new self(compact('page', 'x', 'y'), $snapshot);
        }

        // Coordinates in metres, in the unshifted IFC coordinate system (Z up).
        $point = $data['point'] ?? null;
        $eye = $data['eye'] ?? null;
        $guid = $data['guid'] ?? null;
        $fov = $data['fov'] ?? null;
        $aspect = $data['aspect'] ?? null;
        if (
            !in_array($ext, ['ifc', 'ifczip'], true) || !self::vector($point) || !self::vector($eye) ||
            $point == $eye || !self::number($fov, 1, 120) || !self::number($aspect, 0.01, 100) ||
            ($guid !== null && (!is_string($guid) || !preg_match('/^[0-9A-Za-z_$]{22}$/D', $guid)))
        ) {
            throw $error;
        }
        $anchor = compact('point', 'eye', 'guid', 'fov', 'aspect');
        if (isset($data['axis'])) {
            $axis = $data['axis'];
            $flip = $data['flip'] ?? null;
            $cut = $data['cut'] ?? null;
            if (!in_array($axis, ['X', 'Y', 'Z'], true) || !is_bool($flip) || !self::number($cut, -1e9, 1e9)) {
                throw $error;
            }
            $anchor += compact('axis', 'flip', 'cut');
        }

        return new self($anchor, $snapshot);
    }

    /**
     * Require exactly three finite coordinates in metres.
     */
    private static function vector(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count($value) === 3 &&
            array_all($value, fn($v) => self::number($v, -1e9, 1e9));
    }

    /**
     * Accept JSON numbers only, including zero on a page boundary.
     */
    private static function number(mixed $value, float $min, float $max): bool
    {
        return (is_float($value) || is_int($value)) && $value >= $min && $value <= $max;
    }
}
