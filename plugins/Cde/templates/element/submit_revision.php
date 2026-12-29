<?php
declare(strict_types=1);

use Cde\Lib\Issue;
use Cde\Lib\Review;

/** @var \App\View\AppView $this */
$same = !$direct && $last && $last->checksum === $item->checksum;
$samePurpose = $same && Review::canResubmit($last, $last->document);
$fieldId = $direct ? hash('sha256', $item->path) : $item->id;
?>
<details>
    <summary>
        <?= h($same && !$samePurpose ? __d('cde', 'Reissue for another purpose') : __d('cde', 'Submit revision')) ?>
    </summary>
    <?= $this->Form->create(null, ['url' => $direct
        ? ['action' => 'submitWorking', $id, $stage] : ['action' => 'submit', $id, $item->id]]) ?>
    <?php if ($direct) : ?>
        <?php foreach (['path', 'size', 'mtime'] as $key) : ?>
            <?= $this->Form->hidden($key, ['value' => $item->$key]) ?>
        <?php endforeach; ?>
        <?php if ($last) : ?>
            <?= $this->Form->hidden('reissue', ['value' => $last->id]) ?>
        <?php endif; ?>
    <?php else : ?>
        <?= $this->Form->hidden('checksum', ['value' => $item->checksum]) ?>
    <?php endif; ?>
    <?php $purposes = Issue::options($stage); ?>
    <?php if ($same) : ?>
        <?php if (!$samePurpose && $last->purpose_code !== null) : ?>
            <?php unset($purposes[$last->purpose_code]); ?>
        <?php endif; ?>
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
