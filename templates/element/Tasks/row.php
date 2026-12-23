<?php
/**
 * One task in the tasks index (panel-index row, like the travel orders list).
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Task $task
 * @var array<string, mixed> $users
 * @var array<string, mixed> $query Current query of the page
 * @var string $defaultFolderId Tasks of the default folder show no folder
 */

use App\Lib\TasksUtils;

$isDone = !empty($task->completed);
$due = TasksUtils::dueInfo($task);
$assignment = TasksUtils::assignment($task, $users, (string)$this->getCurrentUser()->id);
$title = (string)($task->title ?? __d('tasks', 'N/A'));

$editUrl = $this->Url->build(['action' => 'edit', $task->id]);

$details = [];
if ($due) {
    $details[] = sprintf(
        '<span class="task-due task-due-%1$s"><i class="material-icons tiny">event</i>%2$s</span>',
        $due['state'],
        h($due['label']),
    );
}
if ($isDone) {
    $details[] = sprintf(
        '<span><i class="material-icons tiny">check</i>%s</span>',
        h((string)$task->completed->i18nFormat('d. M. yyyy')),
    );
}
if ($assignment) {
    $details[] = sprintf('<span><i class="material-icons tiny">person</i>%s</span>', h($assignment));
}
if (!empty($task->descript)) {
    $details[] = sprintf('<span class="task-descript-inline">%s</span>', h($task->descript));
}

$folderActive = ($query['folder'] ?? null) === $task->folder_id;
?>
<div class="panel-row task-row<?= $isDone ? ' is-done' : '' ?><?= $task->priority >= 2 ? ' is-important' : '' ?>" data-id="<?= h($task->id) ?>">
    <div class="status">
        <button type="button" class="task-check" data-url="<?= h($this->Url->build(['action' => 'toggle', $task->id])) ?>"
            role="checkbox" aria-checked="<?= $isDone ? 'true' : 'false' ?>"
            title="<?= h($isDone ? __d('tasks', 'Mark as not completed') : __d('tasks', 'Mark as completed')) ?>">
            <i class="material-icons">check</i>
        </button>
    </div>
    <div class="title">
        <a href="<?= h($editUrl) ?>" class="task-edit" data-title="<?= h(__d('tasks', 'Edit Task')) ?>"><?= h($title) ?></a>
        <?php if ($details) : ?>
            <div class="details"><?= implode(' · ', $details) ?></div>
        <?php endif; ?>
    </div>
    <div class="folder">
        <?php if (!empty($task->tasks_folder) && $task->folder_id !== $defaultFolderId) : ?>
            <?= $this->Html->link(
                h($task->tasks_folder->title),
                ['?' => array_filter(array_merge($query, ['folder' => $folderActive ? null : $task->folder_id]))],
                ['class' => $folderActive ? 'active' : '', 'escape' => false],
            ) ?>
        <?php endif; ?>
    </div>
    <div class="actions">
        <a href="<?= h($editUrl) ?>" class="task-action task-edit" data-title="<?= h(__d('tasks', 'Edit Task')) ?>"
            title="<?= h(__d('tasks', 'Edit')) ?>"><i class="material-icons">edit</i></a>
        <a href="<?= h($this->Url->build(['action' => 'delete', $task->id])) ?>" class="task-action task-delete"
            title="<?= h(__d('tasks', 'Delete')) ?>"
            data-confirm="<?= h(__d('tasks', 'Are you sure you want to delete this task?')) ?>"><i class="material-icons">delete</i></a>
    </div>
</div>
