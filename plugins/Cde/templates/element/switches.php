<?php
declare(strict_types=1);

use Projects\Lib\CdeRole;

/** @var \App\View\AppView $this */
$id = $project->id;
$admin = $this->getCurrentUser()->hasRole('admin');
$view = fn(string $page) => ['action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => $page]];
?>
<?php if ($projects) : ?>
    <details class="menu projects">
        <summary aria-label="<?= h(__d('cde', 'Switch project')) ?>"
            title="<?= h(__d('cde', 'Switch project')) ?>">
            <svg aria-hidden="true"><use href="#building"/></svg>
            <span><?= h(__d('cde', 'Switch project')) ?></span>
            <svg aria-hidden="true"><use href="#arrow"/></svg>
        </summary>
        <div>
            <?php foreach ($projects as $option) : ?>
                <?php $optionLabel = $option->no . ' · ' . $option->title; ?>
                <?= $this->Html->link($optionLabel, ['action' => 'index', $option->id], [
                    'aria-current' => $option->id === $project->id ? 'true' : null,
                ]) ?>
            <?php endforeach; ?>
        </div>
    </details>
<?php endif; ?>
<?php if ($stage) : ?>
    <details class="menu stages">
        <summary><?= h($stage) ?><svg aria-hidden="true"><use href="#arrow"/></svg></summary>
        <div>
            <?php foreach ($stages as $code => $layout) : ?>
                <?= $this->Html->link($code, ['action' => 'index', $id, '?' => [
                    'stage' => $code, 'tab' => $tab ?? null,
                ]], ['aria-current' => $code === $stage ? 'true' : null]) ?>
            <?php endforeach; ?>
        </div>
    </details>
    <?php $noticeLabel = $unseen
        ? __d('cde', 'New notifications: {0}', count($unseen))
        : __d('cde', 'Notifications'); ?>
    <a class="icon notices" href="<?= $this->Url->build($view('notifications')) ?>"
        aria-label="<?= h($noticeLabel) ?>" title="<?= h($noticeLabel) ?>"
        data-label="<?= h(__d('cde', 'Notifications')) ?>"
        <?= ($tab ?? '') === 'notifications' ? 'aria-current="page"' : '' ?>>
        <svg aria-hidden="true"><use href="#bell"/></svg>
        <?php if ($unseen) : ?>
            <span class="notice-count"><?= count($unseen) ?></span>
        <?php endif; ?>
    </a>
<?php endif; ?>
<?php if ($space && $role->managesFiles() && ($admin || $stage)) : ?>
    <details class="menu project-settings">
        <summary aria-label="<?= h(__d('cde', 'Project settings')) ?>"
            title="<?= h(__d('cde', 'Project settings')) ?>">
            <svg aria-hidden="true"><use href="#gear"/></svg>
        </summary>
        <div>
            <?php if ($stage) : ?>
                <?= $this->Html->link(__d('cde', 'Project information'), $view('overview')) ?>
            <?php endif; ?>
            <?php if ($admin && $project->active) : ?>
                <?= $this->Html->link(__d('cde', 'Stages and disciplines'), [
                    'action' => 'setup', $id, '?' => ['stage' => $stage],
                ]) ?>
                <?= $this->Html->link(__d('cde', 'Team and permissions'), [
                    'action' => 'permissions', $id, '?' => ['stage' => $stage],
                ]) ?>
                <?= $this->Html->link(__d('cde', 'Storage and synchronization'), $view('storage')) ?>
            <?php endif; ?>
            <?php if ($stage) : ?>
                <?= $this->Html->link(__d('cde', 'Audit trail'), $view('audit'), ['class' => 'audit']) ?>
            <?php endif; ?>
        </div>
    </details>
<?php endif; ?>
<?php if (isset($stages['PZI']) && $role !== CdeRole::Viewer) : ?>
    <a class="icon site-link" href="<?= $this->Url->build([
        'action' => 'index', $id, '?' => ['stage' => 'PZI', 'tab' => 'site'],
    ]) ?>" aria-label="<?= h(__d('cde', 'Construction site')) ?>" title="<?= h(__d('cde', 'Construction site')) ?>"
        <?= ($tab ?? '') === 'site' ? 'aria-current="page"' : '' ?>>
        <svg aria-hidden="true"><use href="#hard-hat"/></svg>
    </a>
<?php endif; ?>
