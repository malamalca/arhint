<?php
declare(strict_types=1);

use Cde\Lib\DocumentMetadata;
use Cde\Lib\Workflow;

/** @var \App\View\AppView $this */
$viewer = $role === \Projects\Lib\CdeRole::Viewer;
$catalog = ['action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => $viewer ? 'published' : 'catalog']];
$types = DocumentMetadata::types();
$source = $metadata['source_document_id'] ?? '';
$reference = $metadata['reference_revision_id'] ?? '';
?>
<section class="document-card">
    <p>
        <?= $this->Html->link('← ' . ($viewer ? __d('cde', 'Authorized for construction') : __d('cde', 'Document register')), $catalog) ?>
        · <?= h($project->title) ?> / <?= h($stage) ?> <?= $discipline ? ' / ' . h($discipline) : '' ?>
    </p>
    <h1><?= h($metadata['document_no']) ?><?= $metadata['document_no'] === $metadata['title']
        ? '' : h(' · ' . $metadata['title']) ?></h1>
    <small><?= h(__d('cde', 'Document ID')) ?> · <?= h($doc->id) ?></small>
    <?php if ($origin) : ?>
        <p><?= h(__d('cde', 'Copied from')) ?> · <?= $this->Html->link(
            $origin->document->stage . ' · ' . basename($origin->storage_path) . sprintf(' · R%02d', $origin->number),
            ['action' => 'review', $id, $origin->id],
        ) ?></p>
    <?php endif; ?>
    <?php if ($editable) : ?>
        <div class="document-links">
            <?= $this->Html->link('WIP / ' . $doc->path, ['action' => 'index', $id, '?' => [
                'stage' => $stage, 'tab' => 'documents', 'folder' => dirname($doc->path) === '.' ? '' : dirname($doc->path),
            ]]) ?>
            <?= $this->Html->link(__d('cde', 'Download working file'), [
                'action' => 'download', $id, $stage, '?' => ['path' => $doc->path],
            ]) ?>
            <?php $ext = strtolower(pathinfo($doc->path, PATHINFO_EXTENSION)); ?>
            <?php if (in_array($ext, ['pdf', 'ifc', 'ifczip'], true)) : ?>
                <?= $this->Html->link($ext === 'pdf' ? __d('cde', 'View PDF') : __d('cde', 'IFC preview'), [
                    'action' => 'preview', $id, $stage, '?' => ['path' => $doc->path],
                ]) ?>
            <?php endif; ?>
            <?php if ($isExport) : ?>
                <?= $this->Html->link(__d('cde', 'View export'), ['action' => 'index', $id, '?' => [
                    'stage' => $stage, 'tab' => 'exports', 'q' => $doc->path,
                ]]) ?>
            <?php endif; ?>
        </div>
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
                'maxlength' => 255, 'required' => true,
            ]) ?>
            <?= $this->Form->control('document_type', [
                'label' => __d('cde', 'Document type'), 'options' => $types, 'default' => $metadata['document_type'],
            ]) ?>
            <?= $this->Form->control('responsible_id', [
                'label' => __d('cde', 'Responsible designer'), 'options' => $people,
                'empty' => '—', 'default' => $metadata['responsible_id'],
            ]) ?>
            <?= $this->Form->control('location', [
                'label' => __d('cde', 'Location'), 'default' => $metadata['location'], 'maxlength' => 255,
            ]) ?>
            <?php if ($isExport) : ?>
                <?= $this->Form->control('source_document_id', [
                    'label' => __d('cde', 'Source document'), 'options' => $sources, 'empty' => '—', 'default' => $source,
                ]) ?>
            <?php endif; ?>
            <?= $this->Form->control('reference_revision_id', [
                'label' => __d('cde', 'Reference revision'), 'options' => $references,
                'empty' => '—', 'default' => $reference,
            ]) ?>
        </div>
        <details>
            <summary>+ <?= h(__d('cde', 'Relink a moved or renamed file')) ?></summary>
            <p><?= h(__d('cde', 'Enter the existing path relative to WIP. This does not move files or rename releases.')) ?></p>
            <?= $this->Form->control('path', [
                'label' => __d('cde', 'Working file path'), 'default' => $doc->path,
            ]) ?>
        </details>
        <?= $this->Form->button(__d('cde', 'Save changes')) ?>
        </fieldset>
        <?= $this->Form->end() ?>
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
    <?php else : ?>
        <p><?= h(implode(' · ', array_filter([
            $types[$metadata['document_type']], $metadata['location'], $names[$metadata['responsible_id'] ?? ''] ?? null,
        ]))) ?></p>
    <?php endif; ?>
    <?php if ($rows) : ?>
        <p><?= h(__d('cde', 'Release filename')) ?> · <?= h(Workflow::destination($doc)) ?></p>
    <?php endif; ?>
    <?= $this->element('Cde.revisions', [
        'tab' => 'history', 'tabs' => ['history' => __d('cde', 'Revision history')],
    ]) ?>
</section>
