<?php
declare(strict_types=1);

use Cde\Lib\FileSort;
use Cde\Lib\ImagePreview;

/** @var \App\View\AppView $this */
$pdf = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf';
$image = ImagePreview::supports($path);
$folders = explode('/', $path);
$filename = array_pop($folders);
$folder = '';
$search = $this->getRequest()->getQuery('q');
[$label, $back] = match ($this->getRequest()->getQuery('from')) {
    'models' => [__d('cde', 'Models'), ['tab' => 'models']],
    'trash' => [__d('cde', 'Trash'), ['tab' => 'trash']],
    'all' => [__d('cde', 'All files'), ['tab' => 'documents', 'all' => 1]],
    'catalog', 'exports' => [__d('cde', 'Register'), ['tab' => 'catalog']],
    default => [null, []],
};
$trash = ($back['tab'] ?? null) === 'trash';
$sortParams = (new FileSort($this->getRequest()->getQueryParams()))->params();
$back['stage'] = $stage;
$back += $sortParams;
if (is_string($search) && $search !== '') {
    $back['q'] = $search;
}
?>
<section class="document-card file-preview">
    <h1>
        <span class="open-label preview">
            <svg aria-hidden="true"><use href="#preview"/></svg>
            <?= h($trash ? __d('cde', 'Preview') : __d('cde', 'WIP preview')) ?>
        </span>
        <?php foreach ($folders as $name) : ?>
            <?php $folder = ltrim($folder . '/' . $name, '/'); ?>
            <?= $this->Html->link($name, ['action' => 'index', $id, '?' => [
                'stage' => $stage, 'tab' => $trash ? 'trash' : 'documents', 'folder' => $folder,
            ] + $sortParams]) ?>
            <span aria-hidden="true">/</span>
        <?php endforeach; ?>
        <?= h($filename) ?>
    </h1>
    <?php if ($pdf) : ?>
        <?= $this->element('Cde.pdf') ?>
    <?php elseif ($image) : ?>
        <?= $this->element('Cde.image', compact('filename')) ?>
    <?php elseif ($ifc) : ?>
        <?= $this->element('Cde.ifc', [
            'primary' => $path . ' · ' . ($trash ? __d('cde', 'Moved to Trash') : __d('cde', 'Working copy')),
            'filename' => $path,
        ]) ?>
    <?php endif; ?>
    <div class="preview-footer">
        <?= $this->element('Cde.file_download', compact('pdf', 'image')) ?>
        <?php if ($submission) : ?>
            <?= $this->element('Cde.submit_revision', $submission + compact('id', 'stage')) ?>
        <?php endif; ?>
        <p><?= h($trash ? __d('cde', 'Moved to Trash') : __d('cde', 'Working copy. This file may change.')) ?></p>
        <?php if ($label !== null) : ?>
            <?= $this->Html->link('← ' . $label, ['action' => 'index', $id, '?' => $back]) ?>
        <?php endif; ?>
    </div>
</section>
