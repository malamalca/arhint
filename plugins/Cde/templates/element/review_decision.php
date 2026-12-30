<?php
declare(strict_types=1);

use Cde\Lib\Issue;

/** @var \App\View\AppView $this */
?>
<div id="review-decision">
    <p><strong><?= h(__d('cde', 'Purpose')) ?></strong> · <?= h(Issue::purpose($revision)) ?></p>
    <?php if ($canDecide) : ?>
        <?= $this->Form->create(null, ['url' => $decide, 'data-review-form' => 'decide']) ?>
        <?= $this->Form->hidden('review_version', $version) ?>
        <?= $this->Form->control('decision', [
            'label' => __d('cde', 'Review decision'), 'options' => [
                'comment' => __d('cde', 'Add comment'), 'returned' => __d('cde', 'Return for correction'),
                'rejected' => __d('cde', 'Reject'), 'shared' => __d('cde', 'Approve for sharing'),
            ] + ($canPublishDirectly ? ['published' => __d('cde', 'Approve for publication')] : []),
        ]) ?>
        <?php if ($canPublishDirectly) : ?>
            <div data-direct-publish>
                <small>
                    <?= h(__d('cde', 'Direct publication leaves the current shared revision unchanged.')) ?>
                </small>
                <?php if ($revision->purpose_code === 'construction') : ?>
                    <?= $this->Form->control('construction', [
                        'type' => 'checkbox',
                        'label' => __d('cde', 'I authorize this exact PZI revision for construction.'),
                    ]) ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?= $this->Form->control('comment', [
            'type' => 'textarea', 'label' => __d('cde', 'Review comment'), 'maxlength' => 4000, 'rows' => 3,
        ]) ?>
        <small><?= h(__d('cde', 'A reason is required for rejection or correction.')) ?></small>
        <div><?= $this->Form->button(__d('cde', 'Save review')) ?></div>
        <?= $this->Form->end() ?>
    <?php elseif ($canPublish) : ?>
        <?= $this->Form->create(null, [
            'url' => ['action' => 'release', $id, $revision->id, 'published'],
        ]) ?>
        <?php if ($revision->purpose_code === 'construction') : ?>
            <?= $this->Form->control('construction', [
                'type' => 'checkbox', 'required' => true,
                'label' => __d('cde', 'I authorize this exact PZI revision for construction.'),
            ]) ?>
        <?php endif; ?>
        <?php if ($newerPublication !== null) : ?>
            <p class="message error" role="alert">
                <?= h(__d('cde', 'A newer publication (R{0}) was revoked.', $newerPublication)) ?>
            </p>
            <?= $this->Form->control('confirm_older', [
                'type' => 'checkbox', 'required' => true, 'value' => (string)$newerPublication,
                'label' => __d(
                    'cde',
                    'I confirm publication of the older revision R{0}.',
                    $revision->number,
                ),
            ]) ?>
        <?php endif; ?>
        <?= $this->Form->button(__d('cde', 'Authorize publication')) ?>
        <?= $this->Form->end() ?>
    <?php endif; ?>
</div>
