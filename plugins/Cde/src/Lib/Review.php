<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Database\Driver\Sqlite;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Projects\Lib\CdeRole;

final class Review
{
    use LocatorAwareTrait;

    /**
     * A replacement submission closes earlier pending reviews, preserving their files and events.
     */
    public static function pending(EntityInterface $revision): bool
    {
        return !self::issued($revision) && !$revision->review_result &&
            $revision->number === $revision->document->latest;
    }

    /**
     * Unassigned submissions belong to the coordinators until explicitly delegated.
     */
    public static function mine(EntityInterface $revision, CdeRole $role, string $userId): bool
    {
        return self::pending($revision) && ($role->managesFiles() || $role === CdeRole::Reviewer) &&
            ($revision->reviewer_id ? $revision->reviewer_id === $userId : $role->managesFiles());
    }

    /**
     * Direct publication closes the current review. The separate publication action
     * still requires the current shared revision, even if a newer draft is pending.
     */
    public static function publishable(EntityInterface $revision, bool $direct = false): bool
    {
        if (
            $revision->published_at || $revision->review_result ||
            $revision->number <= $revision->document->published
        ) {
            return false;
        }

        return $direct ? self::pending($revision) :
            $revision->shared_at && $revision->number === $revision->document->shared;
    }

    /**
     * Both release paths produce immutable sources for references and stage transfers.
     */
    public static function issued(EntityInterface $revision): bool
    {
        return $revision->shared_at || $revision->published_at;
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'assigned' => __d('cde', 'Reviewer assigned'),
            'comment' => __d('cde', 'Review comment'),
            'returned' => __d('cde', 'Returned for correction'),
            'rejected' => __d('cde', 'Rejected'),
            'shared' => __d('cde', 'Approved for sharing'),
            'published' => __d('cde', 'Publication authorized'),
        ];
    }

    /**
     * Assignment, comments and decisions are recorded alongside the exact protected revision.
     * Call inside the same transaction as the release or submission, if applicable.
     */
    public function record(
        EntityInterface $revision,
        string $actor,
        string $action,
        string $comment = '',
        ?string $reviewer = null,
    ): void {
        $events = $this->fetchTable('Cde.ReviewEvents');
        $event = $events->newEmptyEntity();
        $event->patch([
            'revision_id' => $revision->id, 'actor_id' => $actor, 'reviewer_id' => $reviewer,
            'action' => $action, 'comment' => $comment === '' ? null : $comment, 'created' => DateTime::now(),
        ]);
        $events->saveOrFail($event, ['atomic' => false]);
        (new Journal())->revision($revision->id, $actor, $action);
    }

    /**
     * Compare the version read by the caller so an old form cannot override a new assignment.
     */
    public function update(EntityInterface $revision, array $fields): void
    {
        $version = $revision->review_version;
        $changed = $this->fetchTable('Cde.Revisions')->updateAll(
            ['review_version' => $version + 1] + $fields,
            ['id' => $revision->id, 'review_version' => $version],
        );
        if (!$changed) {
            throw new StorageException(__d('cde', 'Review changed. Reload and try again.'));
        }
    }

    /**
     * Serialize changes with submissions and sharing, taking the document lock first.
     */
    public function decide(
        EntityInterface $revision,
        string $actor,
        string $action,
        string $comment,
        ?string $reviewer,
    ): void {
        if (!self::pending($revision)) {
            throw new StorageException(__d('cde', 'Review changed. Reload and try again.'));
        }
        $fields = match ($action) {
            'assigned' => ['reviewer_id' => $reviewer],
            'comment' => [],
            'returned', 'rejected' => ['review_result' => $action],
            default => throw new StorageException(__d('cde', 'Invalid review action.')),
        };
        $documents = $this->fetchTable('Cde.Documents');
        $db = $documents->getConnection();
        $db->transactional(function () use (
            $db,
            $documents,
            $revision,
            $actor,
            $action,
            $comment,
            $reviewer,
            $fields,
        ): void {
            $query = $documents->find()->select(['latest'])->where(['id' => $revision->document_id]);
            if (!$db->getDriver() instanceof Sqlite) {
                $query->epilog('FOR UPDATE');
            }
            if ($query->firstOrFail()->latest !== $revision->number) {
                throw new StorageException(__d('cde', 'Review changed. Reload and try again.'));
            }
            $this->update($revision, $fields);
            $this->record($revision, $actor, $action, $comment, $reviewer);
        });
    }
}
