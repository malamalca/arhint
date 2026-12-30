<?php
declare(strict_types=1);

use Cde\Lib\Issue;
use Cde\Lib\StageLayout;
use Projects\Lib\CdeRole;

/** @var \App\View\AppView $this */
$id = $project->id;
$admin = $this->getCurrentUser()->hasRole('admin');
$viewer = $role === CdeRole::Viewer;
$tabs = [];
if ($canWork) {
    $tabs['documents'] = 'WIP';
}
if (!$viewer) {
    $tabs['catalog'] = __d('cde', 'Register');
    $tabs['annotations'] = __d('cde', 'Annotations') . ' (' . ($openCount ?? 0) . ')';
}
if ($canApprove) {
    $tabs['reviews'] = __d('cde', 'My reviews') . ' (' . count($reviews) . ')';
}
if (!$viewer) {
    $tabs['shared'] = __d('cde', 'Shared');
}
$tabs['published'] = $viewer ? __d('cde', 'Authorized for construction') : __d('cde', 'Published');
$register = [
    'catalog' => __d('cde', 'Documents'),
    'activity' => __d('cde', 'Revision history'),
    'archive' => __d('cde', 'Archive'),
];
$current = match ($tab) {
    'models', 'trash' => 'documents',
    'activity', 'archive' => 'catalog',
    default => $tab,
};
$url = fn(array $query) => ['action' => 'index', $id, '?' => $query + ['stage' => $stage, 'tab' => $tab]];
$activeDisciplines = $stage === null ? [] : $stages[$stage]['disciplines'];
?>
<?php if ($stage && !$site && !$viewer) : ?>
    <nav class="primary" aria-label="SimpleCDE">
        <?php foreach ($tabs as $key => $label) : ?>
            <?= $this->Html->link($label, $url(['tab' => $key]), [
                'aria-current' => $current === $key ? 'page' : null,
            ]) ?>
        <?php endforeach; ?>
    </nav>
    <?php if ($current === 'catalog') : ?>
        <nav class="views" aria-label="<?= h($tabs['catalog']) ?>">
            <?php foreach ($register as $key => $label) : ?>
                <?= $this->Html->link($label, $url(['tab' => $key]), [
                    'aria-current' => $tab === $key ? 'page' : null,
                ]) ?>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
<?php elseif ($stage && !$site) : ?>
    <?= $this->Html->link('← ' . $tabs['published'], $url(['tab' => 'published'])) ?>
<?php endif; ?>
<?php if (!$space) : ?>
    <p><?= h(__d('cde', 'This project has no linked File Station folder.')) ?></p>
    <?php if ($admin && $project->active) : ?>
        <?= $this->Form->postButton(__d('cde', 'Create CDE'), ['action' => 'create', $id]) ?>
        <?= $this->Html->link(__d('cde', 'Link project folder'), ['action' => 'setup', $id], [
            'class' => 'btn', 'role' => 'button',
        ]) ?>
    <?php endif; ?>
<?php elseif ($tab === 'storage' && $admin && $project->active) : ?>
    <section class="document-card">
        <h2><?= h(__d('cde', 'Storage and synchronization')) ?></h2>
        <p><?= h(__d('cde', 'Project folder')) ?> · <code><?= h($space->folder) ?></code></p>
        <?= $this->element('Cde.scan_status') ?>
        <?= $this->Form->postButton(__d('cde', 'Scan exports'), [
            'action' => 'scan', $id, '?' => ['stage' => $stage],
        ]) ?>
        <?= $this->element('Cde.integrity', compact('id')) ?>
    </section>
<?php elseif (!$stage && $admin) : ?>
    <p><?= h(__d('cde', 'Select stages in the project settings.')) ?></p>
<?php elseif (!$stage) : ?>
    <p><?= h(__d('cde', 'You have no assigned stage in this project.')) ?></p>
<?php elseif ($site) : ?>
    <?= $this->element('Cde.site', compact('id', 'url', 'activeDisciplines')) ?>
<?php elseif ($tab === 'overview') : ?>
    <section class="document-card">
        <h2><?= h(__d('cde', 'Project information')) ?></h2>
        <p><?= h(__d('cde', 'Stage status')) ?>
            · <?= h(StageLayout::statuses()[$stages[$stage]['status'] ?? 'active']) ?></p>
        <?php if ($links) : ?>
            <h2><?= h(__d('cde', 'Stage references')) ?></h2>
            <?php foreach ($links as $source) : ?>
                <p><?= $this->Html->link($source->document->stage . ' · ' . basename($source->storage_path)
                    . sprintf(' · R%02d', $source->number), ['action' => 'review', $id, $source->id]) ?>
                    · <?= h(Issue::usage($source)) ?></p>
            <?php endforeach; ?>
        <?php endif; ?>
        <p><?= h($project->no . ' · ' . $project->title . ' · ' . $stages[$stage]['folder']) ?></p>
        <p><?= h(__d('cde', 'Your assignment')) ?> · <?= h(implode(' · ', array_filter([
            CdeRole::labels()[$role->value], $discipline,
        ]))) ?></p>
        <?php if (!$viewer) : ?>
            <p><?= h(__d('cde', 'WIP and Shared disciplines')) ?>
                · <?= h(implode(', ', $activeDisciplines) ?: '—') ?></p>
        <?php endif; ?>
        <?php if ($canWork) : ?>
            <p>
                <?= h(__d(
                    'cde',
                    'Stable PDF, IFC, IFCZIP and DWG files in export folders are registered automatically. ' .
                    'Submit revisions manually.',
                )) ?>
            </p>
        <?php endif; ?>
    </section>
<?php elseif (in_array($tab, ['notifications', 'audit'], true)) : ?>
    <?= $this->element('Cde.feed', compact('id', 'url')) ?>
<?php elseif ($tab === 'annotations') : ?>
    <?= $this->element('Cde.annotation_list', compact('id', 'url')) ?>
<?php elseif ($tab === 'catalog') : ?>
    <?= $this->element('Cde.catalog', compact('id', 'url', 'activeDisciplines')) ?>
<?php elseif (in_array($tab, ['documents', 'models', 'trash'], true)) : ?>
    <?= $this->element('Cde.register', compact('id', 'url')) ?>
<?php else : ?>
    <section class="catalog">
        <?= $this->element('Cde.revisions', [
            'id' => $id, 'tabs' => $tabs + $register, 'url' => $url, 'activeDisciplines' => $activeDisciplines,
        ]) ?>
    </section>
<?php endif; ?>
