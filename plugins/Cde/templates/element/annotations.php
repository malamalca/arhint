<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$canMark = $canDecide && $viewer;
$canDiscuss = $internal && !$readOnly;
$selected = $this->getRequest()->getQuery('note');
$states = [
    'open' => __d('cde', 'Open annotations'),
    'resolved' => __d('cde', 'Resolved annotations'),
    'all' => __d('cde', 'All annotations'),
];
uasort($threads, static fn($a, $b) => $b->last_event <=> $a->last_event);
$hint = $ifc
    ? __d('cde', 'Select a model surface. Click again to move the pin. Esc cancels all changes.')
    : __d('cde', 'Select a point on the document. Click again to move the pin. Esc cancels all changes.');
?>
<section id="review-notes" class="review-notes" aria-label="<?= h(__d('cde', 'Annotations')) ?>">
    <div class="note-tools">
        <?php if ($canMark) : ?>
            <button type="button" data-mark disabled>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                <?= h(__d('cde', 'New annotation')) ?>
            </button>
        <?php endif; ?>
        <?php if ($internal && $viewer) : ?>
            <a data-bcf href="<?= $this->Url->build(['action' => 'bcf', $id, $revision->id]) ?>"
                <?= !$notes ? 'hidden' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/>
                </svg>
                <?= h(__d('cde', 'Export BCF')) ?>
            </a>
        <?php endif; ?>
        <button type="button" class="note-filter" popovertarget="note-filter" hidden
            aria-label="<?= h(__d('cde', 'Filter annotations')) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M3 4h18l-7 9v5l-4 2v-7Z"/>
            </svg>
        </button>
        <div id="note-filter" popover="auto" role="group" aria-label="<?= h(__d('cde', 'Filter annotations')) ?>">
            <?php foreach ($states as $state => $label) : ?>
                <button type="button" data-status="<?= $state ?>"
                    aria-pressed="<?= $state === 'open' ? 'true' : 'false' ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
                    <span><?= h($label) ?></span>
                    <small></small>
                </button>
            <?php endforeach; ?>
        </div>
    </div>
    <?php if ($canMark) : ?>
        <div id="note-menu" popover="auto">
            <button type="button" data-operation="edit">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16 13-13 4 4-13 13-5 1zM14 6l4 4"/></svg>
                <?= h(__d('cde', 'Edit annotation')) ?>
            </button>
            <button type="button" data-operation="move">
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/>
                </svg>
                <?= h(__d('cde', 'Move pin')) ?>
            </button>
            <button type="button" data-operation="remove">
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/>
                </svg>
                <?= h(__d('cde', 'Remove annotation')) ?>
            </button>
        </div>
        <div class="note-editor" hidden
            data-snapshot="<?= (int)function_exists('imagecreatefromstring') ?>"
            data-invalid="<?= h(__d('cde', 'The form has expired. Copy your text and reload the review.')) ?>"
            data-denied="<?= h(__d('cde', 'You can no longer annotate this revision.')) ?>"
            data-error="<?= h(__d('cde', 'Could not confirm the save. Reload the review.')) ?>"
            data-refresh="<?= h(__d('cde', 'Annotation saved. Reload the review to see the updated list.')) ?>">
            <?= $this->Form->create(null, ['url' => $decide, 'data-review-form' => 'mark']) ?>
            <?= $this->Form->hidden('review_version', $version) ?>
            <?= $this->Form->text('annotation', ['hidden' => true]) ?>
            <?= $this->Form->text('annotation_id', ['hidden' => true]) ?>
            <?= $this->Form->text('annotation_action', ['hidden' => true]) ?>
            <div class="note-heading">
                <span class="note-number" data-next-pin></span>
                <label for="note-text"><?= h(__d('cde', 'New annotation')) ?></label>
                <button type="button" data-move-pin hidden><?= h(__d('cde', 'Move pin')) ?></button>
            </div>
            <div class="note-hint" data-hint role="status"><?= h($hint) ?></div>
            <div class="note-warning" hidden>
                <?= h(__d(
                    'cde',
                    'The annotation will disappear from the document and BCF export. Its history will remain.',
                )) ?>
            </div>
            <?= $this->Form->textarea('comment', [
                'required' => true, 'maxlength' => 4000, 'rows' => 4, 'id' => 'note-text',
                'placeholder' => __d('cde', 'Describe what needs attention…'),
            ]) ?>
            <?php // Register the editable field before its name occurs as a locked FormProtection value. ?>
            <?= $this->Form->hidden('decision', ['value' => 'comment']) ?>
            <p role="alert" hidden></p>
            <div class="note-actions">
                <button type="button" data-cancel><?= h(__d('cde', 'Cancel')) ?></button>
                <?= $this->Form->button(__d('cde', 'Save annotation'), ['disabled' => true]) ?>
            </div>
            <?= $this->Form->end() ?>
        </div>
    <?php endif; ?>
    <p class="note-filter-empty" role="status" hidden><?= h(__d('cde', 'No matching annotations.')) ?></p>
    <div class="note-empty"<?= $threads ? ' hidden' : '' ?>>
        <svg viewBox="0 0 48 48" aria-hidden="true">
            <path d="M26 8H10a3 3 0 0 0-3 3v27a3 3 0 0 0 3 3h26a3 3 0 0 0 3-3v-9M14 16h8m-8 7h8m-8 7h14"/>
            <path d="M43 13c0 6-8 14-8 14s-8-8-8-14a8 8 0 1 1 16 0Z"/><circle cx="35" cy="13" r="2.5"/>
        </svg>
        <strong><?= h(__d('cde', 'No annotations yet')) ?></strong>
        <?php if ($canMark) : ?>
            <p><?= h(__d('cde', 'Start a new annotation, select a point and add your comment.')) ?></p>
        <?php endif; ?>
    </div>
    <div class="note-saved" role="status" hidden>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
        <span data-saved><?= h(__d('cde', 'Annotation saved.')) ?></span>
        <span data-removed hidden><?= h(__d('cde', 'Annotation removed')) ?></span>
    </div>
    <div class="note-list" data-next-number="<?= count($pinNumbers) + 1 ?>">
        <?php foreach ($threads as $note) : ?>
            <?php
            $pinned = $note->anchor !== null;
            $card = $note->resolved ? 'note-card resolved' : 'note-card';
            ?>
            <div class="<?= $card ?>" id="note-<?= (int)$note->id ?>"
                <?= $selected === (string)$note->id ? 'data-focus' : '' ?>>
                <?php if ($pinned) : ?>
                    <button type="button" class="note-item" data-number="<?= $note->pin_number ?>"
                        data-id="<?= (int)$note->id ?>" aria-pressed="false"
                        data-anchor="<?= h(json_encode($note->anchor, JSON_THROW_ON_ERROR)) ?>">
                <?php else : ?>
                    <div class="note-item">
                <?php endif; ?>
                    <span class="note-heading">
                        <?php if ($pinned) : ?>
                            <span class="note-number"><?= $note->pin_number ?></span>
                        <?php endif; ?>
                        <span class="note-author">
                            <strong><?= h($names[$note->actor_id] ?? $note->actor_id) ?></strong>
                            <time datetime="<?= h($note->created->format(DATE_ATOM)) ?>">
                                <?= h($note->created->i18nFormat('dd.MM.yyyy HH:mm')) ?>
                                <?php if ($pinned && $pdf) : ?>
                                    · <?= h(__d('cde', 'Page')) . ' ' . (int)$note->anchor['page'] ?>
                                <?php endif; ?>
                            </time>
                        </span>
                        <?= $this->element('Cde.thread_state', ['resolved' => $note->resolved]) ?>
                    </span>
                    <span class="note-body"><?= h($note->comment) ?></span>
                <?= $pinned ? '</button>' : '</div>' ?>
                <?php if ($pinned && $canMark && $note->actor_id === $this->getCurrentUser()->id) : ?>
                    <button type="button" data-note-actions popovertarget="note-menu"
                        aria-label="<?= h(__d('cde', 'Actions for annotation {0}', $note->pin_number)) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <circle cx="12" cy="5" r="1.3"/><circle cx="12" cy="12" r="1.3"/>
                            <circle cx="12" cy="19" r="1.3"/>
                        </svg>
                    </button>
                <?php endif; ?>
                <?= $this->element('Cde.discussion', compact('note', 'canDiscuss', 'version')) ?>
            </div>
        <?php endforeach; ?>
    </div>
</section>
