<?php
declare(strict_types=1);

namespace Projects\Lib\KnowledgeBase;

use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use InvalidArgumentException;
use Projects\Model\Entity\Project;
use Projects\Model\Entity\ProjectsKbRevision;
use Projects\Model\Table\ProjectsKbRevisionsTable;
use Projects\Model\Table\ProjectsTable;

/**
 * The only way to write the knowledge base of a project.
 *
 * Each write checks the version and stores the overview and revision in one transaction.
 */
class KbService
{
    private const MAX_SUMMARY = 300;

    /**
     * @param \Projects\Lib\KnowledgeBase\KbOperationApplier $applier Applier of operations.
     */
    public function __construct(
        private KbOperationApplier $applier = new KbOperationApplier(),
    ) {
    }

    /**
     * Return the active overview. Legacy descriptions are archived on the first update.
     *
     * @param \Projects\Model\Entity\Project $project Project.
     * @return \Projects\Lib\KnowledgeBase\KbDocument
     */
    public function document(Project $project): KbDocument
    {
        $text = (string)$project->descript;

        return (int)$project->kb_format === 1 ? KbDocument::parse($text) : KbDocument::empty();
    }

    /**
     * Apply operations.
     *
     * @param string $projectId Project id.
     * @param array<int, mixed> $operations Operations, see KbOperationApplier.
     * @param string $source One of the KbOperationApplier source constants.
     * @param string|null $userId User who made the change.
     * @param int|null $expectedVersion Version the caller worked with.
     * @param string|null $summary Short revision summary.
     * @param array<string, string> $sources Fingerprints of the reviewed sources.
     * @return \Projects\Lib\KnowledgeBase\KbWriteResult
     * @throws \InvalidArgumentException When an operation is invalid or the result is empty.
     * @throws \Projects\Lib\KnowledgeBase\StaleKnowledgeBaseException When the knowledge base was changed meanwhile.
     */
    public function apply(
        string $projectId,
        array $operations,
        string $source,
        ?string $userId = null,
        ?int $expectedVersion = null,
        ?string $summary = null,
        array $sources = [],
    ): KbWriteResult {
        return $this->projects()->getConnection()->transactional(
            function () use ($projectId, $operations, $source, $userId, $expectedVersion, $summary, $sources) {
                $project = $this->freshProject($projectId, $expectedVersion);
                $doc = $this->document($project);
                $result = $this->applier->apply($doc, $operations);
                if ($result->rejected || !$result->changed() || !$doc->displayBlocks()) {
                    throw new InvalidArgumentException(implode(' ', $result->rejected) ?: 'Empty overview update.');
                }
                $version = (int)$project->kb_version;
                $this->archiveOriginal($project, $userId);

                $text = trim((string)$summary) !== '' ? trim((string)$summary) : implode('; ', $result->descriptions);
                $revision = $this->write(
                    $project,
                    $doc,
                    $version,
                    $source,
                    $userId,
                    $text,
                    json_encode(compact('operations', 'sources'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                );

                return new KbWriteResult($revision, $result);
            },
        );
    }

    /**
     * Close an open warning, deadline or question by hand.
     *
     * The fingerprints of the reviewed sources are kept, so the project does not become unreviewed.
     *
     * @param \Projects\Model\Entity\Project $project Project.
     * @param string $itemId Id of the item.
     * @param string $userId User who closes it.
     * @return void
     * @throws \InvalidArgumentException When there is no such open item.
     * @throws \Projects\Lib\KnowledgeBase\StaleKnowledgeBaseException When the knowledge base was changed meanwhile.
     */
    public function resolve(Project $project, string $itemId, string $userId): void
    {
        $item = $this->document($project)->findItem($itemId);
        if ($item === null || !$item->isOpen()) {
            throw new InvalidArgumentException('There is no such open item.');
        }

        $version = (int)$project->kb_version;
        /** @var \Projects\Model\Entity\ProjectsKbRevision|null $last */
        $last = $this->revisions()->find()
            ->select(['operations'])
            ->where(['project_id' => $project->id, 'version' => $version])
            ->first();
        $sources = json_decode((string)$last?->operations, true)['sources'] ?? [];

        $this->apply(
            (string)$project->id,
            [['op' => 'resolve_item', 'id' => $itemId]],
            KbOperationApplier::MANUAL,
            $userId,
            $version,
            null,
            $sources,
        );
    }

    /**
     * Restore the content of an earlier revision as a new revision.
     *
     * @param string $projectId Project id.
     * @param string $revisionId Revision to return to.
     * @param string|null $userId User who reverts.
     * @return \Projects\Model\Entity\ProjectsKbRevision
     * @throws \InvalidArgumentException When the revision does not belong to the project or is not a knowledge base.
     */
    public function revert(string $projectId, string $revisionId, ?string $userId = null): ProjectsKbRevision
    {
        return $this->projects()->getConnection()->transactional(
            function () use ($projectId, $revisionId, $userId): ProjectsKbRevision {
                $project = $this->freshProject($projectId, null);
                if ((int)$project->kb_format !== 1) {
                    throw new InvalidArgumentException('The project has no knowledge base to return to.');
                }

                /** @var \Projects\Model\Entity\ProjectsKbRevision|null $target */
                $target = $this->revisions()->find()
                    ->where(['id' => $revisionId, 'project_id' => $projectId])
                    ->first();
                if ($target === null || !KbDocument::isKnowledgeBase($target->descript)) {
                    throw new InvalidArgumentException('The revision cannot be restored.');
                }

                $doc = KbDocument::parse((string)$target->descript);
                if (!$doc->displayBlocks()) {
                    throw new InvalidArgumentException('Cannot restore an empty overview.');
                }

                return $this->write(
                    $project,
                    $doc,
                    (int)$project->kb_version,
                    KbOperationApplier::REVERT,
                    $userId,
                    sprintf('vrnjeno stanje verzije %d', $target->version),
                    null,
                );
            },
        );
    }

    /**
     * Load the project and refuse when it is not at the version the caller worked with.
     *
     * @param string $projectId Project id.
     * @param int|null $expectedVersion Expected version.
     * @return \Projects\Model\Entity\Project
     */
    private function freshProject(string $projectId, ?int $expectedVersion): Project
    {
        /** @var \Projects\Model\Entity\Project $project */
        $project = $this->projects()->get($projectId);
        if ($expectedVersion !== null && $expectedVersion !== (int)$project->kb_version) {
            throw new StaleKnowledgeBaseException('The knowledge base was changed in the meantime.');
        }

        return $project;
    }

    /**
     * Archive the original text if no previous revision exists for this project version.
     *
     * @param \Projects\Model\Entity\Project $project Current project.
     * @param string|null $userId Acting user.
     * @return void
     */
    private function archiveOriginal(Project $project, ?string $userId): void
    {
        $version = (int)$project->kb_version;

        $original = (string)$project->descript;
        $key = ['project_id' => $project->id, 'version' => $version];
        if (trim($original) !== '' && !$this->revisions()->exists($key)) {
            $this->revisions()->saveOrFail($this->revisions()->newEntity([
                'project_id' => $project->id,
                'user_id' => $userId,
                'version' => $version,
                'source' => KbOperationApplier::BACKFILL,
                'summary' => 'Izvirni opis pred pretvorbo v knowledge base',
                'descript' => $original,
            ]));
        }
    }

    /**
     * Write the document as the next version.
     *
     * @param \Projects\Model\Entity\Project $project Project.
     * @param \Projects\Lib\KnowledgeBase\KbDocument $doc Overview.
     * @param int $version Version the project is at.
     * @param string $source Source of the change.
     * @param string|null $userId User.
     * @param string $summary What changed.
     * @param string|null $operations JSON of the applied operations.
     * @return \Projects\Model\Entity\ProjectsKbRevision
     */
    private function write(
        Project $project,
        KbDocument $doc,
        int $version,
        string $source,
        ?string $userId,
        string $summary,
        ?string $operations,
    ): ProjectsKbRevision {
        $summary = mb_substr($summary, 0, self::MAX_SUMMARY);
        $markdown = $doc->toMarkdown();

        // The condition on the version makes a concurrent writer fail instead of overwriting.
        $updated = $this->projects()->updateAll(
            [
                'descript' => $markdown,
                'kb_version' => $version + 1,
                'kb_format' => 1,
                'kb_synced' => match ($source) {
                    KbOperationApplier::MCP => DateTime::now(),
                    // Closing an item by hand is not a review; the last one stays valid.
                    KbOperationApplier::MANUAL => $project->kb_synced,
                    default => null,
                },
                'modified' => DateTime::now(),
            ],
            ['id' => $project->id, 'kb_version' => $version],
        );
        if ($updated !== 1) {
            throw new StaleKnowledgeBaseException('The knowledge base was changed in the meantime.');
        }

        /** @var \Projects\Model\Entity\ProjectsKbRevision $revision */
        $revision = $this->revisions()->saveOrFail($this->revisions()->newEntity([
            'project_id' => $project->id,
            'user_id' => $userId,
            'version' => $version + 1,
            'source' => $source,
            'summary' => $summary,
            'operations' => $operations,
            'descript' => $markdown,
        ]));

        // In the same transaction, so the calendar entries and the knowledge base stand or fall together.
        EventManager::instance()->dispatch(
            new Event('Projects.KnowledgeBase.afterSave', $this, ['project_id' => (string)$project->id]),
        );

        return $revision;
    }

    /**
     * @return \Projects\Model\Table\ProjectsTable
     */
    private function projects(): ProjectsTable
    {
        /** @var \Projects\Model\Table\ProjectsTable */
        return TableRegistry::getTableLocator()->get('Projects.Projects');
    }

    /**
     * @return \Projects\Model\Table\ProjectsKbRevisionsTable
     */
    private function revisions(): ProjectsKbRevisionsTable
    {
        /** @var \Projects\Model\Table\ProjectsKbRevisionsTable */
        return TableRegistry::getTableLocator()->get('Projects.ProjectsKbRevisions');
    }
}
