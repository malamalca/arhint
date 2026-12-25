<?php

use Cake\Routing\Router;
use Cake\Utility\Hash;

$pageTitle = __d('projects', 'Workhours');

// FILTER by user
$popupUsers = ['items' => [[
    'title' => __d('projects', 'All Users'),
    'active' => $filter->get('user') === null,
    'url' => ['?' => ['q' => $filter->buildQuery('user', null)]],
    'params' => ['class' => 'nowrap'],
]]];
foreach ($users as $user) {
    $popupUsers['items'][] = [
        'title' => $user->name,
        'url' => ['?' => ['q' => $filter->buildQuery('user', (string)$user)]],
        'active' => $filter->check('user', $user->name),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupUsers = $this->Lil->popup('users', $popupUsers, true);

// FILTER by project
$popupProjects = ['items' => [[
    'title' => __d('projects', 'All Projects'),
    'active' => $filter->get('project') === null,
    'url' => ['?' => ['q' => $filter->buildQuery('project', null)]],
    'params' => ['class' => 'nowrap'],
]]];
foreach ($projects as $project) {
    $popupProjects['items'][] = [
        'title' => h($project),
        'url' => ['?' => ['q' => $filter->buildQuery('project', (string)$project->title)]],
        'active' => $filter->check('project', (string)$project->title),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupProjects = $this->Lil->popup('projects', $popupProjects, true);

$popupSort = $this->element('Projects.sort_options', [
    'filter' => $filter, 'route' => [], 'withComments' => false,
]);
$sort = strtolower((string)($filter->get('sort') ?: 'created-desc'));
$sortLabel = str_starts_with($sort, 'comments')
    ? (str_ends_with($sort, '-desc') ? __d('projects', 'Descending') : __d('projects', 'Ascending'))
    : (str_ends_with($sort, '-desc') ? __d('projects', 'Newest') : __d('projects', 'Oldest'));

$bulkForm = $this->Form->create(null, ['type' => 'post', 'url' => ['action' => 'bulk']]);
$this->Form->unlockField('ids')->unlockField('action');

$tableIndex = [
    'title_for_layout' => $pageTitle,
    'actions' => ['lines' => [$popupUsers, $popupProjects, $popupSort]],
    'pre' => '<div id="panel-index">',
    'post' => '</div>',
    'panels' => [
        'search' => '<div id="panel-search">' .
            sprintf('<form method="get" action="%s">', Router::url()) .
            sprintf('<input name="q" id="query" value="%s" />', htmlspecialchars($this->request->getQuery('q', ''))) .
            '<button type="submit" class="btn-small tonal" id="btn-search"><i class="material-icons">search</i></button>' .
            '</form>' .
            sprintf(
                '<a href="%2$s" class="btn-small filled" id="btn-add"><i class="material-icons">add</i>%1$s</a>',
                __d('projects', 'New Workhour'),
                $this->Url->build([
                    'action' => 'edit',
                    '?' => [
                        'redirect' => Router::url(null, true),
                    ],
                ]),
            ) .
            '</div>',
        'form_start' => $bulkForm,
        'from_redirect' => $this->Form->hidden('redirect', ['value' => Router::url(null, true)]),
        'filter' => '<div id="panel-filter">' .
            '<div class="checkbox"><input type="checkbox" id="select-all-hours" /></div>' .
            '<div id="panel-counters">' .
                $this->Html->link(
                    h(__d('projects', 'Open')) . sprintf('<span class="badge">%d</span>', $workhourCount['open']),
                    ['?' => ['q' => $filter->buildQuery('status', $filter->check('status', 'open') ? null : 'open')]],
                    ['class' => 'btn text' . ($filter->check('status', 'open') ? ' active' : ''), 'escape' => false],
                ) .
                $this->Html->link(
                    h(__d('projects', 'Closed')) . sprintf('<span class="badge">%d</span>', $workhourCount['closed']),
                    ['?' => ['q' => $filter->buildQuery('status', $filter->check('status', 'closed') ? null : 'closed')]],
                    ['class' => 'btn text' . ($filter->check('status', 'closed') ? ' active' : ''), 'escape' => false],
                ) .
            '</div>' .
            '<ul id="panel-filters">' .
            sprintf('<li><a href="#" class="btn text dropdown-trigger-costum" data-target="dropdown-users">%s &#128899;</a></li>', __d('projects', 'User')) .
            sprintf('<li><a href="#" class="btn text dropdown-trigger-costum" data-target="dropdown-projects">%s &#128899;</a></li>', __d('projects', 'Project')) .
            sprintf('<li><a href="#" class="btn text dropdown-trigger-costum" data-target="dropdown-sort"><i class="material-icons">sort</i>%s &#128899;</a></li>', h($sortLabel)) .
            '</ul>' .
            '<div id="panel-actions" style="display:none;">' .
                $this->Form->button(__d('projects', 'Delete Selected'), [
                    'type' => 'submit',
                    'name' => 'action',
                    'value' => 'delete',
                    'confirm' => __d('projects', 'Are you sure you want to delete the selected workhours? This action cannot be undone.'),
                ]) .
                ($this->getCurrentUser()->hasRole('admin') ? $this->Form->button(__d('projects', 'Approve Selected'), [
                    'type' => 'submit',
                    'name' => 'action',
                    'value' => 'approve',
                    'confirm' => __d('projects', 'Are you sure you want to approve all selected workhours?'),
                ]) : '') .
            '</div>' .
            '</div>',
        'tasks' => [
            'params' => ['id' => 'panel-list'],
            'lines' => [],
        ],
        'form_end' => $this->Form->end(),
        'footer' => [
            'params' => ['id' => 'panel-footer'],
            'lines' => [
                '<ul class="paginator">' .
                $this->Paginator->numbers(['first' => 1, 'last' => 1, 'modulus' => 3]) .
                '</ul>',
            ],
        ],
    ],
];

// errors
$errors = $filter->getErrors();
if (count($errors)) {
    $errors = Hash::extract($errors, '{*}.{*}');
    $errorsPanel = ['errors' =>
        '<div id="panel-errors">' .
            '<div><i class="material-icons">warning</i>' .
            __dn('projects', 'Filter contains one issue:', 'Filter contains {0} issues:', count($errors), count($errors)) .
            '</div>' .
            '<ul>' .
            '<li>' . implode('</li><li>', $errors) . '</li>' .
            '</ul>' .
        '</div>',
    ];

    $this->Lil->insertIntoArray($tableIndex['panels'], $errorsPanel, ['after' => 'search']);
}

if ($projectsWorkhours->items()->isEmpty()) {
    $tableIndex['panels']['tasks']['lines'][] =
        '<div id="no-rows-found">' .
        '<h4>' . __d('projects', 'No workhours found.') . '</h4>' .
        '<p>' . __d('projects', 'Try adjusting your search filters.') . '</p>' .
        '</div>';
} else {
    foreach ($projectsWorkhours as $workhour) {
        $canEdit = $this->getCurrentUser()->hasRole('admin') ||
            (empty($workhour->dat_confirmed) && ($this->getCurrentUser()->id == $workhour->user_id));

        $tableIndex['panels']['tasks']['lines'][] = $this->element('Projects.workhour_row', [
            'workhour' => $workhour,
            'canEdit' => $canEdit,
        ]);
    }
}

echo $this->Lil->panels($tableIndex, 'Projects.ProjectsWorkhours.index');
?>
<script type="text/javascript">

    document.addEventListener("DOMContentLoaded", function() {
        const elems = document.querySelectorAll(".dropdown-trigger-costum");
        elems.forEach((dropdown) => {
            M.Dropdown.init(dropdown, {
                constrainWidth: false,
                coverTrigger: false,
            });
        });

        $("#btn-add").modalPopup({
            title: "<?= __d('projects', 'Add Workhour') ?>",
            onOpen: function(popup) {
                $("#descript", popup).focus();
            }
        });

        function updateWorkhourActionsVisibility() {
            var anyChecked = false;
            var allChecked = true;
            $("div.panel-row div.checkbox input").each(function() {
                anyChecked = anyChecked || $(this).prop("checked");
                allChecked = allChecked && $(this).prop("checked");
            });

            $("#select-all-hours").prop("checked", allChecked);
            if (!allChecked && anyChecked) {
                $("#select-all-hours").addClass("somechecked");
            } else {
                $("#select-all-hours").removeClass("somechecked");
            }

            if (anyChecked) {
                $("#panel-actions").show();
                $("#panel-filters").hide();
                $("#panel-counters").hide();
            } else {
                $("#panel-actions").hide();
                $("#panel-filters").show();
                $("#panel-counters").show();
            }
        }

        $("#select-all-hours").on("change", function(e) {
            $("div.panel-row div.checkbox input").prop("checked", $(this).prop("checked"));
            updateWorkhourActionsVisibility();
        });
        $("div.panel-row div.checkbox input").on("change", function(e) {
            updateWorkhourActionsVisibility();
        });
    });
</script>
