<?php
/**
 * Tasks card on the dashboard (contents of the panel #dashboard-tasks).
 *
 * @var \App\View\AppView $this
 * @var array{due: string, folder: string, completed: bool} $filter
 * @var iterable<\App\Model\Entity\Task> $tasks
 * @var array<string, \App\Model\Entity\TasksFolder> $folders
 * @var array<string, mixed> $users
 */

use App\Lib\TasksUtils;

$dueTitles = TasksUtils::dueFilterTitles();
$isFiltered = TasksUtils::isFilterActive($filter);

$openCount = 0;
foreach ($tasks as $task) {
    if (empty($task->completed)) {
        $openCount++;
    }
}

$summary = [];
if ($filter['due'] !== '') {
    $summary[] = $dueTitles[$filter['due']];
}
if ($filter['folder'] !== '') {
    $summary[] = $folders[$filter['folder']]->display_title;
}
if ($filter['completed']) {
    $summary[] = __d('tasks', 'With completed');
}

$addUrl = $this->Url->build([
    'plugin' => false,
    'controller' => 'Tasks',
    'action' => 'edit',
    '?' => array_filter([
        'folder' => $filter['folder'],
        'due' => in_array($filter['due'], ['today', 'tomorrow'], true) ? $filter['due'] : null,
    ]),
], ['escape' => false]);
?>
<div class="tasks-card"
    data-card-url="<?= h($this->Url->build(['plugin' => false, 'controller' => 'Tasks', 'action' => 'card'])) ?>"
    data-folders-url="<?= h($this->Url->build(['plugin' => false, 'controller' => 'TasksFolders', 'action' => 'index'])) ?>"
    data-folders-title="<?= h(__d('tasks', 'Task Lists')) ?>">

    <div class="tasks-card-head">
        <h5>
            <?= h(__d('tasks', 'Tasks')) ?>
            <span class="tasks-count tasks-count-total"<?= $openCount ? '' : ' hidden' ?>><?= $openCount ?></span>
        </h5>
        <div class="tasks-card-tools">
            <button type="button" class="tasks-tool tasks-filter-toggle<?= $isFiltered ? ' is-active' : '' ?>"
                aria-expanded="false" aria-pressed="<?= $isFiltered ? 'true' : 'false' ?>"
                title="<?= h(__d('tasks', 'Filter')) ?>">
                <i class="material-icons">filter_list</i>
            </button>
            <button type="button" class="tasks-tool tasks-folders-open" title="<?= h(__d('tasks', 'Task Lists')) ?>">
                <i class="material-icons">settings</i>
            </button>
            <?= $this->Html->link(
                '<i class="material-icons">open_in_new</i>',
                ['plugin' => false, 'controller' => 'Tasks', 'action' => 'index'],
                ['class' => 'tasks-tool', 'escape' => false, 'title' => __d('tasks', 'All Tasks')],
            ) ?>
        </div>

        <form class="tasks-filter" hidden>
            <fieldset class="tasks-filter-due">
                <legend><?= h(__d('tasks', 'Due')) ?></legend>
                <label class="tasks-chip">
                    <input type="radio" name="due" value=""<?= $filter['due'] === '' ? ' checked' : '' ?>>
                    <span><?= h(__d('tasks', 'All')) ?></span>
                </label>
                <?php foreach ($dueTitles as $value => $title) : ?>
                    <label class="tasks-chip">
                        <input type="radio" name="due" value="<?= h($value) ?>"<?= $filter['due'] === $value ? ' checked' : '' ?>>
                        <span><?= h($title) ?></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>

            <?php if ($folders) : ?>
                <label class="tasks-filter-folder">
                    <span class="tasks-filter-label"><?= h(__d('tasks', 'List')) ?></span>
                    <select name="folder" class="browser-default">
                        <option value=""><?= h(__d('tasks', 'All lists')) ?></option>
                        <?php foreach ($folders as $folder) : ?>
                            <option value="<?= h($folder->id) ?>"<?= $filter['folder'] === $folder->id ? ' selected' : '' ?>><?= h($folder->display_title) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>

            <label class="tasks-switch">
                <input type="checkbox" name="completed" value="1"<?= $filter['completed'] ? ' checked' : '' ?>>
                <span class="tasks-switch-track"></span>
                <span><?= h(__d('tasks', 'Show recently completed')) ?></span>
            </label>

            <div class="tasks-filter-actions">
                <button type="button" class="btn-flat tasks-filter-reset"><?= h(__d('tasks', 'Clear filter')) ?></button>
            </div>
        </form>
    </div>

    <?php if ($summary) : ?>
        <div class="tasks-card-summary">
            <span><?= h(implode(' · ', $summary)) ?></span>
            <button type="button" class="tasks-filter-reset" title="<?= h(__d('tasks', 'Clear filter')) ?>">
                <i class="material-icons">close</i>
            </button>
        </div>
    <?php endif; ?>

    <div class="tasks-card-list">
        <?= $this->element('Tasks/list', [
            'tasks' => $tasks,
            'users' => $users,
            'grouped' => $filter['folder'] === '',
            'defaultFolderId' => (string)array_key_first($folders),
            'emptyText' => $isFiltered ? __d('tasks', 'No tasks match the filter.') : null,
        ]) ?>
    </div>

    <div class="tasks-card-foot">
        <a href="<?= h($addUrl) ?>" class="btn-flat tasks-add" data-title="<?= h(__d('tasks', 'Add Task')) ?>">
            <i class="material-icons">add</i><?= h(__d('tasks', 'Add Task')) ?>
        </a>
    </div>
</div>
