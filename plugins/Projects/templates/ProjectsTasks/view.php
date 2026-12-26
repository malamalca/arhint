<?php

use Cake\Routing\Router;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use Projects\Filter\ProjectsTasksFilter;
use Projects\Lib\ProjectsFuncs;

$converter = new GithubFlavoredMarkdownConverter([
    'html_input' => 'strip',
    'allow_unsafe_links' => false,
]);

$filter = new ProjectsTasksFilter('');

$dropdownEditTaskPopup = ['items' => [
    !$this->getCurrentUser()->can('edit', $task) ? null : [
        'title' => '<i class="material-icons tiny">edit</i>' . h(__d('projects', 'Edit')),
        'url' => ['action' => 'edit', '__id__', '?' => ['redirect' => Router::url(null, true)]],
        'params' => ['class' => 'nowrap', 'id' => 'dropdown-item-edit'],
    ],
]];
$dropdownEditTaskPopup = $this->Lil->popup('edittask', $dropdownEditTaskPopup, true);

$addCommentForm = [
    'form' => [
        'defaultHelper' => $this->Form,
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [
                $comment,
                ['url' => ['controller' => 'ProjectsTasksComments', 'action' => 'edit']],
            ]],
            'kind' => ['method' => 'hidden', 'parameters' => ['kind']],
            'task_id' => ['method' => 'hidden', 'parameters' => ['task_id']],
            'user_id' => ['method' => 'hidden', 'parameters' => ['user_id']],
            'referer' => ['method' => 'hidden', 'parameters' => ['referer', ['value' => Router::url(null, true)]],
            ],
            'descript' => [
                'method' => 'control',
                'parameters' => ['descript', ['type' => 'textarea', 'label' => false]],
            ],
            'submit' => ['method' => 'submit', 'parameters' => ['label' => __d('projects', 'Save')]],
            'form_end' => ['method' => 'end', 'parameters' => []],
        ],
    ],
];

$taskView = [
    'title_for_layout' => h($task->title) . ' <span class="task-no">#' . $task->no . '</span>',
    'entity' => $task,
    'menu' => [
        'edit' => $task->isNew() ? null : [
            'title' => __d('projects', 'Edit'),
            'visible' => $this->getCurrentUser()->can('edit', $task),
            'url' => [
                'plugin' => 'Projects',
                'controller' => 'ProjectsTasks',
                'action' => 'edit',
                $task->id,
                '?' => [
                    'redirect' => Router::url(null, true),
                ],
            ],
        ],
        'delete' => !$this->getCurrentUser()->can('delete', $task) ? null : [
            'method' => 'post',
            'title' => __d('projects', 'Delete'),
            'visible' => true,
            'url' => [
                'plugin' => 'Projects',
                'controller' => 'ProjectsTasks',
                'action' => 'delete',
                $task->id,
            ],
            'params' => [
                'confirm' => __d('projects', 'Are you sure you want to delete this task?'),
            ],
        ],
    ],
    'pre' => '<div id="task-view">',
    'post' => '</div>' . $dropdownEditTaskPopup,
    'panels' => [
        'sidebar' => '<div id="task-view-sidebar">' .
            '<p><span class="label">' . __d('projects', 'Status') . ':</span><span class="value">' . h(ProjectsFuncs::getTaskStatuses()[$task->status] ?? $task->status) . '</span></p>' .
            '<p><span class="label">' . __d('projects', 'Project') . ':</span>' .
                $this->Html->link(
                    (string)$task->project,
                    [ 'action' => 'index', $task->project->id],
                    ['class' => 'value'],
                ) .
            '</p>' .
            '<p><span class="label">' . __d('projects', 'Milestone') . ':</span>' .
                $this->Html->link(
                    (string)$task->milestone,
                    ['action' => 'index', $task->project->id, '?' => ['q' => $filter->buildQuery('milestone', $task->milestone->title)]],
                    ['class' => 'value'],
                ) .
            '</p>' .
            '<p><span class="label">' . __d('projects', 'Owner') . ':</span><span class="value">' . h($users[$task->user_id ?? ''] ?? $task->user?->name ?? '') . '</span></p>' .
            '<p><span class="label">' . __d('projects', 'Assigned To') . ':</span><span class="value">' . h($users[$task->assigned_user_id ?? ''] ?? __d('projects', 'N/A')) . '</span></p>' .
            '<p><span class="label">' . __d('projects', 'Due Date') . ':</span><span class="value">' . ($task->due_date ? h($task->due_date->nice()) : __d('projects', 'N/A')) . '</span></p>' .
        '</div>',
        'first' => sprintf('<div class="task-view-details" id="task-%s">', $task->id) .
            /*sprintf(
                '<div class="avatar"><img src="data:image/jpeg;base64,%s" /></div>',
                $task->user->getAvatar(),
            ) .*/
            sprintf(
                '<div class="avatar"><img src="https://gravatar.com/avatar/%s?d=mp" /></div>',
                hash('sha256',strtolower(trim((string)$task->user?->email)))
            ) .
            '<div class="task-view-description">' .
                sprintf(
                    '<div class="section-title"><b>%1$s</b> %2$s' .
                        '<div class="actions"><a href="#!" class="dropdown-task btn-small text" data-target="dropdown-edittask"><i class="material-icons">more_horiz</i></a></div>' .
                    '</div>',
                    h($task->user?->name ?? ''),
                    __d('projects', 'opened on {0}', $task->created->nice()),
                ) .
                '<div class="section-body">' . (string)$converter->convert((string)$task->descript) . '</div>' .
            '</div>' .
            '</div>',
        'add' =>
            '<div class="task-view-details task-add">' .
                sprintf(
                    '<div class="avatar"><img src="data:image/jpeg;base64,%s" /></div>',
                    $this->getCurrentUser()->getAvatar(),
                ) .
                '<div class="task-view-description">' .
                    sprintf('<div class="task-view-add">%s</div>', __d('projects', 'Add a new Comment')) .
                    '<div class="section-body task-add-comment">' .
                    $this->Lil->form($addCommentForm) .
                    '</div>' .
                '</div>' .
            '</div>',
    ],
];

