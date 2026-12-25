<?php
declare(strict_types=1);

namespace Projects\Lib;

use App\Model\Entity\User;
use Cake\I18n\Date;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeImmutable;
use Projects\Lib\KnowledgeBase\KbDocument;
use Projects\Model\Entity\Project;

/**
 * Data of the project page: what the user may see of the tasks, the log, the working hours and the deadlines.
 */
class ProjectOverview
{
    use LocatorAwareTrait;

    /** Most log entries loaded for the page. */
    public const MAX_LOGS = 100;

    /** Working hours entries shown on the page. */
    private const LAST_HOURS = 3;

    /** A deadline further away than this many days is not a headline. */
    private const HEADLINE_DAYS = 90;

    /**
     * @param \Projects\Model\Entity\Project $project Project.
     * @param \App\Model\Entity\User $user Current user.
     * @param \Cake\I18n\Date|null $today Current day, overridable for tests.
     */
    public function __construct(
        private Project $project,
        private User $user,
        private ?Date $today = null,
    ) {
        $this->today ??= Date::today();
    }

    /**
     * @return array{entries: array<int, \App\Model\Entity\Log>, total: int}
     */
    public function logs(): array
    {
        $query = $this->fetchTable('App.Logs')->find()
            ->where([
                'Logs.model' => 'Project',
                'Logs.foreign_id' => $this->project->id,
                'Logs.action' => 'Comment',
            ]);

        /** @var array<int, \App\Model\Entity\Log> $entries */
        $entries = (clone $query)->orderBy(['Logs.created' => 'DESC'])->limit(self::MAX_LOGS)->all()->toList();

        return ['entries' => $entries, 'total' => $query->count()];
    }

    /**
     * Open tasks of the project by milestone.
     *
     * @return array<string, array<int, \Projects\Model\Entity\ProjectsTask>>
     */
    public function openTasks(): array
    {
        /** @var array<int, \Projects\Model\Entity\ProjectsTask> $tasks */
        $tasks = $this->fetchTable('Projects.ProjectsTasks')->find()
            ->where(['ProjectsTasks.project_id' => $this->project->id, 'ProjectsTasks.closed IS' => null])
            ->orderBy(['ProjectsTasks.no' => 'ASC', 'ProjectsTasks.created' => 'ASC'])
            ->all()
            ->toList();

        $byMilestone = [];
        foreach ($tasks as $task) {
            $byMilestone[(string)$task->milestone_id][] = $task;
        }

        return $byMilestone;
    }

    /**
     * Working hours: administrators see those of everyone, others their own.
     *
     * @return array<string, mixed> Total and totals by user in seconds, the last entries and the running timer of the
     *   current user.
     */
    public function workhours(): array
    {
        $table = $this->fetchTable('Projects.ProjectsWorkhours');
        $scope = fn() => $this->user->applyScope('index', $table->find())
            ->where(['ProjectsWorkhours.project_id' => $this->project->id]);

        $sum = $scope();
        $byUser = $sum
            ->select(['user_id' => 'ProjectsWorkhours.user_id', 'seconds' => $sum->func()->sum('duration')])
            ->groupBy(['ProjectsWorkhours.user_id'])
            ->disableHydration()
            ->all()
            ->combine('user_id', fn(array $row): int => (int)$row['seconds'])
            ->toArray();
        arsort($byUser);

        return [
            'total' => (int)array_sum($byUser),
            'byUser' => $byUser,
            'last' => $scope()
                ->where(['OR' => [
                    'ProjectsWorkhours.is_running IS' => null,
                    'ProjectsWorkhours.is_running' => false,
                ]])
                ->orderBy(['ProjectsWorkhours.started' => 'DESC'])
                ->limit(self::LAST_HOURS)
                ->all()
                ->toList(),
            'timer' => $scope()
                ->where(['ProjectsWorkhours.is_running' => true, 'ProjectsWorkhours.user_id' => $this->user->id])
                ->first(),
        ];
    }

    /**
     * Open deadlines of the overview and of the procedures, the earliest first.
     *
     * @param \Projects\Lib\KnowledgeBase\KbDocument|null $knowledge Overview.
     * @param array<\Cake\Datasource\EntityInterface> $cases Authority cases.
     * @param array<string, mixed> $summary Summary of the cases, see AuthorityWorkflow::summary().
     * @return array<int, array<string, mixed>> Date (Y-m-d), days until it, and the item or the case with its event.
     */
    public function deadlines(?KbDocument $knowledge, array $cases, array $summary): array
    {
        $deadlines = [];
        foreach ($knowledge?->items('deadlines') ?? [] as $item) {
            if ($item->isOpen()) {
                $deadlines[] = ['date' => $item->date, 'item' => $item];
            }
        }
        foreach ($cases as $case) {
            $row = $summary['rows'][$case->id] ?? [];
            $events = ($row['requests'] ?? []) + ($row['demands'] ?? []);
            $last = $row['last'] ?? null;
            // A request or a demand counts only while it is open.
            if ($last && !in_array($last->kind, ['request', 'demand'], true) && $row['status'] !== 'exempt') {
                $events[$last->id] = $last;
            }
            foreach ($events as $event) {
                if ($event->date_due) {
                    $deadlines[] = [
                        'date' => $event->date_due->format('Y-m-d'),
                        'case' => $case,
                        'event' => $event,
                    ];
                }
            }
        }
        foreach ($deadlines as $index => $deadline) {
            $deadlines[$index]['days'] = $deadline['date'] === null ? null : $this->daysUntil($deadline['date']);
        }
        // Deadlines without a date come last.
        usort($deadlines, fn(array $a, array $b): int => ($a['date'] ?? '9999') <=> ($b['date'] ?? '9999'));

        return $deadlines;
    }

    /**
     * The nearest deadline for the headline: how many are overdue and which one is next.
     *
     * @param array<int, array<string, mixed>> $deadlines Deadlines, see deadlines().
     * @return array{next: string|null, overdue: int}|null Null when there is nothing urgent enough.
     */
    public static function headline(array $deadlines): ?array
    {
        $overdue = 0;
        $next = null;
        foreach ($deadlines as $deadline) {
            if ($deadline['days'] === null) {
                continue;
            }
            if ($deadline['days'] < 0) {
                $overdue++;
            } elseif ($next === null) {
                $next = $deadline;
            }
        }
        if ($overdue === 0 && ($next === null || $next['days'] > self::HEADLINE_DAYS)) {
            return null;
        }

        return ['next' => $next['date'] ?? null, 'overdue' => $overdue];
    }

    /**
     * Names of users by id, inactive ones included.
     *
     * @param array<int, string|null> $ids User ids.
     * @return array<string, string>
     */
    public function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }

        $names = [];
        $users = $this->fetchTable('App.Users')->find()->select(['id', 'name'])->where(['id IN' => $ids])->all();
        foreach ($users as $user) {
            $names[(string)$user->get('id')] = (string)$user->get('name');
        }

        return $names;
    }

    /**
     * @param string $date Date, Y-m-d.
     * @return int Negative when the date has passed.
     */
    private function daysUntil(string $date): int
    {
        $from = new DateTimeImmutable(($this->today ?? Date::today())->format('Y-m-d'));

        return (int)$from->diff(new DateTimeImmutable($date))->format('%r%a');
    }
}
