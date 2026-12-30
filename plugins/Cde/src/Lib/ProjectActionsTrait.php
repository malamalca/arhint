<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\I18n\DateTime;
use Cake\Utility\Text;
use Projects\Lib\CdeRole;

trait ProjectActionsTrait
{
    use ProjectAccessTrait;

    /**
     * Record the metadata change and its audit event in one transaction.
     */
    private function saveDetails(EntityInterface $doc, array $values, string $path): void
    {
        /** @var \Cde\Model\Table\DocumentsTable $table */
        $table = $this->fetchTable('Cde.Documents');
        $table->getConnection()->transactional(function () use ($table, $doc, $values, $path): void {
            $table->saveMetadata($doc, $values, $path);
            (new Journal())->log(
                $doc->project_id,
                $doc->stage,
                $this->getCurrentUser()->id,
                $doc->path === $path ? 'edited' : 'relinked',
                $path,
                $doc->id,
            );
        });
    }

    /**
     * Preserve previous trash versions and invalidate any scan still in progress.
     */
    private function moveWorking(string $code, string $path, int $size, int $mtime, bool $restore): void
    {
        $id = $this->project->id;
        if (!$restore && preg_match('~(^|/)_CDE_TRASH_[a-f0-9]{32}/[^/]+$~D', $path)) {
            throw new StorageException(__d('cde', 'Invalid revision path.'));
        }
        $source = $this->fileRoot($code, $restore) . '/' . $path;
        if ($restore) {
            // Older trash entries have no version directory. Recheck access after resolving the original path.
            $original = preg_replace('~(^|/)_CDE_TRASH_[a-f0-9]{32}/([^/]+)$~D', '$1$2', $path);
            $path = $this->workingPath($code, $original);
        }
        $destination = dirname($this->fileRoot($code, !$restore) . '/' . $path);
        (new FileStation())->run(function (FileStation $fs) use (
            $source,
            $destination,
            $size,
            $mtime,
            $restore,
        ): void {
            try {
                $fs->moveFile($source, $destination, $size, $mtime);
            } catch (StorageException $e) {
                if ($restore || $e->getCode() !== 414) {
                    throw $e;
                }
                $version = '_CDE_TRASH_' . str_replace('-', '', Text::uuid());
                $fs->moveFile($source, $destination . '/' . $version, $size, $mtime);
            }
        });
        $spaces = $this->fetchTable('Cde.Spaces');
        $spaces->getConnection()->transactional(function () use ($spaces, $id, $code, $path, $restore): void {
            // Invalidate in-flight export scans and require a new stable scan after restoration.
            $spaces->updateAll(['generation' => new QueryExpression('generation + 1')], ['project_id' => $id]);
            $key = ['project_id' => $id, 'path_key' => hash('sha256', $code . '/' . $path)];
            $this->fetchTable('Cde.Entries')->deleteAll($key);
            $document = $this->fetchTable('Cde.Documents')->find()->where($key)->first();
            (new Journal())->log(
                $id,
                $code,
                $this->getCurrentUser()->id,
                $restore ? 'restored' : 'trashed',
                $path,
                $document?->id,
            );
        });
    }

