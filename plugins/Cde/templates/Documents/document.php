<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\ImagePreview;
use Cde\Lib\Workflow;
use Projects\Lib\CdeRole;

/** @var \App\View\AppView $this */
$viewer = $role === CdeRole::Viewer;
$catalog = ['action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => $viewer ? 'published' : 'catalog']];
$types = DocumentMetadata::types();
$source = $metadata['source_document_id'] ?? '';
$reference = $metadata['reference_revision_id'] ?? '';
$latest = $rows[0] ?? null;
$published = array_find($rows, fn($revision) => $revision->number === $doc->published);
$previewPath = $latest ? $latest->storage_path : $doc->path;
$format = strtolower(pathinfo($previewPath, PATHINFO_EXTENSION));
$isModel = in_array($format, ['ifc', 'ifczip'], true);
$download = $latest
    ? ['action' => 'snapshot', $id, $latest->id]
    : ['action' => 'download', $id, $stage, '?' => ['path' => $doc->path]];
$open = $latest
    ? ['action' => 'review', $id, $latest->id]
    : ['action' => 'preview', $id, $stage, '?' => ['path' => $doc->path, 'from' => 'catalog']];
$caption = $latest ? __d('cde', 'Review {0}', sprintf('R%02d', $latest->number)) : __d('cde', 'WIP preview');
$choices = static function (array $options, ?string $current): array {
    if ($current && !isset($options[$current])) {
        $options[$current] = __d('cde', 'Keep current value (no longer available)');
    }

    return $options;
};
$back = $viewer ? __d('cde', 'Authorized for construction') : __d('cde', 'Document register');
$thumbnail = $format === 'pdf' || $isModel || ImagePreview::supports($previewPath);
$loading = $format === 'pdf' ? __d('cde', 'Loading PDF…') : __d('cde', 'Loading preview…');
?>
<section class="document-card">
    <p class="document-trail">
        <?= $this->Html->link('← ' . $back, $catalog) ?>
        · <?= h($stage) ?><?= $discipline ? ' / ' . h($discipline) : '' ?>
    </p>
    <div class="document-heading">
        <?php if (($latest || $editable) && $thumbnail) : ?>
            <a class="document-thumbnail" href="<?= $this->Url->build($open) ?>"
                <?php if ($format === 'pdf') : ?>
                data-pdf="<?= $this->Url->build($download) ?>"
                data-module="<?= h($this->Url->webroot('js/vendor/pdfjs/pdf.min.mjs')) ?>"
                data-worker="<?= h($this->Url->webroot('js/vendor/pdfjs/pdf.worker.min.mjs')) ?>"
                <?php else : ?>
                data-media="<?= $this->Url->build($download) ?>"
                <?php endif; ?>>
                <span class="thumbnail-page">
                    <span data-notice><?= h($loading) ?></span>
                    <canvas hidden></canvas>
                </span>
                <strong class="open-label <?= $latest ? 'revision' : 'preview' ?>">
                    <svg aria-hidden="true"><use href="#<?= $latest ? 'review' : 'preview' ?>"/></svg>
                    <?= h($caption) ?>
                </strong>
            </a>
            <?= $this->Html->script($format === 'pdf' ? 'Cde.pdf' : 'Cde.media', [
                'defer' => true, 'timestamp' => 'force',
            ]) ?>
        <?php endif; ?>
        <h1><?= h(DocumentMetadata::label($metadata)) ?></h1>
        <dl class="document-facts">
            <div>
                <dt><?= h(__d('cde', 'Document type')) ?></dt>
                <dd><?= h($types[$metadata['document_type']]) ?></dd>
            </div>
            <div>
                <dt><?= h(__d('cde', 'Responsible designer')) ?></dt>
                <dd><?= h($names[$metadata['responsible_id'] ?? ''] ?? '—') ?></dd>
            </div>
            <div>
                <dt><?= h(__d('cde', 'Location')) ?></dt>
                <dd><?= h($metadata['location'] !== '' ? $metadata['location'] : '—') ?></dd>
            </div>
        </dl>
        <?php if ($origin) : ?>
            <p><?= h(__d('cde', 'Copied from')) ?> ·
            <?= $this->Html->link(
                $origin->document->stage . ' · ' . basename($origin->storage_path) .
                    sprintf(' · R%02d', $origin->number),
                ['action' => 'review', $id, $origin->id],
            ) ?></p>
        <?php endif; ?>
        <?php if ($published || $editable) : ?>
            <div class="document-links">
                <?php if ($published) : ?>
                    <?= $this->Html->link(
                        __d('cde', 'Download published revision {0}', sprintf('R%02d', $published->number)),
                        ['action' => 'snapshot', $id, $published->id],
                        ['class' => 'published-download'],
                    ) ?>
                <?php endif; ?>
                <?php if ($editable) : ?>
                    <?= $this->Html->link(__d('cde', 'Download WIP'), [
                        'action' => 'download', $id, $stage, '?' => ['path' => $doc->path],
                    ]) ?>
                    <?php $ext = strtolower(pathinfo($doc->path, PATHINFO_EXTENSION)); ?>
                    <?php if (in_array($ext, ['pdf', 'ifc', 'ifczip'], true)) : ?>
                        <?= $this->Html->link(__d('cde', 'WIP preview'), [
                            'action' => 'preview', $id, $stage, '?' => ['path' => $doc->path],
                        ]) ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if (!$readOnly && isset($sharedRevision)) : ?>
        <details class="document-section" id="public-link">
            <summary><?= h(__d('cde', 'Public link')) ?></summary>
            <?= $this->Form->create(null, [
                'class' => 'metadata',
                'url' => ['action' => 'publicLink', $id, $sharedRevision->id, $publicToken ? 'revoke' : 'create'],
            ]) ?>
            <p>
                <strong><?= sprintf('R%02d', $sharedRevision->number) ?></strong> ·
                <?= h(__d('cde', 'Anyone with the link can download the latest shared revision without signing in.')) ?>
            </p>
            <?php if ($publicToken) : ?>
                <input type="url" readonly id="public-url" aria-label="<?= h(__d('cde', 'Public link')) ?>"
                    value="<?= $this->Url->build([
                        'controller' => 'Links', 'action' => 'download', $doc->id, $publicToken,
                    ], ['fullBase' => true]) ?>">
                <p>
                    <button class="btn" type="button" hidden data-copy-link
                        data-success="<?= h(__d('cde', 'Link copied')) ?>"
                        data-fallback="<?= h(__d('cde', 'Copy the selected link manually.')) ?>">
                        <?= h(__d('cde', 'Copy link')) ?>
                    </button>
                    <span role="status"></span>
                </p>
                <?= $this->Form->button(__d('cde', 'Revoke public link'), ['class' => 'secondary']) ?>
            <?php else : ?>
                <?= $this->Form->button(__d('cde', 'Create public link')) ?>
            <?php endif; ?>
            <?= $this->Form->end() ?>
        </details>
    <?php endif; ?>
    <details class="document-section">
        <summary><?= h(__d('cde', 'File details')) ?></summary>
        <dl class="document-paths">
            <?php if ($editable) : ?>
                <dt><?= h(__d('cde', 'Working file path')) ?></dt>
                <dd><?= $this->Html->link('WIP / ' . $doc->path, ['action' => 'index', $id, '?' => [
                    'stage' => $stage,
                    'tab' => 'documents', 'folder' => dirname($doc->path) === '.' ? '' : dirname($doc->path),
                ]]) ?></dd>
            <?php endif; ?>
            <?php if ($rows) : ?>
                <dt><?= h(__d('cde', 'Release filename')) ?></dt>
                <dd><?= h(Workflow::destination($doc)) ?></dd>
            <?php endif; ?>
            <dt><?= h(__d('cde', 'Document ID')) ?></dt>
            <dd><?= h($doc->id) ?></dd>
        </dl>
    </details>
    <?php if ($editable) : ?>
        <details class="document-section"<?= $proposed || $this->getRequest()->is('post') ? ' open' : '' ?>>
            <summary><?= h($readOnly ? __d('cde', 'Document details') : __d('cde', 'Edit details')) ?></summary>
            <?= $this->Form->create(null, ['class' => 'metadata']) ?>
            <fieldset <?= $readOnly ? 'disabled' : '' ?>>
            <?= $this->Form->hidden('edit_version', ['value' => $doc->edit_version]) ?>
            <div class="metadata-fields">
                <?= $this->Form->control('document_no', [
                    'label' => __d('cde', 'Document number'), 'default' => $metadata['document_no'],
                    'maxlength' => 100, 'required' => true,
                ]) ?>
                <?= $this->Form->control('title', [
                    'label' => __d('cde', 'Document title'), 'default' => $metadata['title'],
                    'maxlength' => 255, 'required' => false, 'placeholder' => __d('cde', 'e.g. Ground floor plan'),
                ]) ?>
                <?= $this->Form->control('document_type', [
                    'label' => __d('cde', 'Document type'),
                    'options' => $types, 'default' => $metadata['document_type'],
                ]) ?>
                <?= $this->Form->control('responsible_id', [
                    'label' => __d('cde', 'Responsible designer'),
                    'options' => $choices($people, $metadata['responsible_id']),
                    'empty' => '—', 'default' => $metadata['responsible_id'],
                ]) ?>
                <?= $this->Form->control('location', [
                    'label' => __d('cde', 'Location'), 'default' => $metadata['location'], 'maxlength' => 255,
                    'placeholder' => __d('cde', 'e.g. ground floor, north facade, building A'),
                ]) ?>
                <?php if ($isExport || $source !== '') : ?>
                    <?= $this->Form->control('source_document_id', [
                        'label' => __d('cde', 'Source document'),
                        'options' => $choices($sources, $source), 'empty' => '—', 'default' => $source,
                    ]) ?>
                <?php endif; ?>
                <?= $this->Form->control('reference_revision_id', [
                    'label' => __d('cde', 'Reference revision'), 'options' => $choices($references, $reference),
                    'empty' => '—', 'default' => $reference,
                ]) ?>
            </div>
            <details<?= $this->getRequest()->getData('path', $proposed ?? $doc->path) !== $doc->path ? ' open' : '' ?>>
                <summary>+ <?= h(__d('cde', 'Relink a moved or renamed file')) ?></summary>
                <p>
                    <?= h(__d(
                        'cde',
                        'Enter the existing path relative to WIP. This does not move files or rename ' .
                        'releases.',
                    )) ?>
                </p>
                <?= $this->Form->control('path', [
                    'label' => __d('cde', 'Working file path'), 'default' => $proposed ?? $doc->path,
                ]) ?>
            </details>
            <?= $this->Form->button(__d('cde', 'Save changes')) ?>
            </fieldset>
            <?= $this->Form->end() ?>
        </details>
        <?php if ($outputs || isset($sources[$source]) || isset($references[$reference])) : ?>
            <h2><?= h(__d('cde', 'Related documents')) ?></h2>
            <ul>
                <?php if (isset($sources[$source])) : ?>
                    <li><?= $this->Html->link($sources[$source], ['action' => 'document', $id, $source]) ?></li>
                <?php endif; ?>
                <?php foreach ($outputs as $outputId => $label) : ?>
                    <li><?= $this->Html->link($label, ['action' => 'document', $id, $outputId]) ?></li>
                <?php endforeach; ?>
                <?php if (isset($references[$reference])) : ?>
                    <li><?= $this->Html->link($references[$reference], ['action' => 'review', $id, $reference]) ?></li>
                <?php endif; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
    <?= $this->element('Cde.revisions', [
        'tab' => 'history', 'tabs' => ['history' => __d('cde', 'Revision history')],
        'rows' => DocumentCatalog::revisionRows($rows, $stages[$stage]),
    ]) ?>
</section>
