<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$path = ['action' => 'discuss', $id, $revision->id, $note->id];
$change = $note->resolved ? 'reopen' : 'resolve';
$changeLabel = $note->resolved ? __d('cde', 'Reopen') : __d('cde', 'Mark as resolved');
?>
<div class="discussion">
    <?= $this->element('Cde.replies', ['replies' => $note->replies]) ?>
    <?php if ($note->status_event) : ?>
        <div class="thread-author">
            <?= h($note->resolved ? __d('cde', 'Annotation resolved') : __d('cde', 'Annotation reopened')) ?> ·
            <?= h($names[$note->status_event->actor_id] ?? $note->status_event->actor_id) ?>
            · <?= h($note->status_event->created->i18nFormat('dd.MM.yyyy HH:mm')) ?>
        </div>
    <?php endif; ?>
    <?php if ($canDiscuss) : ?>
        <div class="thread-actions">
            <details class="reply">
                <summary>
                    <svg aria-hidden="true" viewBox="0 0 24 24">
                        <path d="M10 5 3 12l7 7v-4c5 0 8 0 11 4 0-8-4-10-11-10Z"/>
                    </svg>
                    <?= h(__d('cde', 'Reply')) ?>
                </summary>
                <?= $this->Form->create(null, ['url' => [...$path, 'reply']]) ?>
                <?= $this->Form->hidden('review_version', $version) ?>
                <?= $this->Form->textarea('comment', [
                    'aria-label' => __d('cde', 'Reply to annotation'), 'rows' => 3,
                    'required' => true, 'maxlength' => 4000,
                ]) ?>
                <div class="note-actions">
                    <button type="button" data-cancel-reply><?= h(__d('cde', 'Cancel reply')) ?></button>
                    <?= $this->Form->button(__d('cde', 'Save reply')) ?>
                </div>
                <?= $this->Form->end() ?>
            </details>
            <?= $this->Form->postButton($changeLabel, [...$path, $change], [
                'data' => ['review_version' => $revision->review_version],
            ]) ?>
        </div>
    <?php endif; ?>
</div>
