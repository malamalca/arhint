<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<?php if ($pdf || $ifc || $image) : ?>
    <p><?= $this->Html->link(__d('cde', 'Download file'), $download) ?></p>
<?php else : ?>
    <p class="message">
        <?= h(__d('cde', 'Preview is not available for this file type.')) ?>
        <?= $this->Html->link(__d('cde', 'Download file'), $download, ['class' => 'btn', 'role' => 'button']) ?>
    </p>
<?php endif; ?>
