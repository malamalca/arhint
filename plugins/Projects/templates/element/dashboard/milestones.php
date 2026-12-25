<?php
declare(strict_types=1);

use App\Filter\Filter;
use Cake\I18n\Date;
use Projects\Lib\ProjectsFuncs;

/**
 * Milestones with their open tasks.
 *
 * @var \App\View\AppView $this
 * @var \Projects\Model\Entity\Project $project
 * @var array<int, \Projects\Model\Entity\ProjectsMilestone> $milestones All milestones of the project.
 * @var array<string, array<int, \Projects\Model\Entity\ProjectsTask>> $openTasks Open tasks by milestone.
 * @var array<string, string> $names Names of users.
 * @var bool $showClosed Show the closed milestones instead of the open ones.
 * @var string $here Address of this panel, for the return from the forms.
 */
$user = $this->getCurrentUser();
$dashboard = $this->ProjectDashboard;
$today = Date::today();

$taskRow = function ($task, string $where = '') use ($user, $dashboard, $names, $here): string {
    $name = $names[$task->assigned_user_id ?? ''] ?? null;
    $close = !$user->can('edit', $task) ? '' : $dashboard->post(
        '<i class="material-icons">check_box_outline_blank</i>',
        ['controller' => 'ProjectsTasks', 'action' => 'edit', $task->id],
        ['status' => ProjectsFuncs::STATUS_CLOSED, 'referer' => $here],
        ['class' => 'pd-check', 'escapeTitle' => false, 'title' => __d('projects', 'Close the task')],
    );
    $details = array_filter(['#' . $task->no, $name ?? __d('projects', 'Not assigned'), $where]);

    return '<li>' . $close . '<div class="grow">' . $this->Html->link($task->title, [
        'controller' => 'ProjectsTasks', 'action' => 'view', $task->id, '?' => ['redirect' => $here],
    ]) . '<div class="pd-small muted">' . h(implode(' · ', $details)) . '</div></div>' .
        $dashboard->avatar($name) . '</li>';
};

$shown = array_filter($milestones, fn($milestone): bool => (bool)$milestone->date_complete === $showClosed);
foreach ($shown as $milestone) :
    $done = (int)$milestone->tasks_done;
    $all = $done + (int)$milestone->tasks_open;
    $percent = $all ? (int)round(100 * $done / $all) : 0;
    $canEdit = $user->can('edit', $milestone);
    $links = [];
    if ($canEdit && $milestone->date_complete) {
        $links[] = $dashboard->post(__d('projects', 'Reopen'), [
            'controller' => 'ProjectsMilestones', 'action' => 'reopen', $milestone->id,
        ]);
    } elseif ($canEdit) {
        $links[] = $dashboard->popupLink(__d('projects', 'Edit'), [
            'controller' => 'ProjectsMilestones', 'action' => 'edit', $milestone->id,
        ], ['title' => __d('projects', 'Edit Milestone'), 'focus' => '#projects-milestone-title']);
        $links[] = $dashboard->post(__d('projects', 'Close'), [
            'controller' => 'ProjectsMilestones', 'action' => 'close', $milestone->id,
        ], [], ['confirm' => __d('projects', 'Are you sure?')]);
    }
    if ($user->can('delete', $milestone)) {
        $links[] = $dashboard->post(__d('projects', 'Delete'), [
            'controller' => 'ProjectsMilestones', 'action' => 'delete', $milestone->id,
        ], [], ['confirm' => __('Are you sure you want to delete this item?')]);
    }
    $due = __d('projects', 'No deadline');
    if ($milestone->date_complete) {
        $due = __d('projects', 'Completed') . ' ' . $dashboard->day($milestone->date_complete);
    } elseif ($milestone->date_due) {
        $due = __d('projects', 'Due') . ': ' . $dashboard->day($milestone->date_due);
    }
    $days = $milestone->date_due && !$milestone->date_complete ?
        (int)$today->toNative()->diff($milestone->date_due->toNative())->format('%r%a') : null;
    ?>
    <div class="pd-milestone">
        <div class="pd-milestone-head">
            <div class="grow">
                <?= $this->Html->link($milestone->title, [
                    'controller' => 'ProjectsTasks', 'action' => 'index', $project->id,
                    '?' => ['q' => 'milestone:' . Filter::escapeQueryArgument($milestone->title)],
                ]) ?>
                <span class="pd-small muted"><?= h($due) ?></span>
                <?= $dashboard->due($days) ?>
            </div>
            <span class="pd-links"><?= implode('', $links) ?></span>
            <?= !$user->hasRole('editor') || $milestone->date_complete ? '' : $dashboard->button(
                __d('projects', 'Task'),
                'add',
                [
                    'controller' => 'ProjectsTasks', 'action' => 'edit',
                    '?' => ['project' => $project->id, 'milestone' => $milestone->id, 'redirect' => $here],
                ],
                ['kind' => 'text', 'popup' => ['title' => __d('projects', 'Add Task'), 'focus' => '#title']],
            ) ?>
        </div>
        <?php if ($all) : ?>
            <div class="pd-bar"><span style="width: <?= $percent ?>%;"></span></div>
            <div class="pd-small muted">
                <?= h(sprintf(
                    '%d %% %s · %d %s · %d %s',
                    $percent,
                    __d('projects', 'complete'),
                    $milestone->tasks_open,
                    __d('projects', 'open'),
                    $done,
                    __d('projects', 'closed'),
                )) ?>
            </div>
        <?php else : ?>
            <div class="pd-small muted"><?= h(__d('projects', 'No tasks')) ?></div>
        <?php endif; ?>
        <?php if (!$showClosed && isset($openTasks[$milestone->id])) : ?>
            <?= $dashboard->rows(
                array_map($taskRow, $openTasks[$milestone->id]),
                8,
                __d('projects', 'All tasks ({0})', count($openTasks[$milestone->id])),
            ) ?>
        <?php endif; ?>
    </div>
    <?php
endforeach;

if (!$shown) {
    echo '<p class="muted">' . h(
        $showClosed ? __d('projects', 'No closed milestones.') : __d('projects', 'No open milestones.'),
    ) . '</p>';
}

// Work that would otherwise stay hidden: open tasks of milestones that are already closed.
$left = [];
foreach ($showClosed ? [] : $milestones as $milestone) {
    if ($milestone->date_complete) {
        foreach ($openTasks[$milestone->id] ?? [] as $task) {
            $left[] = $taskRow($task, $milestone->title);
        }
    }
}
if ($left) {
    echo '<div class="pd-milestone"><b>' . h(__d('projects', 'Open in closed milestones')) . '</b>' .
        '<ul class="pd-list">' . implode('', $left) . '</ul></div>';
}
