<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<div class="image-reader" data-media="<?= $this->Url->build($download) ?>"
    data-error="<?= h(__d('cde', 'Cannot display this image. Refresh the list or download the file.')) ?>">
    <span data-notice role="status"><?= h(__d('cde', 'Loading preview…')) ?></span>
    <canvas hidden role="img" aria-label="<?= h($filename) ?>"></canvas>
</div>
<?= $this->Html->script('Cde.media', ['defer' => true, 'timestamp' => 'force']) ?>
