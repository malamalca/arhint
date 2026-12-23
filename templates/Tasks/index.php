<?php
/**
 * All tasks of the user, laid out like the other index pages (e.g. travel orders).
 *
 * @var \App\View\AppView $this
 * @var iterable<\App\Model\Entity\Task> $tasks
 * @var array<string, mixed> $filter
 * @var array<string, mixed> $users
 * @var array<string, \App\Model\Entity\TasksFolder> $folders
 * @var array{open: int, closed: int} $counts
 * @var string $status
 * @var string $search
 */

use App\Lib\TasksUtils;
use Cake\Routing\Router;

$query = array_filter($this->getRequest()->getQueryParams(), fn($value) => $value !== '' && $value !== null);
$withQuery = fn(array $changes): array => ['?' => array_filter(
    array_merge($query, $changes),
    fn($value) => $value !== '' && $value !== null,
)];

$folderId = (string)($filter['folder'] ?? '');
$due = (string)($filter['due'] ?? '');
$dueTitles = TasksUtils::dueFilterTitles();

$this->set('pageTitle', __d('tasks', 'Tasks') . ($folderId ? ' :: ' . h($folders[$folderId]->display_title) : ''));

// LIST (FOLDER) FILTER DROPDOWN
$popupFolders = ['items' => [[
    'title' => __d('tasks', 'All lists'),
    'active' => $folderId === '',
    'url' => $withQuery(['folder' => null]),
    'params' => ['class' => 'nowrap'],
]]];
foreach ($folders as $folder) {
    $popupFolders['items'][] = [
        'title' => h($folder->display_title),
        'active' => $folderId === $folder->id,
        'url' => $withQuery(['folder' => $folderId === $folder->id ? null : $folder->id]),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupFolders = $this->Lil->popup('tasks-folders', $popupFolders, true);

// DUE FILTER DROPDOWN
$popupDue = ['items' => [[
    'title' => __d('tasks', 'Any Due Date'),
    'active' => $due === '',
    'url' => $withQuery(['due' => null]),
    'params' => ['class' => 'nowrap'],
]]];
foreach ($dueTitles as $value => $dueTitle) {
    $popupDue['items'][] = [
        'title' => h($dueTitle),
        'active' => $due === $value,
        'url' => $withQuery(['due' => $due === $value ? null : $value]),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupDue = $this->Lil->popup('tasks-due', $popupDue, true);

$addUrl = $this->Url->build(
    ['action' => 'edit', '?' => array_filter(['folder' => $folderId])],
    ['escape' => false],
);

$tableIndex = [
    'title_for_layout' => h(__d('tasks', 'Tasks')),
    'menu' => [
        'add' => [
            'title' => __d('tasks', 'Add Task'),
            'visible' => true,
            'url' => ['action' => 'edit', '?' => array_filter(['folder' => $folderId])],
            'params' => ['class' => 'task-edit', 'data-title' => __d('tasks', 'Add Task')],
        ],
    ],
    'pre' => '<div id="panel-index" class="tasks-page">',
    'post' => '</div>',
    'panels' => [
        'search' => '<div id="panel-search">' .
            sprintf('<form method="get" action="%s">', Router::url()) .
            implode('', array_map(
                fn($name) => isset($query[$name])
                    ? sprintf('<input type="hidden" name="%s" value="%s" />', $name, h($query[$name]))
                    : '',
                ['folder', 'due', 'completed'],
            )) .
            sprintf(
                '<input name="q" id="query" value="%s" placeholder="%s" />',
                h($search),
                h(__d('tasks', 'Search tasks')),
            ) .
            '<button type="submit" class="btn-small tonal" id="btn-search">' .
            '<i class="material-icons">search</i></button>' .
            '</form>' .
            sprintf(
                '<a href="%2$s" class="btn-small filled task-edit" id="btn-add" data-title="%3$s">' .
                '<i class="material-icons">add</i>%1$s</a>',
                h(__d('tasks', 'New')),
                h($addUrl),
                h(__d('tasks', 'Add Task')),
            ) .
            '</div>',
        'filter' => '<div id="panel-filter">' .
            '<div id="panel-counters">' .
                $this->Html->link(
                    h(__d('tasks', 'Open')) . sprintf('<span class="badge">%d</span>', $counts['open']),
                    $withQuery(['completed' => null]),
                    ['class' => 'btn text' . ($status === 'open' ? ' active' : ''), 'escape' => false],
                ) .
                $this->Html->link(
                    h(__d('tasks', 'Completed')) . sprintf('<span class="badge">%d</span>', $counts['closed']),
                    $withQuery(['completed' => 'only']),
                    ['class' => 'btn text' . ($status === 'closed' ? ' active' : ''), 'escape' => false],
                ) .
            '</div>' .
            '<ul id="panel-filters">' .
            ($folders ? sprintf(
                '<li><a href="#" class="btn text dropdown-trigger-costum%s" data-target="dropdown-tasks-folders">'
                . '%s &#128899;</a></li>',
                $folderId !== '' ? ' active' : '',
                h($folderId !== '' ? $folders[$folderId]->display_title : __d('tasks', 'List')),
            ) : '') .
            sprintf(
                '<li><a href="#" class="btn text dropdown-trigger-costum%s" data-target="dropdown-tasks-due">'
                . '<i class="material-icons">event</i>%s &#128899;</a></li>',
                $due !== '' ? ' active' : '',
                h($dueTitles[$due] ?? __d('tasks', 'Due')),
            ) .
            '</ul>' .
            $popupFolders .
            $popupDue .
            '</div>',
        'rows' => [
            'params' => ['id' => 'panel-list'],
            'lines' => [],
        ],
        'footer' => [
            'params' => ['id' => 'panel-footer'],
            'lines' => [
                sprintf(
                    '<span class="tasks-footer-count">%s</span>',
                    h(__dn('tasks', '{0} task', '{0} tasks', $tasks->count(), $tasks->count())),
                ),
            ],
        ],
    ],
];

if ($tasks->isEmpty()) {
    $tableIndex['panels']['rows']['lines'][] =
        '<div id="no-rows-found">' .
        '<h4>' . h(__d('tasks', 'No tasks found.')) . '</h4>' .
        '<p>' . h(__d('tasks', 'Try adjusting your search filters.')) . '</p>' .
        '</div>';
} else {
    foreach ($tasks as $task) {
        $tableIndex['panels']['rows']['lines'][] = $this->element('Tasks/row', [
            'task' => $task,
            'users' => $users,
            'query' => $query,
            'defaultFolderId' => $defaultFolderId,
        ]);
    }
}

echo $this->Lil->panels($tableIndex, 'Tasks.index');
?>
<script type="text/javascript">
    document.addEventListener("DOMContentLoaded", function() {
        document.querySelectorAll("#panel-index .dropdown-trigger-costum").forEach((dropdown) => {
            M.Dropdown.init(dropdown, {
                constrainWidth: false,
                coverTrigger: false,
            });
        });
    });
</script>
<?= $this->Html->script('tasks.js', ['block' => 'script']) ?>
