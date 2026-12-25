<?php
declare(strict_types=1);

use App\Filter\Filter;

/**
 * Working hours: totals by user and the last entries.
 *
 * @var \App\View\AppView $this
 * @var \Projects\Model\Entity\Project $project
 * @var array<string, mixed> $workhours
 * @var array<string, string> $names Names of users.
 * @var string $here Address of this panel, for the return from the forms.
 */
$user = $this->getCurrentUser();
$dashboard = $this->ProjectDashboard;
?>
<div class="pd-cols">
    <div>
        <h6><?= h(__d('projects', 'By user')) ?></h6>
        <ul class="pd-list">
            <?php foreach ($workhours['byUser'] as $userId => $seconds) : ?>
                <li>
                    <?= $dashboard->avatar($names[$userId] ?? null) ?>
                    <div class="grow"><?= h($names[$userId] ?? '') ?></div>
                    <span class="num"><?= h($this->Arhint->duration($seconds)) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="pd-total">
            <span><?= h(__d('projects', 'Total')) ?></span>
            <span><?= h($this->Arhint->duration($workhours['total'])) ?></span>
        </div>
    </div>
    <?php if ($workhours['last']) : ?>
    <div>
        <h6><?= h(__d('projects', 'Last entries')) ?></h6>
        <ul class="pd-list">
            <?php
            foreach ($workhours['last'] as $hour) :
                $details = array_filter([$names[$hour->user_id] ?? null, $dashboard->day($hour->started)]);
                $links = '';
                if ($hour->dat_confirmed) {
                    $links = '<span class="pd-mark ok">' . h(__d('projects', 'Approved')) . '</span>';
                } elseif ($user->can('approve', $hour)) {
                    $links = $dashboard->post(
                        __d('projects', 'Approve'),
                        ['controller' => 'ProjectsWorkhours', 'action' => 'bulk'],
                        ['action' => 'approve', 'ids' => [$hour->id], 'redirect' => $here],
                    );
                }
                if ($user->can('edit', $hour)) {
                    $links .= $dashboard->popupLink(__d('projects', 'Edit'), [
                        'controller' => 'ProjectsWorkhours', 'action' => 'edit', $hour->id,
                        '?' => ['redirect' => $here],
                    ], ['title' => __d('projects', 'Edit'), 'focus' => '#projects-work-descript']);
                }
                if ($user->can('delete', $hour)) {
                    $links .= $dashboard->post(__d('projects', 'Delete'), [
                        'controller' => 'ProjectsWorkhours', 'action' => 'delete', $hour->id,
                    ], [], ['confirm' => __('Are you sure you want to delete this item?')]);
                }
                ?>
                <li>
                    <div class="grow">
                        <?= h($hour->descript ?: __d('projects', 'No description')) ?>
                        <div class="pd-small muted"><?= h(implode(' · ', $details)) ?></div>
                        <div class="pd-links"><?= $links ?></div>
                    </div>
                    <span class="num"><?= h($this->Arhint->duration($hour->duration)) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?= $this->Html->link(__d('projects', 'All workhours'), [
            'controller' => 'ProjectsWorkhours', 'action' => 'index',
            '?' => ['q' => 'project:' . Filter::escapeQueryArgument($project->title)],
        ], ['class' => 'pd-small']) ?>
    </div>
    <?php endif; ?>
</div>
