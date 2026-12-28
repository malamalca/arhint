<?php
declare(strict_types=1);

use Cde\Lib\Issue;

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
    <?php return; ?>
<?php endif; ?>
<?php if (!$trash) : ?>
    <?php if ($doc) : ?>
        <?= $this->Html->link(__d('cde', 'Document details'), ['action' => 'document', $id, $doc->id]) ?>
    <?php else : ?>
        <?= $this->Form->postButton(__d('cde', 'Register file'), ['action' => 'register', $id, $stage], [
            'data' => ['path' => $path],
        ]) ?>
    <?php endif; ?>
    <?php if ($same) : ?>
        <?= $this->Html->link(__d('cde', 'Open revision') . sprintf(' · R%02d', $last->number), [
            'action' => 'review', $id, $last->id,
        ]) ?>
    <?php endif; ?>
    <?php $direct = $tab !== 'exports' && $item->size > 0; ?>
    <?php if ($ready || $direct) : ?>
        <?php $fieldId = $direct ? hash('sha256', $path) : $item->id; ?>
        <details>
            <summary><?= h($same ? __d('cde', 'Reissue for another purpose') : __d('cde', 'Submit revision')) ?></summary>
            <?= $this->Form->create(null, ['url' => $direct
                ? ['action' => 'submitWorking', $id, $stage] : ['action' => 'submit', $id, $item->id]]) ?>
            <?php if ($direct) : ?>
                <?php foreach ($file as $key => $value) : ?>
                    <?= $this->Form->hidden($key, ['value' => $value]) ?>
                <?php endforeach; ?>
                <?php if ($doc && isset($latest[$doc->id])) : ?>
                    <?= $this->Form->hidden('reissue', ['value' => $latest[$doc->id]->id]) ?>
                <?php endif; ?>
            <?php else : ?>
                <?= $this->Form->hidden('checksum', ['value' => $item->checksum]) ?>
            <?php endif; ?>
            <?php $purposes = Issue::options($stage); ?>
            <?php if ($same) : ?>
                <?php unset($purposes[$last->purpose_code]); ?>
                <?= $this->Form->hidden('reissue', ['value' => $last->id]) ?>
            <?php endif; ?>
            <?= $this->Form->control('purpose', [
                'label' => __d('cde', 'Purpose'), 'required' => true, 'options' => $purposes,
                'empty' => '—', 'id' => 'purpose-' . $fieldId,
            ]) ?>
            <?= $this->Form->control('reviewer_id', [
                'label' => __d('cde', 'Reviewer'), 'options' => $reviewers,
                'empty' => __d('cde', 'Project coordinators'), 'id' => 'reviewer-' . $fieldId,
            ]) ?>
            <?= $this->Form->button(__d('cde', 'Submit revision')) ?>
            <?= $this->Form->end() ?>
        </details>
    <?php endif; ?>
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
) ?>
