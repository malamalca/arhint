<?php
declare(strict_types=1);

use Cde\Lib\DocumentMetadata;

/** @var \App\View\AppView $this */
?>
<section class="site-home" data-online>
    <?= $this->element('Cde.online') ?>
    <?= $this->element('Cde.filters', [
        'id' => $id, 'url' => $url, 'activeDisciplines' => $activeDisciplines,
        'heading' => __d('cde', 'Authorized for construction'), 'count' => count($rows),
    ]) ?>
    <div class="site-grid" data-result>
        <?php foreach ($rows as $revision) : ?>
            <?php $meta = DocumentMetadata::submitted($revision); ?>
            <article>
                <small><?= h(implode(' · ', array_filter([
                    $stage, DocumentMetadata::discipline($revision->document->path, $stages[$stage]),
                    DocumentMetadata::types()[$meta['document_type']], $meta['location'],
                ]))) ?></small>
                <a class="drawing" href="<?= $this->Url->build(['action' => 'review', $id, $revision->id]) ?>">
                    <strong><?= h($meta['document_no']) ?></strong>
                    <b><?= sprintf('R%02d', $revision->number) ?></b>
                    <?php if ($meta['title'] !== '') : ?>
                        <span><?= h($meta['title']) ?></span>
                    <?php endif; ?>
                </a>
                <div><?= h(basename($revision->storage_path)) ?> · <?= h($revision->published_at->i18nFormat('dd.MM.yyyy')) ?></div>
                <div class="site-actions">
                    <?= $this->Html->link(__d('cde', 'Download'), ['action' => 'snapshot', $id, $revision->id]) ?>
                    <?= $this->Html->link(__d('cde', 'Drawing verification'), ['action' => 'check', $id, $revision->id]) ?>
                </div>
            </article>
        <?php endforeach; ?>
        <?php if (!$rows) : ?>
            <p class="empty"><?= h(__d('cde', 'No revisions to display.')) ?></p>
        <?php endif; ?>
    </div>
</section>
