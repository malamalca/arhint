<?php
declare(strict_types=1);

use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Routing\Router;
use Projects\Lib\AuthorityType;
use Projects\Lib\AuthorityWorkflow;
use Projects\Lib\KnowledgeBase\KbCalendar;
use Projects\Lib\ProjectDashboardLayout;
use Projects\Lib\ProjectOverview;

/**
 * Work centre of a project: everything about it on one page, without tabs.
 *
 * @var \App\View\AppView $this
 * @var \Projects\Model\Entity\Project $project
 * @var bool $hasCde
 * @var \Projects\Lib\KnowledgeBase\KbDocument|null $kbDocument
 * @var bool $kbPending
 * @var array<\Cake\Datasource\EntityInterface> $authorityCases
 * @var array<\Cake\Datasource\EntityInterface> $authorityReviews
 * @var array<string, mixed> $authoritySummary
 * @var array<int, array<string, mixed>> $deadlines
 * @var array<int, \Projects\Model\Entity\ProjectsMilestone> $milestones
 * @var array<string, array<int, \Projects\Model\Entity\ProjectsTask>> $openTasks
 * @var array<string, mixed> $workhours
 * @var array{entries: array<int, \App\Model\Entity\Log>, total: int} $logs
 * @var array<string, string> $names
 * @var array<string, string> $projectsStatuses
 * @var array<int, int> $weeks
 */
$this->loadHelper('Projects.ProjectDashboard');
$this->Html->script('Projects.project-dashboard.js', ['block' => 'script']);
$builder = $this->ProjectDashboard;
$isAdmin = $this->getCurrentUser()->hasRole('admin');
$isEditor = $this->getCurrentUser()->hasRole('editor');
$here = fn(string $panel): string => Router::normalize([
    'plugin' => 'Projects', 'controller' => 'Projects', 'action' => 'view', $project->id, '?' => ['tab' => $panel],
]);

// Deadlines of the overview can be added to the personal calendar of users who use the calendar.
$kbLinked = (new KbCalendar())->linksFor($project, $this->getCurrentUser());
$calendarData = [];
if ($kbLinked !== null) {
    $this->Html->script('Projects.projects-kb-calendar.js', ['block' => 'script']);
    $calendarData = [
        'data-calendar-url' => Router::url([
            'plugin' => 'Projects', 'controller' => 'ProjectsKnowledge', 'action' => 'calendar', $project->id,
        ]),
        'data-text-add' => __d('projects', 'Add to my calendar'),
        'data-text-remove' => __d('projects', 'Remove from my calendar'),
        'data-text-error' => __d('projects', 'Request failed. Please try again.'),
    ];
}

// What can be added: url or menu, and the popup with its form.
$forProject = ['?' => ['project' => $project->id]];
$casePopup = fn(string $type): array => [
    'title' => AuthorityType::addLabels()[$type], 'focus' => '#authority-contact-title', 'reload' => true,
];
$caseUrl = fn(string $type): array => [
    'controller' => 'ProjectsAuthorities', 'action' => 'editCase',
    '?' => ['project' => $project->id] + ($type === AuthorityType::OPINION ? [] : ['type' => $type]),
];
$add = [];
if ($isEditor) {
    $add['log'] = [['controller' => 'ProjectsLogs', 'action' => 'edit'] + $forProject, ['popup' => [
        'title' => __d('projects', 'Add Log'), 'focus' => '.ProseMirror, #projects-logs-descript:visible',
    ]]];
    $add['task'] = [[
        'controller' => 'ProjectsTasks', 'action' => 'edit',
        '?' => ['project' => $project->id, 'redirect' => $here('milestones')],
    ], ['popup' => ['title' => __d('projects', 'Add Task'), 'focus' => '#title']]];
    $add['workhour'] = [[
        'controller' => 'ProjectsWorkhours', 'action' => 'edit',
        '?' => ['project' => $project->id, 'redirect' => $here('workhours')],
    ], ['popup' => ['title' => __d('projects', 'Add Workhour'), 'focus' => '#projects-work-descript']]];

    // An event belongs to a case. The first case is entered on the way when the project has none.
    $eventMenu = [];
    foreach ($authorityCases as $case) {
        if (AuthorityWorkflow::isExempt($case)) {
            continue;
        }
        $type = AuthorityType::of($case);
        $eventMenu[] = [
            'title' => (AuthorityType::isPermit($type) ? AuthorityType::labels()[$type] . ' · ' : '') . $case->title,
            'url' => ['controller' => 'ProjectsAuthorities', 'action' => 'event', $case->id],
            'popup' => [
                'title' => $case->title . ' · ' . __d('projects', 'Record procedure event'),
                'focus' => '#authority-event-kind',
                'reload' => true,
            ],
        ];
    }
    $eventUrl = Router::url(['controller' => 'ProjectsAuthorities', 'action' => 'event', '__ID__']);
    $add['event'] = $eventMenu ? [null, ['menu' => $eventMenu]] :
        [$caseUrl(AuthorityType::OPINION), ['popup' => $casePopup(AuthorityType::OPINION) + ['next' => $eventUrl]]];

    $add['authority'] = [$caseUrl(AuthorityType::OPINION), ['popup' => $casePopup(AuthorityType::OPINION)]];
    $add['permit'] = [null, ['menu' => array_map(fn(string $type): array => [
        'title' => AuthorityType::labels()[$type], 'url' => $caseUrl($type), 'popup' => $casePopup($type),
    ], [AuthorityType::BUILDING_PERMIT, AuthorityType::USE_PERMIT])]];
}
if ($isAdmin) {
    $add['milestone'] = [['controller' => 'ProjectsMilestones', 'action' => 'edit'] + $forProject, ['popup' => [
        'title' => __d('projects', 'Add Milestone'), 'focus' => '#projects-milestone-title',
    ]]];
    $add['user'] = [['action' => 'user', $project->id], []];
    $add['descript'] = [['action' => 'edit', $project->id], []];
}