$commentsLines = [];
foreach ($task->comments as $comment) {
    if (isset($comment->kind) && $comment->kind == 2) {
        // Render as a compact change item (no avatar).
        // `descript` is expected to be JSON like:
        // {"fieldName1": {"old":"oldvalue","new":"newValue"}, "fieldName2": {...}}
        $descript = trim((string)$comment->descript);
        $decoded = json_decode($descript, true);

        $changeHtml = '<div class="task-change-item" id="comment-' . $comment->id . '">';
        $changeHtml .= '<div class="who">' .
            '<b>' . h($comment->user?->name ?? '') . '</b> ' .
            __d('projects', 'changed on {0}', $comment->created->nice()) . ':' .
            '</div>';
        $changeHtml .= '<ul>';

        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded) && count($decoded)) {
            foreach ($decoded as $field => $vals) {
                $old = $vals['old'] ?? null;
                $new = $vals['new'] ?? null;

                switch ($field) {
                    case 'user_id':
                        $field = __d('projects', 'Owner');
                        $oldText = isset($users[$old ?? '']) ? h((string)$users[$old]) : __d('projects', 'Unassigned');
                        $newText = isset($users[$new ?? '']) ? h((string)$users[$new]) : __d('projects', 'Unassigned');
                        $changeHtml .= '<li><strong>' . h($field) . '</strong>: ' . __d('projects', 'from {0} to {1}', $oldText, $newText) . '</li>';
                        break;
                    case 'assigned_user_id':
                        $field = __d('projects', 'Assigned User');
                        $oldText = isset($users[$old ?? '']) ? h((string)$users[$old]) : __d('projects', 'Unassigned');
                        $newText = isset($users[$new ?? '']) ? h((string)$users[$new]) : __d('projects', 'Unassigned');
                        $changeHtml .= '<li><strong>' . h($field) . '</strong>: ' . __d('projects', 'from {0} to {1}', $oldText, $newText) . '</li>';
                        break;
                    case 'milestone_id':
                        $field = __d('projects', 'Milestone');
                        $oldText = $old ? h($vals['old_title'] ?? $milestoneTitles[$old] ?? $old) : __d('projects', 'No Milestone');
                        $newText = $new ? h($vals['new_title'] ?? $milestoneTitles[$new] ?? $new) : __d('projects', 'No Milestone');
                        $changeHtml .= '<li><strong>' . h($field) . '</strong>: ' . __d('projects', 'from {0} to {1}', $oldText, $newText) . '</li>';
                        break;
                    case 'descript':
                        $field = __d('projects', 'Description');
                        $changeHtml .= '<li><strong>' . h($field) . '</strong></li>';
                        break;
                    case 'status':
                        $field = __d('projects', 'Status');
                        $statuses = ProjectsFuncs::getTaskStatuses();
                        $oldText = isset($statuses[$old ?? '']) ? h((string)$statuses[$old]) : __d('projects', 'Unknown');
                        $newText = isset($statuses[$new ?? '']) ? h((string)$statuses[$new]) : __d('projects', 'Unknown');
                        $changeHtml .= '<li><strong>' . h($field) . '</strong>: ' . __d('projects', 'from {0} to {1}', $oldText, $newText) . '</li>';
                        break;
                    default:
                        $oldText = is_scalar($old) || $old === null ? h((string)$old) : h(json_encode($old));
                        $newText = is_scalar($new) || $new === null ? h((string)$new) : h(json_encode($new));
                        $changeHtml .= '<li><strong>' . h($field) . '</strong>: ' . __d('projects', 'from {0} to {1}', $oldText, $newText) . '</li>';
                        break;
                }
            }
        } else {
            // Fallback: show raw descript
            $changeHtml .= '<li>' . h($descript) . '</li>';
        }

        $changeHtml .= '</ul>';
        $changeHtml .= '</div>';

        $commentsLines[] = $changeHtml;
        continue;
    }

    $actions = '';
    if ($this->getCurrentUser()->hasRole('admin') || $comment->user_id === $this->getCurrentUser()->id) {
        $actions = $this->Html->link(__d('projects', 'Edit'), [
            'controller' => 'ProjectsTasksComments', 'action' => 'edit', $comment->id,
            '?' => ['redirect' => Router::url(null, true)],
        ], ['class' => 'edit-comment']) . ' ' . $this->Form->postLink(
            __d('projects', 'Delete'),
            ['controller' => 'ProjectsTasksComments', 'action' => 'delete', $comment->id],
            ['confirm' => __d('projects', 'Are you sure you want to delete this comment?')],
        );
    }

    $commentsLines[] = '<div class="task-view-details" id="comment-' . $comment->id . '">' .
        /*sprintf(
            '<div class="avatar"><img src="data:image/jpeg;base64,%s" /></div>',
            $comment->user->getAvatar(),
        ) .*/
        sprintf(
            '<div class="avatar"><img src="https://gravatar.com/avatar/%s?d=robohash" /></div>',
            hash('sha256', strtolower(trim((string)$comment->user?->email))),
        ) .
        '<div class="task-view-description">' .
            sprintf(
                '<div class="section-title"><b>%1$s</b> %2$s' .
                '<div class="actions">%3$s</div>' .
                '</div>',
                h($comment->user?->name ?? ''),
                __d('projects', 'commented on {0}', $comment->created->nice()),
                $actions,
            ) .
            '<div class="section-body">' . (string)$converter->convert((string)$comment->descript) . '</div>' .
        '</div>' .
    '</div>';
}

