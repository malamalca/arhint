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
            'preview' => __d('cde', 'PDF preview'),
            'model' => __d('cde', 'IFC preview'),
            'copied' => __d('cde', 'Copied to WIP'),
            'linked' => __d('cde', 'Stage reference added'),
            'acknowledged' => __d('cde', 'Receipt acknowledged'),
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
    ): EntityInterface {
        $table = $this->fetchTable('Cde.ActivityLogs');
        $event = $table->newEmptyEntity();
        $event->patch([
            'project_id' => $project, 'stage' => $stage, 'actor_id' => $actor, 'action' => $action,
            'path' => $path, 'document_id' => $documentId, 'revision_id' => $revisionId,
            'created' => DateTime::now(),
        ]);

        return $table->saveOrFail($event);
    }

    /**
     * Read the new authorization inside the workflow transaction. Queue only, never send from a POST.
     */
    public function revision(string $revisionId, string $actor, string $action): void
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