// Figures of the header strip, by importance.
$figures = [];
$headline = ProjectOverview::headline($deadlines);
if ($headline !== null) {
    $figures['deadlines'] = [
        'icon' => 'event',
        'value' => $headline['next'] ? $builder->day($headline['next']) : '–',
        'label' => __d('projects', 'Next deadline'),
        'alert' => $headline['overdue'] ? __d('projects', '{0} overdue', $headline['overdue']) : null,
    ];
}
if ($authoritySummary['required'] > 0) {
    $waiting = 0;
    $toSubmit = 0;
    foreach ($authorityCases as $case) {
        $status = $authoritySummary['rows'][$case->id]['status'];
        if (AuthorityType::of($case) === AuthorityType::OPINION) {
            $waiting += (int)($status === 'waiting');
            $toSubmit += (int)in_array($status, ['unsubmitted', 'followup', 'supplement'], true);
        }
    }
    $figures['procedures'] = [
        'icon' => 'account_balance',
        'value' => __d('projects', '{0} of {1}', $authoritySummary['complete'], $authoritySummary['required']),
        'label' => __d('projects', 'Opinions received'),
        'note' => implode(' · ', array_filter([
            $waiting ? __d('projects', 'waiting {0}', $waiting) : null,
            $toSubmit ? __d('projects', 'to submit {0}', $toSubmit) : null,
        ])),
    ];
}
if ($milestones) {
    $allOpen = array_merge(...array_values($openTasks));
    $unassigned = count(array_filter($allOpen, fn($task): bool => empty($task->assigned_user_id)));
    $figures['milestones'] = [
        'icon' => 'check_box',
        'value' => (string)count($allOpen),
        'label' => __d('projects', 'Open tasks'),
        'note' => $unassigned ? __d('projects', 'unassigned {0}', $unassigned) : '',
    ];
}
if ($workhours['total'] > 0) {
    $figures['workhours'] = [
        'icon' => 'schedule',
        'value' => $this->Arhint->duration($workhours['total']),
        'label' => $isAdmin ? __d('projects', 'Working hours') : __d('projects', 'My working hours'),
    ];
}
$openItems = $kbDocument?->openCounts() ?? [];
if (!empty($openItems['warnings'])) {
    $figures['state'] = [
        'icon' => 'warning',
        'value' => (string)$openItems['warnings'],
        'label' => __d('projects', 'Open warnings'),
        'note' => empty($openItems['open_questions']) ? '' :
            __d('projects', 'questions {0}', $openItems['open_questions']),
    ];
}

// Panels; one without a body has no data yet and is offered in the last row instead.
$button = fn(string $title, string $key, array $options = []): string => !isset($add[$key]) ? '' :
    $builder->button($title, 'add', $add[$key][0], $options + $add[$key][1]);
