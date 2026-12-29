<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\ImagePreview;
use Cde\Lib\Issue;
use Cde\Lib\Review;
use Cde\Lib\Workflow;

/** @var \App\View\AppView $this */
$meta = DocumentMetadata::submitted($revision);
$states = DocumentCatalog::states($revision);
$labels = DocumentCatalog::labels();
$actions = Review::labels();
$filename = basename($revision->storage_path);
$pdf = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf';
$image = ImagePreview::supports($filename);
$decide = ['action' => 'decide', $id, $revision->id];
$version = ['value' => $revision->review_version];
$unshared = array_any($events, fn($event) => $event->action === 'unshared');
$milestones = ['author' => 'Submitted', 'shared' => 'Shared', 'published' => 'Published'];
?>
<section class="document-card file-preview">
    <div class="<?= $pdf || $ifc || $image ? 'review-grid' : 'review-only' ?>">
        <div class="review-preview">
            <?php if ($pdf) : ?>
                <?= $this->element('Cde.pdf') ?>
            <?php elseif ($image) : ?>
                <?= $this->element('Cde.image', compact('filename')) ?>
            <?php elseif ($ifc) : ?>
                <?= $this->element('Cde.ifc', [
                    'primary' => Workflow::destination($doc) . sprintf(' · R%02d', $revision->number),
                    'filename' => $filename,
                ]) ?>
            <?php endif; ?>
            <?php if (array_any($events, fn($event) => $event->action === 'revoked')) : ?>
                <p class="message error" role="alert">
                    <?= h(__d('cde', 'Publication revoked. Do not use this revision for construction.')) ?>
                </p>
            <?php elseif (in_array('archive', $states, true) && $unshared) : ?>
                <p class="message error" role="alert"><?= h(__d('cde', 'Withdrawn from Shared')) ?></p>
            <?php elseif (in_array('archive', $states, true)) : ?>
                <p class="message error" role="alert">
                    <?= h(__d('cde', 'Superseded revision. Do not use for current work.')) ?>
                </p>
            <?php elseif ($revision->review_result) : ?>
                <p class="message error"><?= h(__d('cde', 'Correct the working file and submit a new revision.')) ?></p>
            <?php endif; ?>
            <div class="preview-footer">
                <?= $this->element('Cde.file_download', compact('pdf', 'image')) ?>
                <p>
                    <?= $this->Html->link(__d('cde', 'Document details'), ['action' => 'document', $id, $doc->id]) ?>
                    <?php if ($canReview) : ?>
                        · <?= $this->Html->link(__d('cde', 'My reviews'), [
                            'action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => 'reviews'],
                        ]) ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <div class="review-panel">
            <h1><?= h($meta['title'] === '' ? $meta['document_no'] : $meta['title']) ?>
                · <?= sprintf('R%02d', $revision->number) ?></h1>
            <p><?= h($project->title) ?> / <?= h($stage) ?></p>
            <p><?= h($filename) ?> · <?= h(implode(' · ', array_map(fn($key) => $labels[$key], $states))) ?></p>
            <h2><?= h(__d('cde', 'Revision details')) ?></h2>
            <p><?= h($meta['document_no']) ?> · <?= h(DocumentMetadata::types()[$meta['document_type']]) ?></p>
            <p><strong><?= h(__d('cde', 'Purpose')) ?></strong> · <?= h(Issue::purpose($revision)) ?></p>
            <p class="message <?= Issue::construction($revision) ? 'authorized' : '' ?>">
                <strong><?= h(__d('cde', 'Permitted use')) ?></strong><br><?= h(Issue::usage($revision)) ?>
            </p>
            <?php foreach ($milestones as $key => $label) : ?>
                <?php $actor = $key === 'author' ? $revision->author_id : $revision->get($key . '_by'); ?>
                <?php if ($actor) : ?>
                    <p><?= h(__d('cde', $label)) ?> · <?= h($names[$actor] ?? $actor) ?><br>
                        <small>
                            <?= h($key === 'author' ? $revision->created : $revision->get($key . '_at')) ?>
                        </small></p>
                <?php endif; ?>
            <?php endforeach; ?>
            <details><summary>SHA-256</summary><small><?= h($revision->checksum) ?></small></details>
            <?php if ($qr) : ?>
                <details class="drawing-qr">
                    <summary><?= h(__d('cde', 'Drawing verification')) ?> · QR</summary>
                    <a href="<?= h($qr['url']) ?>">
                        <img width="220" height="220" src="<?= h($qr['src']) ?>" alt="QR">
                    </a>
                    <a href="<?= h($qr['src']) ?>"
                        download="<?= h($meta['document_no']) ?>-<?= sprintf('R%02d', $revision->number) ?>.svg">
                        <?= h(__d('cde', 'Download QR code')) ?>
                    </a>
                </details>
            <?php endif; ?>
            <?php if ($targets) : ?>
                <details>
                    <summary><?= h(__d('cde', 'Use in another stage')) ?></summary>
                    <?= $this->Form->create(null, ['url' => ['action' => 'transfer', $id, $revision->id]]) ?>
                    <?= $this->Form->control('target', [
                        'label' => __d('cde', 'Target stage and action'), 'options' => $targets,
                        'required' => true, 'empty' => '—',
                    ]) ?>
                    <?= $this->Form->button(__d('cde', 'Continue')) ?>
                    <?= $this->Form->end() ?>
                </details>
            <?php endif; ?>
            <?php if ($internal && Review::pending($revision)) : ?>
                <p><?= h(__d('cde', 'Reviewer')) ?> ·
                    <?= h($revision->reviewer_id
                        ? ($names[$revision->reviewer_id] ?? $revision->reviewer_id)
                        : __d('cde', 'Project coordinators')) ?></p>
            <?php endif; ?>
            <?php if ($reviewers) : ?>
                <details>
                    <summary><?= h(__d('cde', 'Assign reviewer')) ?></summary>
                    <?= $this->Form->create(null, ['url' => $decide]) ?>
                    <?= $this->Form->hidden('review_version', $version) ?>
                    <?= $this->Form->hidden('decision', ['value' => 'assigned']) ?>
                    <?= $this->Form->control('reviewer_id', [
                        'label' => __d('cde', 'Reviewer'), 'options' => $reviewers, 'empty' => '—',
                        'required' => true, 'default' => $revision->reviewer_id,
                    ]) ?>
                    <?= $this->Form->button(__d('cde', 'Assign reviewer')) ?>
                    <?= $this->Form->end() ?>
                </details>
            <?php endif; ?>
            <?php if ($independentRequired) : ?>
                <p class="message"><?= h(__d('cde', 'Another person must approve your submission.')) ?></p>
            <?php endif; ?>
            <?php if ($canDecide) : ?>
                <?= $this->Form->create(null, ['url' => $decide]) ?>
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
                <?= $this->Form->create(null, ['url' => ['action' => 'release', $id, $revision->id, 'published']]) ?>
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
                        'label' => __d('cde', 'I confirm publication of the older revision R{0}.', $revision->number),
                    ]) ?>
                <?php endif; ?>
                <?= $this->Form->button(__d('cde', 'Authorize publication')) ?>
                <?= $this->Form->end() ?>
            <?php endif; ?>
            <?php foreach (array_intersect($states, ['shared', 'published']) as $state) : ?>
                <?= $this->element('Cde.withdraw', compact('id', 'revision', 'state')) ?>
            <?php endforeach; ?>
            <?php if ($project->active && $mine && !$mine->acknowledged) : ?>
                <p><?= h(__d('cde', 'Confirming receipt does not approve the revision.')) ?></p>
                <?= $this->Form->postButton(__d('cde', 'Acknowledge receipt'), [
                    'action' => 'acknowledge', $id, $revision->id,
                ]) ?>
            <?php elseif ($mine) : ?>
                <p><?= h(__d('cde', 'Receipt acknowledged')) ?> · <?= h($mine->acknowledged) ?></p>
            <?php endif; ?>
            <?php if ($receipts) : ?>
                <details>
                    <summary><?= h(__d('cde', 'Publication recipients')) ?> (<?= count($receipts) ?>)</summary>
                    <?php foreach ($receipts as $item) : ?>
                        <div class="review-event">
                            <strong><?= h($names[$item->user_id] ?? $item->user_id) ?></strong>
                            <div><?= h(match ($item->status) {
                                'sent' => __d('cde', 'Email sent') . ' · ' . $item->sent,
                                'failed' => __d('cde', 'Email failed'),
                                'skipped' => __d('cde', 'Email skipped'),
                                default => __d('cde', 'Email queued'),
                                 }) ?></div>
                            <div><?= h($item->acknowledged
                                ? __d('cde', 'Receipt acknowledged') . ' · ' . $item->acknowledged
                                : __d('cde', 'Receipt pending')) ?></div>
                        </div>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>
            <?php if ($events) : ?>
                <h2><?= h(__d('cde', 'Review history')) ?></h2>
                <?php foreach ($events as $event) : ?>
                    <div class="review-event">
                        <strong><?= h($actions[$event->action]) ?></strong>
                        <?php if ($event->reviewer_id) : ?>
                            · <?= h($names[$event->reviewer_id] ?? $event->reviewer_id) ?>
                        <?php endif; ?>
                        <div><?= h($names[$event->actor_id] ?? $event->actor_id) ?> · <?= h($event->created) ?></div>
                        <?php if ($event->comment !== null) : ?>
                            <p><?= nl2br(h($event->comment)) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</section>
