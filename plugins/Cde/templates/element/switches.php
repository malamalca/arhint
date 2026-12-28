<?php
declare(strict_types=1);

use Projects\Lib\CdeRole;

/** @var \App\View\AppView $this */
$id = $project->id;
$admin = $this->getCurrentUser()->hasRole('admin');
$view = fn(string $page) => ['action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => $page]];
?>
<section class="switches">
    <details class="menu projects">
        <summary>
            <svg aria-hidden="true"><use href="#building"/></svg>
            <strong><?= h($project->title) ?></strong>
            <svg aria-hidden="true"><use href="#arrow"/></svg>
        </summary>
        <div>
            <?php foreach ($projects as $option) : ?>
                <?= $this->Html->link($option->no . ' · ' . $option->title, ['action' => 'index', $option->id]) ?>
            <?php endforeach; ?>
        </div>
    </details>
    <?php if ($stage) : ?>
        <details class="menu">
            <summary><?= h($stage) ?><svg aria-hidden="true"><use href="#arrow"/></svg></summary>
            <div>
                <?php foreach ($stages as $code => $layout) : ?>
                    <?= $this->Html->link($code, ['action' => 'index', $id, '?' => [
                        'stage' => $code, 'tab' => $tab ?? null,
                    ]], ['aria-current' => $code === $stage ? 'true' : null]) ?>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>
    <?php if ($space && $role->managesFiles() && ($admin || $stage)) : ?>
        <details class="menu project-settings">
            <summary aria-label="<?= h(__d('cde', 'Project settings')) ?>" title="<?= h(__d('cde', 'Project settings')) ?>">
                <svg aria-hidden="true"><use href="#gear"/></svg>
            </summary>
            <div>
                <?php if ($stage) : ?>
                    <?= $this->Html->link(__d('cde', 'Project information'), $view('overview')) ?>
                <?php endif; ?>
                <?php if ($admin) : ?>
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
        <?= $this->Html->link(__d('cde', 'Construction site'), [
            'action' => 'index', $id, '?' => ['stage' => 'PZI', 'tab' => 'site'],
        ], ['class' => 'site-link']) ?>
    <?php endif; ?>
</section>
<?php if ($readOnly && $stage) : ?>
    <p class="message"><?= h(\Cde\Lib\StageLayout::statuses()[$stages[$stage]['status']]) ?>
        · <?= h(__d('cde', 'This stage is read-only.')) ?></p>
<?php endif; ?>
