<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$file = ['path' => $path, 'size' => $item->size, 'mtime' => $item->mtime];
?>
<?= $this->Html->link(__d('cde', 'Download file'), [
    'action' => 'download', $id, $stage, '?' => $trash ? $file + ['trash' => 1] : $file,
]) ?>
<?php if ($readOnly) : ?>
    <?php if ($doc) : ?>
        <?= $this->Html->link(__d('cde', 'Document details'), ['action' => 'document', $id, $doc->id]) ?>
    <?php endif; ?>
    <?php
    return; ?>
<?php endif; ?>
<?php if (!$trash) : ?>
    <?php if ($doc) : ?>
        <?= $this->Html->link(__d('cde', 'Document details'), ['action' => 'document', $id, $doc->id]) ?>
    <?php else : ?>
        <?= $this->Form->postButton(__d('cde', 'Register file'), ['action' => 'register', $id, $stage], [
            'data' => ['path' => $path],
        ]) ?>
    <?php endif; ?>
    <?= $this->element('Cde.submit_revision', [
        'id' => $id, 'item' => $item, 'last' => $doc ? ($latest[$doc->id] ?? null) : null, 'direct' => true,
    ]) ?>
<?php endif; ?>
<?= $this->Form->postButton(
    $trash ? __d('cde', 'Restore') : __d('cde', 'Move to Trash'),
    ['action' => 'recycle', $id, $stage, $trash ? 'restore' : 'trash'],
    [
        'data' => $file + ['from' => $from],
        'form' => [
            'class' => $trash ? 'restore' : 'trash',
            'data-confirm' => $trash ? null : __d('cde', 'Move “{0}” to Trash?', basename($path)),
        ],
    ],
);
