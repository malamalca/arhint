<?php
/** @var \App\View\AppView $this */
/** @var \Documents\Model\Entity\Invoice $document */
?>
<h2><?= h($document->no) ?></h2>
<p><?= h(__d('documents', 'Issued invoice data is locked.')) ?></p>
<?= $this->Form->create($document) ?>
<?= $this->Form->control('internal_note', ['type' => 'textarea', 'label' => __d('documents', 'Internal note')]) ?>
<?php if (!empty($projects)) : ?>
    <?= $this->Form->control('project_id', ['options' => $projects, 'empty' => true]) ?>
<?php endif; ?>
<?= $this->Form->button(__d('documents', 'Save')) ?>
<?= $this->Form->end() ?>
