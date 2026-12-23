<?php
/**
 * Tasks grouped by folder.
 *
 * @var \App\View\AppView $this
 * @var iterable<\App\Model\Entity\Task> $tasks
 * @var array<string, mixed> $users
 * @var bool|null $grouped Group the tasks by folder (default true)
 * @var string|null $emptyText Text when there are no tasks
 * @var string|null $defaultFolderId Tasks of the default folder are listed without a folder title
 */

$grouped = $grouped ?? true;
$defaultFolderId = $defaultFolderId ?? null;

$groups = [];
foreach ($tasks as $task) {
    $key = $grouped ? (string)$task->folder_id : '';
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'title' => $grouped && !empty($task->tasks_folder) ? (string)$task->tasks_folder->title : '',
            'default' => $task->folder_id === $defaultFolderId,
            'open' => 0,
            'tasks' => [],
        ];
    }
    $groups[$key]['tasks'][] = $task;
    if (empty($task->completed)) {
        $groups[$key]['open']++;
    }
}
?>
<?php if (empty($groups)) : ?>
    <div class="tasks-empty">
        <i class="material-icons">check_circle</i>
        <p><?= h($emptyText ?? __d('tasks', 'No tasks. Enjoy your day!')) ?></p>
    </div>
<?php else : ?>
    <?php foreach ($groups as $group) : ?>
        <section class="tasks-group">
            <?php if ($grouped && !$group['default']) : ?>
                <h6 class="tasks-group-title">
                    <span><?= h($group['title'] ?: __d('tasks', 'No List')) ?></span>
                    <?php if ($group['open'] > 0) : ?>
                        <span class="tasks-count"><?= $group['open'] ?></span>
                    <?php endif; ?>
                </h6>
            <?php endif; ?>
            <ul class="tasks-items">
                <?php foreach ($group['tasks'] as $task) : ?>
                    <?= $this->element('Tasks/item', [
                        'task' => $task,
                        'users' => $users,
                        'showFolder' => !$grouped && $task->folder_id !== $defaultFolderId,
                    ]) ?>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
