<?php
declare(strict_types=1);

use Cde\Lib\Workflow;

/** @var \App\View\AppView $this */
$unshared = array_any($events, fn($event) => $event->action === 'unshared');
?>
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
