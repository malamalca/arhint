<?php
use Cake\Routing\Router;
use Projects\Lib\ProjectsFuncs;

// FILTER by active
$activeLink = $this->Html->link(
    empty($filter['inactive']) ? __d('projects', 'Active') : __d('projects', 'All'),
    ['action' => 'filter'],
    ['class' => 'dropdown-trigger', 'id' => 'filter-active', 'data-target' => 'dropdown-active']
);
$popupActive = ['items' => [
    ['title' => __d('projects', 'Active'), 'url' => ['?' => array_merge($this->getRequest()->getQuery(), ['inactive' => null])]],
    ['title' => __d('projects', 'All'), 'url' => ['?' => array_merge($this->getRequest()->getQuery(), ['inactive' => 1])]],
]];
$popupActive = $this->Lil->popup('active', $popupActive, true);

// FILTER by status
$activeStatus = $this->getRequest()->getQuery('status', '');
$statusLink = $this->Html->link(
    $projectsStatuses[$activeStatus] ?? __d('projects', 'All Statuses'),
    ['action' => 'filter'],
    ['class' => 'dropdown-trigger', 'id' => 'filter-status', 'data-target' => 'dropdown-status'],
);
$popupStatus = ['items' => [[
    'title' => __d('projects', 'All Statuses'),
    'url' => ['?' => array_merge($this->getRequest()->getQuery(), ['status' => null])],
    'params' => ['class' => 'nowrap'],
]]];
foreach ($projectsStatuses as $statusId => $statusTitle) {
    $popupStatus['items'][] = [
        'title' => $statusTitle,
        'url' => ['?' => array_merge($this->getRequest()->getQuery(), ['status' => $statusId])],
        'active' => ($activeStatus == $statusId),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupStatus = $this->Lil->popup('status', $popupStatus, true);

// PAGE title
$filterTitle = __d('projects', '{0} Projects for {1}', [$activeLink, $statusLink]);
$index = [
    'title_for_layout' => $filterTitle,
    'menu' => [
        'add' => [
            'title' => __d('projects', 'Add'),
            'visible' => $this->getCurrentUser()->hasRole('admin'),
            'url' => [
                'action' => 'edit',
            ],
        ],
    ],
    'actions' => ['lines' => [$popupActive, $popupStatus]],
    'table' => [
        'pre' => $this->Arhint->searchPanel($this->getRequest()->getQuery('search', '')),
        'parameters' => [
            'width' => '100%', 'cellspacing' => 0, 'cellpadding' => 0,
            'class' => 'index-static', 'id' => 'ProjectsIndex',
        ],
        'head' => ['rows' => [[
            'columns' => [
                'image' => ['params' => ['class' => 'center hide-on-small-only'], 'html' => '&nbsp;'],
                'title' => __d('projects', 'Title'),
                'status' => ['params' => ['class' => 'center hide-on-small-only'], 'html' => __d('projects', 'Status')],
                'actions' => '',
                'log' => __d('projects', 'Last Log'),
            ],
        ]]],
        'foot' => ['rows' => [['columns' => [
            'paginator' => [
                'params' => ['colspan' => 5],
                'html' => '<ul class="paginator">' . $this->Paginator->numbers([
                    'first' => '<<',
                    'last' => '>>',
                    'modulus' => 3]) . '</ul>',
            ],
        ]]]],
    ],
];

foreach ($projects as $project) {
    $projectStatus = $project->status_id ? $projectsStatuses[$project->status_id] ?? '' : '';
    $index['table']['body']['rows'][]['columns'] = [
        'image' => [
            'params' => ['class' => 'center hide-on-small-only'],
            'html' => $this->Html->image(
                //['action' => 'picture', $project->id, 'thumb'],
                'data:image/png;base64, ' . base64_encode(ProjectsFuncs::thumb($project)),
                ['style' => 'height: 50px;', 'class' => 'project-avatar', 'quote' => false]
            ),
        ],
        'title' =>
        $this->Html->link($project->no, ['action' => 'view', $project->id], ['class' => 'small']) . '<br />' .
            $this->Html->link($project->title, ['action' => 'view', $project->id]),
        'status' => [
            'params' => ['class' => 'center hide-on-small-only'],
            'html' => $projectStatus ? ('<div class="chip z-depth-1">' . h($projectStatus) . '</div>') : '',
        ],
        'actions' => $this->Html->link(
            '<i class="material-icons chevron">chat_bubble_outline</i>',
            ['controller' => 'ProjectsLogs', 'action' => 'edit', '?' => ['project' => $project->id]],
            ['escape' => false, 'class' => 'btn-small filled add-projects-log'],
        ),
        'log' => [
            'params' => ['class' => 'last-log'],
            'html' => $project->last_log ?
                $this->element('Projects.projects_log', ['projectsLog' => $project->last_log, 'user' => $lastLogUsers[$project->last_log->user_id] ?? null]) : '',
        ],
    ];
}

echo $this->Lil->index($index, 'Projects.Projects.index');
?>
<script type="text/javascript">
    var searchUrl = "<?php echo Router::url([
        'plugin' => 'Projects',
        'controller' => 'Projects',
        'action' => 'index',
        '?' => array_merge($this->request->getQuery(), ['search' => '__term__']),
    ]); ?>";

    $(document).ready(function() {
        ////////////////////////////////////////////////////////////////////////////////////////////
        // Filter for documents
        $(".search-panel input").on("input", function(e) {
            var rx_term = new RegExp("__term__", "i");
            $.get(searchUrl.replace(rx_term, encodeURIComponent($(this).val())), function(response) {
                let tBody = response.substring(response.indexOf("<table class=\"index"), response.indexOf("</table>")+8);
                $("#ProjectsIndex").html(tBody);

                $("#ProjectsIndex .add-projects-log").each(bindLogPopup);
            });
        });

        function bindLogPopup() {
            const link = $(this);
            link.modalPopup({
                title: "<?= __d('projects', 'Add Log') ?>",
                processSubmit: true,
                onOpen: function(popup) { $(".ProseMirror, #projects-logs-descript:visible", popup).first().focus(); },
                onHtml: function(data, popup) {
                    if (!$("#projects-logs-descript", popup.dialog).length) {
                        $("td.last-log", link.closest("tr")).html(data);
                        popup.dialog.close();
                    }
                }
            });
        }

        $(".add-projects-log").each(bindLogPopup);
        $("#SearchBox").focus();
    });
</script>
