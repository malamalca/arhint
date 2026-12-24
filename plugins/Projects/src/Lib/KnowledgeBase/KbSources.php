<?php
declare(strict_types=1);

namespace Projects\Lib\KnowledgeBase;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use Cake\I18n\Date;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use LogicException;
use Projects\Model\Entity\Project;

/**
 * Compare current project inputs with the last MCP review. Store only digests in the revision.
 */
class KbSources
{
    use LocatorAwareTrait;

    /**
     * @param \Projects\Model\Entity\Project $project Accessible project.
     * @param \App\Model\Entity\User $user Reader whose document permissions apply.
     * @return array<string, string>
     */
    public function snapshot(Project $project, User $user): array
    {
        $id = $project->id;
        $sources = [
            'project' => hash('sha256', json_encode([
                $id, $project->no, $project->title, $project->active, $project->status_id,
            ], JSON_THROW_ON_ERROR)),
        ];
        $tables = [
            'tasks' => 'ProjectsTasks',
            'milestones' => 'ProjectsMilestones',
            'authority_cases' => 'ProjectsAuthorityCases',
            'authority_reviews' => 'ProjectsAuthorityReviews',
        ];
        foreach ($tables as $key => $table) {
            $sources[$key] = $this->digest($this->fetchTable('Projects.' . $table)->find()
                ->where([$table . '.project_id' => $id]));
        }
        $sources['task_comments'] = $this->digest($this->fetchTable('Projects.ProjectsTasksComments')->find()
            ->innerJoinWith('Tasks')->where(['Tasks.project_id' => $id]));
        $sources['authority_events'] = $this->digest($this->fetchTable('Projects.ProjectsAuthorityEvents')->find()
            ->innerJoinWith('Cases')->where(['Cases.project_id' => $id]));
        $logs = $this->fetchTable('App.Logs')->find()
            ->where(['Logs.model' => 'Project', 'Logs.foreign_id' => $id]);
        $sources['logs'] = $this->digest((clone $logs)->select(['id', 'created', 'modified', 'descript']));
        $eventIds = $logs->select(['id'])->all()->extract('id')->toList();

        if ($user->hasAccess(AppPluginsEnum::Documents)) {
            $docs = $user->applyScope('index', $this->fetchTable('Documents.Documents')->find());
            if (!$docs instanceof SelectQuery) {
                throw new LogicException('Invalid document scope.');
            }
            $docs->where(['Documents.project_id' => $id, 'Documents.owner_id' => $project->owner_id]);
            $sources['documents'] = $this->digest((clone $docs)->select([
                'Documents.id', 'Documents.title', 'Documents.no', 'Documents.modified', 'Documents.attachments_count',
            ]));
            $eventIds = array_merge($eventIds, $docs->select(['Documents.id'])->all()->extract('id')->toList());
        }

        // Analyses can be generated or corrected long after the log or linked document was last edited.
        $sources['analyses'] = hash('sha256', '');
        if ($eventIds) {
            $sources['analyses'] = $this->digest($this->fetchTable('LogsAnalysis')->find()
                ->select(['id', 'event_id', 'created', 'summary'])->where(['event_id IN' => $eventIds]));
        }

        return $sources;
    }

    /**
     * @param \Cake\ORM\Query\SelectQuery $query Scoped input rows.
     * @return string
     */
    private function digest(SelectQuery $query): string
    {
        $hash = hash_init('sha256');
        $today = Date::today()->format('Y-m-d');
        $query->orderBy([$query->getRepository()->getAlias() . '.id' => 'ASC'], true);
        foreach ($query->disableHydration()->disableBufferedResults() as $row) {
            foreach (['date_due', 'date_valid'] as $field) {
                $date = $row[$field] ?? null;
                if ($date instanceof Date && empty($row['date_complete'])) {
                    hash_update($hash, (string)($date->format('Y-m-d') <=> $today));
                }
            }
            hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
        }

        return hash_final($hash);
    }

    /**
     * Bind a read to the current date and the pre-conversion description as well as the project inputs.
     *
     * @param \Projects\Model\Entity\Project $project Project.
     * @param array<string, string> $sources Snapshot.
     * @return string
     */
    public function token(Project $project, array $sources): string
    {
        return hash('sha256', json_encode([
            Date::today()->format('Y-m-d'), $project->descript, $sources,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param \Projects\Model\Entity\Project $project Project.
     * @param array<string, string> $sources Snapshot.
     * @param \Projects\Lib\KnowledgeBase\KbDocument $doc Overview.
     * @return list<string>
     */
    public function pending(Project $project, array $sources, KbDocument $doc): array
    {
        if (!$project->kb_synced) {
            return ['unreviewed'];
        }

        $revision = $this->fetchTable('Projects.ProjectsKbRevisions')->find()
            ->select(['operations'])->where(['project_id' => $project->id, 'version' => $project->kb_version])->first();
        $previous = json_decode((string)$revision?->get('operations'), true)['sources'] ?? [];
        $changed = array_keys(array_diff_assoc($sources, $previous) + array_diff_assoc($previous, $sources));
        $last = $project->kb_synced->format('Y-m-d');
        $today = Date::today()->format('Y-m-d');
        foreach ($doc->items('deadlines') as $item) {
            if ($item->isOpen() && $item->date && ($item->date <=> $last) !== ($item->date <=> $today)) {
                $changed[] = 'deadlines';
                break;
            }
        }

        return $changed;
    }
}