$this->Lil->insertIntoArray($taskView['panels'], $commentsLines, ['after' => 'first']);

echo $this->Lil->panels($taskView, 'Projects.ProjectsTasks.view');
?>
<script type="text/javascript">
    $(document).ready(function() {
        var dropdownTaskEdit = document.querySelectorAll(".dropdown-task")[0];
        var dropdownTaskEditInstance = M.Dropdown.init(dropdownTaskEdit, {
            constrainWidth: false,
            coverTrigger: false
        });

        var dropdownTriggerElement = null;

        $(".dropdown-task").on("click", function(e) {
            dropdownTriggerElement = $(this);
        });

        $("ul#dropdown-edittask li a#dropdown-item-edit").modalPopup({
            title: "<?= __d('projects', 'Edit Task') ?>",
            onOpen: function(popup) {
                dropdownTaskEditInstance.close();
                $("#title", popup).focus();
            },
            onBeforeRequest: function(url, popup) {
                let taskId = dropdownTriggerElement.closest("div.task-view-details").attr("id").replace("task-", "");
                return url.replace("__id__", taskId);
            }
        });

        $(".edit-comment").modalPopup({
            title: "<?= __d('projects', 'Edit Comment') ?>",
            onOpen: function(popup) {
                M.Forms.InitTextarea($("#descript", popup).get(0));
                $("#descript", popup).focus();
            }
        });
    });
</script>