$hasState = $kbDocument ? (bool)$kbDocument->displayBlocks() : trim((string)$project->descript) !== '';
$showClosed = $this->getRequest()->getQuery('ms') === 'closed';
$closed = count(array_filter($milestones, fn($milestone): bool => (bool)$milestone->date_complete));
$milestoneFilter = '';
foreach (
    [
        [__d('projects', 'Open'), null, count($milestones) - $closed, !$showClosed],
        [__d('projects', 'Closed'), 'closed', $closed, $showClosed],
    ] as [$title, $value, $count, $active]
) {
    $milestoneFilter .= $this->Html->link($title . ' ' . $count, [
        $project->id, '?' => array_filter(['tab' => 'milestones', 'ms' => $value]),
    ], ['class' => $active ? 'active' : '']);
}
$timer = !$isEditor ? '' : $builder->post(
    '<i class="material-icons">' . ($workhours['timer'] ? 'stop' : 'play_arrow') . '</i>' . h($workhours['timer'] ?
        __d('projects', 'Stop (since {0})', $workhours['timer']->started->i18nFormat('HH:mm')) :
        __d('projects', 'Timer')),
    ['controller' => 'ProjectsWorkhours', 'action' => 'timer', $project->id],
    ['mode' => $workhours['timer'] ? 'stop' : 'start'],
    ['class' => 'btn-small ' . ($workhours['timer'] ? 'filled' : 'tonal'), 'escapeTitle' => false],
);

$dashboard = new ArrayObject([
    'project' => $project,
    'entries' => array_filter([
        'log' => $button(__d('projects', 'Log'), 'log', ['kind' => 'filled']),
        'task' => $button(__d('projects', 'Task'), 'task', ['kind' => 'filled']),
        'workhour' => $button(__d('projects', 'Hours'), 'workhour', ['kind' => 'filled']),
        'event' => $button(__d('projects', 'Event'), 'event'),
        'authority' => $button(__d('projects', 'Authority'), 'authority'),
        'permit' => $button(__d('projects', 'Permit'), 'permit'),
        'milestone' => $button(__d('projects', 'Milestone'), 'milestone'),
    ]),
    'figures' => $figures,
    'panels' => [
        'state' => [
            'title' => $kbDocument ? __d('projects', 'Project status') : __d('projects', 'Project description'),
            'icon' => 'subject',
            'actions' => !$kbDocument ? '' : $builder->button(
                __d('projects', 'History'),
                'history',
                ['action' => 'history', $project->id],
                ['kind' => 'text'],
            ),
            'body' => $hasState ?
                $this->element('Projects.dashboard/state', compact('project', 'kbDocument', 'kbPending')) : null,
            'add' => $button(__d('projects', 'Project description'), 'descript', ['kind' => 'empty']),
        ],
        'procedures' => [
            'title' => __d('projects', 'Procedures'),
            'icon' => 'account_balance',
            'actions' => $button(__d('projects', 'Authority'), 'authority') .
                $button(__d('projects', 'Permit'), 'permit'),
            'body' => $authorityCases || $authorityReviews ? $this->element('Projects.authorities_list', [
                'cases' => $authorityCases, 'summary' => $authoritySummary, 'reviews' => $authorityReviews,
            ]) : null,
            'add' => $button(__d('projects', 'Procedures'), 'authority', ['kind' => 'empty']),
        ],
        'milestones' => [
            'title' => __d('projects', 'Milestones and tasks'),
            'icon' => 'flag',
            'actions' => '<span class="pd-filter">' . $milestoneFilter . '</span>' .
                $button(__d('projects', 'Milestone'), 'milestone'),
            'body' => $milestones ? $this->element('Projects.dashboard/milestones', [
                'milestones' => $milestones, 'openTasks' => $openTasks, 'names' => $names,
                'showClosed' => $showClosed, 'here' => $here('milestones'),
            ]) : null,
            'add' => $button(
                __d('projects', 'Milestones and tasks'),
                isset($add['milestone']) ? 'milestone' : 'task',
                ['kind' => 'empty'],
            ),
        ],
        'deadlines' => [
            'title' => __d('projects', 'Deadlines'),
            'icon' => 'event',
            'body' => $deadlines ?
                $this->element('Projects.dashboard/deadlines', compact('project', 'deadlines', 'kbLinked')) : null,
        ],
        'logs' => [
            'title' => __d('projects', 'Logs'),
            'icon' => 'forum',
            'actions' => $button(__d('projects', 'Log'), 'log'),
            'body' => $logs['entries'] ? $this->element('Projects.dashboard/logs', compact('logs', 'names')) : null,
            'add' => $button(__d('projects', 'Logs'), 'log', ['kind' => 'empty']),
        ],
        'workhours' => [
            'title' => __d('projects', 'Working hours'),
            'icon' => 'schedule',
            'actions' => $timer . $button(__d('projects', 'Hours'), 'workhour'),
            'body' => $workhours['byUser'] ? $this->element('Projects.dashboard/workhours', [
                'project' => $project, 'workhours' => $workhours, 'names' => $names, 'here' => $here('workhours'),
            ]) : null,
            'add' => $button(__d('projects', 'Working hours'), 'workhour', ['kind' => 'empty']),
        ],
        'users' => [
            'title' => __d('projects', 'Users'),
            'icon' => 'group',
            'actions' => $button(__d('projects', 'User'), 'user'),
            'body' => $isAdmin && $project->users ?
                $this->element('Projects.dashboard/users', compact('project')) : null,
            'add' => $button(__d('projects', 'Users'), 'user', ['kind' => 'empty']),
        ],
    ],
]);

