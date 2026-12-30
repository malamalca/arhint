<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\ImagePreview;
use Cde\Lib\Issue;

/** @var \App\View\AppView $this */
$filename = basename($revision->storage_path);
$pdf = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf';
$image = ImagePreview::supports($filename);
$states = DocumentCatalog::states($revision);
$labels = DocumentCatalog::labels();
$number = sprintf('R%02d', $revision->number);
[$tab, $back] = match ($this->getRequest()->getQuery('from')) {
    'activity' => ['activity', __d('cde', 'Revision history')],
    'archive' => ['archive', __d('cde', 'Archive')],
    default => ['catalog', __d('cde', 'Register')],
};
?>
<section class="document-card file-preview">
    <h1>
        <span class="open-label preview">
            <svg aria-hidden="true"><use href="#preview"/></svg>
            <?= h(__d('cde', 'Preview') . ' ' . $number) ?>
        </span>
        <?= h($filename) ?>
    </h1>
    <p><?= h(implode(' · ', array_map(fn($key) => $labels[$key], $states)) . ' · ' . Issue::usage($revision)) ?></p>
    <?= $this->element('Cde.revision_content', compact('pdf', 'image', 'filename', 'states')) ?>
    <div class="preview-footer">
        <?= $this->element('Cde.file_download', compact('pdf', 'image')) ?>
        <p><?= $this->Html->link(__d('cde', 'Review {0}', $number), ['action' => 'review', $id, $revision->id]) ?></p>
        <?= $this->Html->link('← ' . $back, ['action' => 'index', $id, '?' => compact('stage', 'tab')]) ?>
    </div>
</section>
