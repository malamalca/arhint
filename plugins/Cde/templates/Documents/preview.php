<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$pdf = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf';
$search = $this->getRequest()->getQuery('q');
[$label, $back] = match ($this->getRequest()->getQuery('from')) {
    'models' => [__d('cde', 'Models'), ['tab' => 'models']],
    'trash' => [__d('cde', 'Trash'), ['tab' => 'trash']],
    'exports' => [__d('cde', 'Exports'), ['tab' => 'exports']],
    'all' => [__d('cde', 'All files'), ['tab' => 'documents', 'all' => 1]],
    'catalog' => [__d('cde', 'Register'), ['tab' => 'catalog']],
    default => ['WIP', ['tab' => 'documents', 'folder' => dirname($path) === '.' ? '' : dirname($path)]],
};
$back['stage'] = $stage;
if (is_string($search) && $search !== '') {
    $back['q'] = $search;
}
?>
<section class="document-card">
    <p><?= $this->Html->link('← ' . $label, ['action' => 'index', $id, '?' => $back]) ?></p>
    <h1><?= h($path) ?></h1>
    <p><?= h($back['tab'] === 'trash' ? __d('cde', 'Moved to Trash') : __d('cde', 'Working copy. This file may change.')) ?></p>
    <?= $this->element('Cde.file_download', compact('pdf')) ?>
    <?php if ($pdf) : ?>
        <?= $this->element('Cde.pdf') ?>
    <?php elseif ($ifc) : ?>
        <?= $this->element('Cde.ifc', ['primary' => $path, 'filename' => $path]) ?>
    <?php endif; ?>
</section>