// Other plugins add their panels, figures and buttons.
EventManager::instance()->dispatch(new Event('App.Dashboard.Projects.Projects.view', $this, [$dashboard]));

$entries = $dashboard['entries'];
if (isset($add['user'])) {
    $entries['user'] = $button(__d('projects', 'User'), 'user');
}
$panels = $dashboard['panels'];
$filled = array_filter($panels, fn(array $panel): bool => ($panel['body'] ?? null) !== null);
$missing = array_filter(array_column(array_diff_key($panels, $filled), 'add'));

$html = '';
if ($filled) {
    foreach (ProjectDashboardLayout::arrange(array_keys($filled)) as $cell) {
        $html .= '<div class="pd-cell ' . $cell['class'] . '">';
        foreach ($cell['panels'] as $key) {
            $html .= $builder->panel($key, $filled[$key]);
        }
        $html .= '</div>';
    }
} else {
    $html = '<div class="pd-cell">' . $builder->panel('start', [
        'title' => __d('projects', 'Start of the project'),
        'icon' => 'assignment',
        'body' => '<p>' . h($missing ?
            __d('projects', 'The project has no data yet. Start with any of these:') :
            __d('projects', 'The project has no data yet.')) .
            '</p><div class="pd-missing">' . implode('', $missing) . '</div>',
    ]) . '</div>';
}

// A few figures alone say less than the panels below them.
$strip = '';
if (count($dashboard['figures']) >= 3) {
    $order = array_flip(['deadlines', 'procedures', 'milestones', 'workhours', 'invoices', 'state', 'documents']);
    $sorted = $dashboard['figures'];
    uksort($sorted, fn(string $a, string $b): int => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));
    foreach (array_slice($sorted, 0, 5) as $key => $figure) {
        $strip .= '<a href="#project-' . h($key) . '"><i class="material-icons">' .
            h($figure['icon']) . '</i><span><b>' .
            h($figure['value']) . '</b><span class="pd-small">' . h($figure['label']) .
            (empty($figure['alert']) ? '' : '<br><span class="alert">' . h($figure['alert']) . '</span>') .
            (empty($figure['note']) ? '' : '<br>' . h($figure['note'])) . '</span></span></a>';
    }
    $strip = '<div class="pd-figures">' . $strip . '</div>';
}

$this->set('pageTitle', h($project->no . ' ' . $project->title));

echo $this->Lil->panels([
    // The title is a part of the header below.
    'title_for_layout' => '&nbsp;',
    'menu' => [
        'edit' => [
            'title' => __d('projects', 'Edit'),
            'visible' => $isAdmin,
            'url' => ['action' => 'edit', $project->id],
        ],
        'delete' => [
            'method' => 'post',
            'title' => __d('projects', 'Delete'),
            'visible' => $isAdmin,
            'url' => ['action' => 'delete', $project->id],
            'params' => ['confirm' => __d('projects', 'Are you sure you want to delete this project?')],
        ],
    ],
    'entity' => $project,
    'pre' => '<div class="project-dashboard"' . $this->Html->templater()->formatAttributes($calendarData) . '>',
    'panels' => [
        'header' => $this->element('Projects.dashboard/header', compact(
            'project',
            'hasCde',
            'projectsStatuses',
            'weeks',
            'entries',
        )),
        'figures' => $strip,
        'grid' => '<div class="pd-grid">' . $html . '</div>',
        'missing' => $filled && $missing ? '<div class="pd-missing"><span class="muted">' .
            h(__d('projects', 'No data yet')) . ':</span>' . implode('', $missing) . '</div>' : null,
    ],
    'post' => '</div>',
], 'Projects.Projects.view');
