<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\ImagePreview;
use Cde\Lib\Issue;
use Cde\Lib\Review;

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
$viewer = $pdf || $ifc || $image;
$annotate = $threads || ($internal && $viewer && Review::pending($revision));
$tabs = [];
if ($annotate) {
    $tabs['notes'] = __d('cde', 'Annotations');
}
if ($canDecide || $canPublish) {
    $tabs['decision'] = __d('cde', 'Decision');
}
$tabs['details'] = __d('cde', 'Details');
if ($internal) {
    $tabs['history'] = __d('cde', 'History');
}
$milestones = ['author' => 'Submitted', 'shared' => 'Shared', 'published' => 'Published'];
?>
<?php if ($annotate) : ?>
    <?= $this->Html->script('Cde.annotations', ['defer' => true, 'timestamp' => 'force']) ?>
<?php endif; ?>
<section class="document-card file-preview">
    <div class="<?= $pdf || $ifc || $image ? 'review-grid' : 'review-only' ?>">
        <div class="review-preview">
            <?= $this->element('Cde.revision_content', compact('pdf', 'image', 'filename', 'states')) ?>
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
            <div class="review-heading">
                <h1><?= h($meta['title'] === '' ? $meta['document_no'] : $meta['title']) ?>
                    <span class="open-label revision">
                        <svg aria-hidden="true"><use href="#review"/></svg>
                        <?= h(__d('cde', 'Review {0}', sprintf('R%02d', $revision->number))) ?>
                    </span>
                </h1>
                <div><?= h($filename) ?> · <?= h($stage) ?>
                    · <?= h(implode(' · ', array_map(fn($key) => $labels[$key], $states))) ?></div>
            </div>
            <?php if (count($tabs) > 1) : ?>
                <div class="review-tabs" role="tablist" aria-label="<?= h(__d('cde', 'Revision details')) ?>" hidden>
                    <?php foreach ($tabs as $tab => $label) : ?>
                        <button type="button" role="tab" id="tab-<?= $tab ?>" aria-controls="review-<?= $tab ?>">
                            <?= h($label) ?>
                            <?php if ($tab === 'notes') : ?>
                                <span data-count><?= count($threads) ?></span>
                            <?php endif; ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($annotate) : ?>
                <?= $this->element('Cde.annotations', compact('decide', 'version', 'pdf', 'image', 'viewer')) ?>
            <?php endif; ?>
            <div id="review-details">
                <p><?= h($project->title) ?> / <?= h($stage) ?></p>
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
                        <?= $this->Form->create(null, ['url' => $decide, 'data-review-form' => 'assign']) ?>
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
            </div>
            <?php if ($canDecide || $canPublish) : ?>
                <?= $this->element('Cde.review_decision', compact('decide', 'version')) ?>
            <?php endif; ?>
            <div id="review-history" class="review-history"<?= !$internal ? ' hidden' : '' ?>>
                <?php if ($internal && !$events) : ?>
                    <p><?= h(__d('cde', 'No review activity yet.')) ?></p>
                <?php endif; ?>
                <?php if ($events) : ?>
                    <h2><?= h(__d('cde', 'Review history')) ?></h2>
                    <?php foreach ($events as $event) : ?>
                        <div class="review-event">
                            <strong><?= h($actions[$event->action]) ?></strong>
                            <?php if ($event->reviewer_id) : ?>
                                · <?= h($names[$event->reviewer_id] ?? $event->reviewer_id) ?>
                            <?php endif; ?>
                            <div class="event-author">
                                <?= h($names[$event->actor_id] ?? $event->actor_id) ?> · <?= h($event->created) ?>
                            </div>
                            <?php
                            $source = $event->annotation_id ?? $event->id;
                            $pin = $pinNumbers[$source] ?? null;
                            ?>
                            <?php if (isset($notes[$source])) : ?>
                                <button type="button" disabled data-jump="<?= $pin ?>">
                                    #<?= $pin ?>
                                    <?php if ($pdf) : ?>
                                        · <?= h(__d('cde', 'Page')) ?> <?= (int)$notes[$source]->anchor['page'] ?>
                                    <?php endif; ?>
                                    · <?= h(__d('cde', 'Show on document')) ?>
                                </button>
                            <?php elseif ($pin !== null) : ?>
                                <span>#<?= $pin ?></span>
                            <?php endif; ?>
                            <?php if ($event->comment !== null) : ?>
                                <p><?= nl2br(h($event->comment)) ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
