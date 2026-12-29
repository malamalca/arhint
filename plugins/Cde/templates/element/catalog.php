<?php
declare(strict_types=1);

use Cde\Lib\StageLayout;

/** @var \App\View\AppView $this */
$exportFolders = StageLayout::exportFolders($stages[$stage]);
?>
<section class="catalog">
    <?= $this->element('Cde.filters', [
        'id' => $id, 'url' => $url, 'activeDisciplines' => $activeDisciplines,
        'heading' => __d('cde', 'Document register'), 'count' => count($catalog),
    ]) ?>
    <?php foreach ($scanFailures ?? [] as $failedPath) : ?>
        <p class="message error"><?= h(__d('cde', 'Skipped unreadable export: {0}', $failedPath)) ?></p>
    <?php endforeach; ?>
    <?php if (!$catalog) : ?>
        <div class="empty">
            <?= h(__d('cde', 'No matching documents.')) ?>
            <?php if ($canWork && !array_filter($filters)) : ?>
                <p>
                    <?= h(__d(
                        'cde',
                        'Stable PDF, IFC, IFCZIP and DWG files in export folders are registered ' .
                        'automatically. Submit revisions manually.',
                    )) ?>
                </p>
                <?= $this->Html->link(__d('cde', 'Browse WIP'), $url(['tab' => 'documents'])) ?>
            <?php endif; ?>
        </div>
    <?php else : ?>
        <?= $this->element('Cde.document_table', ['id' => $id, 'items' => $catalog, 'tab' => $tab]) ?>
    <?php endif; ?>
    <?php if ($canWork) : ?>
        <?= $this->element('Cde.scan_status') ?>
    <?php endif; ?>
    <?php if ($role->managesFiles() && !$readOnly && isset($stages[$stage]['exports']) && $exportFolders) : ?>
        <details class="export-folders">
            <summary><?= h(__d('cde', 'Export folders')) ?> (<?= count($exportFolders) ?>)</summary>
            <?php foreach ($exportFolders as $exportFolder) : ?>
                <div>
                    <?= $this->Html->link($exportFolder, $url(['tab' => 'documents', 'folder' => $exportFolder])) ?>
                    <?= $this->Form->postButton(__d('cde', 'Remove from exports'), [
                        'action' => 'exportFolder', $id, $stage, '?' => ['from' => 'catalog'],
                    ], ['data' => ['path' => $exportFolder, 'enabled' => '0']]) ?>
                </div>
            <?php endforeach; ?>
        </details>
    <?php endif; ?>
</section>