    /**
     * Carry an exact current release into an approved target stage.
     */
    private function transferRevision(EntityInterface $revision, mixed $target, bool $preview = false): array
    {
        $id = $this->project->id;
        $revisionId = $revision->id;
        if (
            !$this->role->managesFiles() || !Review::current($revision) || !is_string($target) ||
            !isset($this->transferTargets($revision->document->stage)[$target])
        ) {
            throw new ForbiddenException();
        }
        [$stage, $mode, $discipline] = explode('/', $target) + [2 => ''];
        $actor = $this->getCurrentUser()->id;
        if ($preview) {
            return compact('stage', 'mode', 'discipline');
        }
        if ($mode === 'link') {
            $links = $this->fetchTable('Cde.StageLinks');
            $key = ['project_id' => $id, 'stage' => $stage, 'revision_id' => $revisionId];
            if (!$links->exists($key)) {
                $links->getConnection()->transactional(function () use ($key, $links, $revision, $actor): void {
                    $link = $links->newEmptyEntity();
                    $link->patch($key + ['actor_id' => $actor, 'created' => DateTime::now()]);
                    $links->saveOrFail($link);
                    (new Journal())->revision($revision->id, $actor, 'linked');
                });
            }

            return compact('stage', 'mode');
        }
        $path = ltrim($discipline . '/' . basename($revision->storage_path), '/');
        $this->workingPath($stage, $path);
        $wip = $this->fileRoot($stage, false);
        $table = $this->fetchTable('Cde.Documents');
        if ($table->exists(['project_id' => $id, 'path_key' => hash('sha256', $stage . '/' . $path)])) {
            throw new StorageException(__d('cde', 'This file already has a document ID.'));
        }
        $doc = (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, dirname($wip, 2)))
            ->carry($revision, $stage, $wip, $path, $actor));

        return compact('stage', 'mode', 'path') + ['document_id' => $doc->id];
    }

    /**
     * Select only active reviewers with access to this project and stage.
     */
    private function reviewer(string $stage, bool $required, mixed $id): ?string
    {
        if (!$required && ($id === '' || $id === null)) {
            return null;
        }
        if (!is_string($id) || !isset($this->participants($stage)[$id])) {
            throw new StorageException(__d('cde', 'Choose an eligible reviewer for this stage.'));
        }

        return $id;
    }

    /**
     * Require an explanation for negative decisions. Never silently truncate a review.
     */
    private function reviewComment(EntityInterface $revision, bool $required, array $data): string
    {
        $version = $data['review_version'] ?? '0';
        if ((!is_string($version) && !is_int($version)) || (string)$version !== (string)$revision->review_version) {
            throw new StorageException(__d('cde', 'Review changed. Reload and try again.'));
        }
        $text = $data['comment'] ?? '';
        if (!is_string($text) || mb_strlen($text) > 4000 || ($required && trim($text) === '')) {
            throw new StorageException(__d('cde', 'Enter a review comment of up to 4000 characters.'));
        }

        return trim($text);
    }

    /**
     * Record receipt only for the current publication and its actual recipient.
     */
    private function acknowledgeRevision(EntityInterface $revision): void
    {
        $revisionId = $revision->id;
        $id = $this->project->id;
        $actor = $this->getCurrentUser()->id;
        $doc = $revision->document;
        $queue = $this->fetchTable('Cde.Notifications');
        $notice = $queue->find()->contain(['ActivityLogs'])->where([
            'Notifications.user_id' => $actor, 'ActivityLogs.revision_id' => $revisionId,
            'ActivityLogs.action' => 'published', 'ActivityLogs.project_id' => $id,
        ])->first();
        if (!$notice || $doc->published !== $revision->number) {
            throw new ForbiddenException();
        }
        $queue->getConnection()->transactional(function () use ($queue, $notice, $actor, $doc, $revisionId): void {
            $changed = $queue->updateAll(
                ['acknowledged' => DateTime::now()],
                ['id' => $notice->id, 'acknowledged IS' => null],
            );
            if ($changed) {
                (new Journal())->log(
                    $doc->project_id,
                    $doc->stage,
                    $actor,
                    'acknowledged',
                    Workflow::destination($doc),
                    $doc->id,
                    $revisionId,
                );
            }
        });
    }

    /**
     * Readers see current discussions. Only participants see the full decision history.
     */
    private function reviewDetails(EntityInterface $revision): array
    {
        $id = $this->project->id;
        $revisionId = $revision->id;
        $doc = $revision->document;
        $stage = $doc->stage;
        $manager = $this->role->managesFiles();
        $userId = $this->getCurrentUser()->id;
        $internal = $this->reviewParticipant($revision);
        $events = [];
        $actors = [$revision->author_id, $revision->shared_by, $revision->published_by];
        $table = $this->fetchTable('Cde.ReviewEvents');
        if ($internal) {
            $actors[] = $revision->reviewer_id;
            $events = $table->find()->selectAllExcept($table, ['snapshot'])->where(['revision_id' => $revisionId])
                ->orderByAsc('id')->all()->toList();
            foreach ($events as $event) {
                array_push($actors, $event->actor_id, $event->reviewer_id);
            }
            $discussion = ReviewAnnotation::current($events);
        } else {
            $threads = $table->discussions([$revisionId]);
            $notes = array_filter($threads, static fn($note) => $note->anchor !== null);
            $discussion = compact('threads', 'notes') + ['pinNumbers' => []];
            foreach ($threads as $thread) {
                $actors[] = $thread->actor_id;
                $actors[] = $thread->status_event?->actor_id;
                foreach ($thread->replies as $reply) {
                    $actors[] = $reply->actor_id;
                }
            }
        }
        $receipts = [];
        $mine = null;
        if ($revision->published_at) {
            $query = $this->fetchTable('Cde.Notifications')->find()->contain(['ActivityLogs'])->where([
                'ActivityLogs.revision_id' => $revisionId, 'ActivityLogs.action' => 'published',
                'ActivityLogs.project_id' => $id,
            ]);
            if (!$manager) {
                $query->where(['Notifications.user_id' => $userId]);
            }
            foreach ($query as $item) {
                if ($manager) {
                    $receipts[] = $item;
                    $actors[] = $item->user_id;
                }
                if ($item->user_id === $userId && $doc->published === $revision->number) {
                    $mine = $item;
                }
            }
        }
        $active = $this->project->active && StageLayout::active($this->stages[$stage]);
        $targets = $this->project->active && $manager && Review::current($revision);
        $own = $this->linkedSpace()->independent_review && $revision->author_id === $userId;
        $canPublish = $active && !$own && $manager && Review::publishable($revision);
        $canDecide = $active && !$own && Review::mine($revision, $this->role, $userId);

        return compact('internal', 'events', 'receipts', 'mine', 'canDecide', 'canPublish') +
            $discussion + [
            'names' => $this->names($actors),
            'targets' => $targets ? $this->transferTargets($stage) : [],
            'reviewers' => $active && $manager && Review::pending($revision) ? $this->participants($stage) : [],
            'canPublishDirectly' => $canDecide && $manager && Review::publishable($revision, true),
            'canReview' => $manager || $this->role === CdeRole::Reviewer,
            'independentRequired' => $own && $active && (Review::pending($revision) || Review::publishable($revision)),
            'newerPublication' => $canPublish ? (new Review())->newerPublication($revision) : null,
        ];
    }

    /**
     * Release-only readers may follow a thread without altering the review.
     */
    private function reviewParticipant(EntityInterface $revision): bool
    {
        $doc = $revision->document;

        return $this->permits($doc->stage, $doc->path) || ($this->role === CdeRole::Reviewer &&
            $revision->reviewer_id === $this->getCurrentUser()->id);
    }

    /**
     * Validate an assignment or decision against the current reviewer and version.
     */
    private function decideReview(EntityInterface $revision, array $data): void
    {
        $action = $data['decision'] ?? null;
        $actor = $this->getCurrentUser()->id;
        $this->requireActive($revision->document->stage);
        $assign = $action === 'assigned';
        if (
            !in_array($action, ['assigned', 'comment', 'returned', 'rejected'], true) ||
            ($assign ? !$this->role->managesFiles() : !Review::mine($revision, $this->role, $actor))
        ) {
            throw new ForbiddenException();
        }
        $reviewer = $assign ? $this->reviewer($revision->document->stage, true, $data['reviewer_id'] ?? null) : null;
        $annotation = null;
        $annotationId = null;
        if (isset($data['annotation'])) {
            $own = $this->linkedSpace()->independent_review && $revision->author_id === $actor;
            if ($action !== 'comment' || $own) {
                throw new ForbiddenException();
            }
            $action = match ($data['annotation_action'] ?? '') {
                '' => 'comment',
                'edit' => 'note_edited',
                'move' => 'note_moved',
                'remove' => 'note_removed',
                default => throw new StorageException(__d('cde', 'Invalid review action.')),
            };
            if ($action !== 'comment') {
                $id = $data['annotation_id'] ?? null;
                if (!is_string($id) || !ctype_digit($id) || (int)$id < 1) {
                    throw new StorageException(__d('cde', 'Invalid review action.'));
                }
                $annotationId = (int)$id;
            }
            if ($action === 'comment' || $action === 'note_moved') {
                $annotation = ReviewAnnotation::parse($revision->storage_path, $data['annotation']);
            }
        }
        $comment = $this->reviewComment($revision, !$assign && $action !== 'note_removed', $data);
        (new Review())->decide(
            $revision,
            $actor,
            $action,
            $action === 'note_removed' ? '' : $comment,
            $reviewer,
            $annotation,
            $annotationId,
        );
    }

    /**
     * Check both review and publication rights before direct publication.
     */
    private function releaseRevision(
        EntityInterface $revision,
        string $state,
        bool $direct,
        array $data,
        bool $preview = false,
    ): void {
        $actor = $this->getCurrentUser()->id;
        $deciding = $state === 'shared' || $direct;
        if (
            !in_array($state, ['shared', 'published'], true) ||
            ($this->linkedSpace()->independent_review && $revision->author_id === $actor) ||
            ($state === 'published' && !$this->role->managesFiles()) ||
            ($deciding && !Review::mine($revision, $this->role, $actor))
        ) {
            throw new ForbiddenException();
        }
        $code = $revision->document->stage;
        $this->requireActive($code);
        $comment = $deciding ? $this->reviewComment($revision, false, $data) : '';
        $construction = ($data['construction'] ?? null) === '1';
        if ($preview) {
            if ($state === 'published' && !Review::publishable($revision, $direct)) {
                throw new StorageException(__d('cde', 'This revision cannot be released.'));
            }
            Issue::grant($revision, $state, $construction);
            if ($state === 'published' && !$direct) {
                $newer = (new Review())->newerPublication($revision);
                if ($newer !== null && ($data['confirm_older'] ?? null) !== (string)$newer) {
                    throw new StorageException(__d('cde', 'Confirm publication of the older revision first.'));
                }
            }

            return;
        }
        $folder = $this->stage($code);
        $root = dirname($this->stageRoot($folder));
        (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->release(
            $revision,
            $folder,
            $state,
            $actor,
            $comment,
            $construction,
            $direct,
            $data['confirm_older'] ?? null,
        ));
    }

    /**
     * Withdraw one specific channel. A failed mirror removal must be reported to the caller.
     */
    private function withdrawRevision(
        EntityInterface $revision,
        string $state,
        array $data,
        bool $preview = false,
    ): bool {
        $actor = $this->getCurrentUser()->id;
        if (!Review::canWithdraw($revision, $state, $this->role, $actor)) {
            throw new ForbiddenException();
        }
        $stage = $revision->document->stage;
        $this->requireActive($stage);
        $reason = $this->reviewComment($revision, $state === 'published', $data);
        if ($preview) {
            return true;
        }

        return (new Review())->withdraw($revision, $state, $actor, $reason, function () use (
            $revision,
            $state,
            $stage,
        ): void {
            $folder = $this->stage($stage);
            $root = dirname($this->stageRoot($folder));
            (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))
                ->retireMirror($revision, $folder, $state));
        });
    }
}
