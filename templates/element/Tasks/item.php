<?php
/**
 * One task in the tasks list.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Task $task
 * @var array<string, mixed> $users
 * @var bool $showFolder
 */

use App\Lib\TasksUtils;

$isDone = !empty($task->completed);
$due = TasksUtils::dueInfo($task);
$assignment = TasksUtils::assignment($task, $users, (string)$this->getCurrentUser()->id);
$title = (string)($task->title ?? __d('tasks', 'N/A'));

$editUrl = $this->Url->build(['plugin' => false, 'controller' => 'Tasks', 'action' => 'edit', $task->id]);
$toggleUrl = $this->Url->build(['plugin' => false, 'controller' => 'Tasks', 'action' => 'toggle', $task->id]);
$deleteUrl = $this->Url->build(['plugin' => false, 'controller' => 'Tasks', 'action' => 'delete', $task->id]);

$meta = [];
if ($due) {
    $meta[] = sprintf(
        '<span class="task-due task-due-%1$s"><i class="material-icons">event</i>%2$s</span>',
        $due['state'],
        h($due['label']),
    );
}
if (!empty($showFolder) && !empty($task->tasks_folder)) {
    $meta[] = sprintf('<span class="task-folder">%s</span>', h($task->tasks_folder->title));
}
if ($assignment) {
    $meta[] = sprintf('<span class="task-assignment"><i class="material-icons">person</i>%s</span>', h($assignment));
}
?>
<li class="task-item<?= $isDone ? ' is-done' : '' ?><?= $task->priority >= 2 ? ' is-important' : '' ?>" data-id="<?= h($task->id) ?>">
    <button type="button" class="task-check" data-url="<?= h($toggleUrl) ?>"
        role="checkbox" aria-checked="<?= $isDone ? 'true' : 'false' ?>"
        title="<?= h($isDone ? __d('tasks', 'Mark as not completed') : __d('tasks', 'Mark as completed')) ?>">
        <i class="material-icons">check</i>
    </button>
    <div class="task-body">
        <a href="<?= h($editUrl) ?>" class="task-title task-edit" data-title="<?= h(__d('tasks', 'Edit Task')) ?>"><?= h($title) ?></a>
        <?php if (!empty($task->descript)) : ?>
            <div class="task-descript"><?= h($task->descript) ?></div>
        <?php endif; ?>
        <?php if ($meta) : ?>
            <div class="task-meta"><?= implode('', $meta) ?></div>
        <?php endif; ?>
    </div>
    <div class="task-actions">
        <a href="<?= h($editUrl) ?>" class="task-action task-edit" data-title="<?= h(__d('tasks', 'Edit Task')) ?>" title="<?= h(__d('tasks', 'Edit')) ?>"><i class="material-icons">edit</i></a>
        <a href="<?= h($deleteUrl) ?>" class="task-action task-delete" title="<?= h(__d('tasks', 'Delete')) ?>"
            data-confirm="<?= h(__d('tasks', 'Are you sure you want to delete this task?')) ?>"><i class="material-icons">delete</i></a>
    </div>
</li>
