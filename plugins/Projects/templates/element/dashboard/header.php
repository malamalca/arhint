<?php
declare(strict_types=1);

use Cake\I18n\Date;
use Projects\Lib\ProjectsActivity;
use Projects\Lib\ProjectsFuncs;

/**
 * Title of the project with its status and activity, and the buttons for everything that can be added.
 *
 * @var \App\View\AppView $this
 * @var \Projects\Model\Entity\Project $project
 * @var bool $hasCde
 * @var array<string, string> $projectsStatuses
 * @var array<int, int> $weeks Entries per week.
 * @var array<string, string> $entries Html of the buttons.
 */
$status = $projectsStatuses[$project->status_id ?? ''] ?? null;
$admin = $this->getCurrentUser()->hasRole('admin');
$cde = ['plugin' => 'Cde', 'controller' => 'Documents', $project->id];
?>
<div class="pd-hero">
    <div class="pd-title">
        <img src="data:image/png;base64,<?= base64_encode((string)ProjectsFuncs::thumb($project, 80)) ?>" alt=""
            class="project-avatar">
        <h2 class="grow"><span><?= h($project->no) ?></span><?= h($project->title) ?></h2>
        <div class="pd-meta">
            <?php if ($project->active && !$hasCde && $admin) : ?>
                <?= $this->ProjectDashboard->post(__d('cde', 'Create CDE'), $cde + ['action' => 'create']) ?>
                <?= $this->Html->link(__d('cde', 'Link project folder'), $cde + ['action' => 'setup']) ?>
            <?php elseif ($hasCde && ($admin || array_any(
                $project->users,
                fn($member) => $member->id === $this->getCurrentUser()->id && !empty($member->_joinData->cde_role),
            ))) : ?>
                <?= $this->Html->link('CDE', $cde + ['action' => 'index']) ?>
            <?php endif; ?>
            <?php if ($admin && $projectsStatuses) : ?>
                <?= $this->Form->create(null, [
                    'url' => ['action' => 'edit', $project->id], 'id' => 'project-status-form',
                ]) ?>
                <label for="project-status"><?= h(__d('projects', 'Status')) ?></label>
                <?= $this->Form->select('status_id', $projectsStatuses, [
                    'id' => 'project-status',
                    'class' => 'browser-default',
                    'value' => $project->status_id,
                    'empty' => $status === null ? __d('projects', 'Not set') : false,
                ]) ?>
                <?= $this->Form->end() ?>
            <?php elseif ($status !== null) : ?>
                <span class="pd-mark"><?= h($status) ?></span>
            <?php endif; ?>
            <?= ProjectsActivity::html($project, Date::today(), array_sum($weeks) ? $weeks : []) ?>
            <?php if ($project->lat && $project->lon) : ?>
                <?= $this->Html->link(__d('projects', 'On the map'), ['action' => 'map']) ?>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($entries) : ?>
        <div class="pd-actions"><?= implode('', $entries) ?></div>
    <?php endif; ?>
</div>
