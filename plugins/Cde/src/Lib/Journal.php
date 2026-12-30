<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Append-only portal actions. No SMB editor is inferred from a scan.
 */
final class Journal
{
    use LocatorAwareTrait;

    // Scheduled scans have no signed-in actor. Never attribute a NAS edit to a project member.
    public const SCANNER = '00000000-0000-0000-0000-000000000000';
    public const ANONYMOUS = '00000000-0000-0000-0000-000000000001';

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'uploaded' => __d('cde', 'Uploaded to WIP'),
            'trashed' => __d('cde', 'Moved to Trash'),
            'restored' => __d('cde', 'Restored to WIP'),
            'registered' => __d('cde', 'Registered'),
            'edited' => __d('cde', 'Metadata updated'),
            'relinked' => __d('cde', 'Working file relinked'),
            'submitted' => __d('cde', 'Submitted for review'),
            'download' => __d('cde', 'Download'),
            'link_created' => __d('cde', 'Public link created'),
            'link_revoked' => __d('cde', 'Public link revoked'),
            'public_download' => __d('cde', 'Public download'),
            'thumbnail' => __d('cde', 'Document thumbnail'),
            'preview' => __d('cde', 'Document preview'),
            'model' => __d('cde', 'IFC preview'),
            'copied' => __d('cde', 'Copied to WIP'),
            'linked' => __d('cde', 'Stage reference added'),
            'acknowledged' => __d('cde', 'Receipt acknowledged'),
            'mirror_failed' => __d('cde', 'File Station withdrawal not confirmed'),
        ] + Review::labels();
    }

    /**
     * A path is relative to the stage. Never log service credentials or physical storage paths.
     */
    public function log(
        string $project,
        string $stage,
        string $actor,
        string $action,
        string $path,
        ?string $documentId = null,
        ?string $revisionId = null,
        ?int $annotationId = null,
    ): EntityInterface {
        $table = $this->fetchTable('Cde.ActivityLogs');
        $event = $table->newEmptyEntity();
        $event->patch([
            'project_id' => $project, 'stage' => $stage, 'actor_id' => $actor, 'action' => $action,
            'path' => $path, 'document_id' => $documentId, 'revision_id' => $revisionId,
            'annotation_id' => $annotationId,
            'created' => DateTime::now(),
        ]);

        return $table->saveOrFail($event);
    }

    /**
     * Read the new authorization inside the workflow transaction. Queue only, never send from a POST.
     */
    public function revision(string $revisionId, string $actor, string $action, ?int $annotationId = null): void
    {
        $revision = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.id' => $revisionId])->firstOrFail();
        $doc = $revision->document;
        $event = $this->log(
            $doc->project_id,
            $doc->stage,
            $actor,
            $action,
            Workflow::destination($doc),
            $doc->id,
            $revisionId,
            $annotationId,
        );
        $queue = $this->fetchTable('Cde.Notifications');
        foreach ((new Audience())->recipients($event, $revision) as $recipient) {
            $notification = $queue->newEmptyEntity();
            $notification->patch([
                'activity_id' => $event->id, 'user_id' => $recipient->id, 'available' => DateTime::now(),
            ]);
            $queue->saveOrFail($notification, ['atomic' => false]);
        }
    }
}
