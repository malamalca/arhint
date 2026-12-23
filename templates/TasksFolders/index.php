<?php
/**
 * Task lists (folders) manager, shown in a popup from the tasks card on the dashboard.
 *
 * @var \App\View\AppView $this
 * @var iterable<\App\Model\Entity\TasksFolder> $tasksFolders
 * @var array<string, array{open: int, total: int}> $counts
 */

$this->set('pageTitle', __d('tasks', 'Task Lists'));
?>
<div class="tasks-folders" data-reorder-url="<?= h($this->Url->build(['action' => 'reorder'])) ?>">
    <p class="tasks-folders-help"><?= h(__d('tasks', 'Rename a list by editing its title; changes are saved when you press Enter or leave the field.')) ?></p>
    <ul class="tasks-folders-list">
        <?php foreach ($tasksFolders as $folder) : ?>
            <?php
            $count = (int)($counts[$folder->id]['open'] ?? 0);
            $total = (int)($counts[$folder->id]['total'] ?? 0);
            $inputId = 'tasks-folder-' . $folder->id;
            ?>
            <li class="tasks-folder" data-id="<?= h($folder->id) ?>" data-url="<?= h($this->Url->build(['action' => 'edit', $folder->id])) ?>">
                <div class="input-field">
                    <input type="text" id="<?= h($inputId) ?>" value="<?= h($folder->title) ?>"
                        data-saved="<?= h($folder->title) ?>" maxlength="250" placeholder=" ">
                    <label for="<?= h($inputId) ?>"><?= h(__d('tasks', 'Title')) ?></label>
                    <?php if ($count) : ?>
                        <span class="supporting-text"><?= h(__dn('tasks', '{0} open task', '{0} open tasks', $count, $count)) ?></span>
                    <?php endif; ?>
                </div>
                <button type="button" class="tasks-tool tasks-folder-delete"
                    data-url="<?= h($this->Url->build(['action' => 'delete', $folder->id])) ?>"
                    data-confirm="<?= h($total
                        ? __dn(
                            'tasks',
                            'Delete this list and its {0} task (open and completed)?',
                            'Delete this list and all its {0} tasks (open and completed)?',
                            $total,
                            $total,
                        )
                        : __d('tasks', 'Are you sure you want to delete this folder?')) ?>"
                    title="<?= h(__d('tasks', 'Delete')) ?>">
                    <i class="material-icons">delete</i>
                </button>
                <span class="tasks-tool tasks-folder-handle" title="<?= h(__d('tasks', 'Drag to change the order')) ?>">
                    <i class="material-icons">drag_handle</i>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
    <div class="tasks-folder tasks-folder-new" data-url="<?= h($this->Url->build(['action' => 'edit'])) ?>">
        <div class="input-field">
            <input type="text" id="tasks-folder-new" value="" data-saved="" maxlength="250" placeholder=" ">
            <label for="tasks-folder-new"><?= h(__d('tasks', 'New list')) ?></label>
        </div>
        <button type="button" class="btn-small filled tasks-folder-add"><?= h(__d('tasks', 'Add')) ?></button>
    </div>
</div>
