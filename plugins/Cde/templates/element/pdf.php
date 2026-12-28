<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<section class="pdf-reader" data-pdf="<?= h($this->Url->build($download, ['escape' => false])) ?>"
    data-module="<?= h($this->Url->webroot('js/vendor/pdfjs/pdf.min.mjs')) ?>"
    data-worker="<?= h($this->Url->webroot('js/vendor/pdfjs/pdf.worker.min.mjs')) ?>"
    data-error="<?= h(__d('cde', 'Cannot display this PDF. Refresh the list or download the file.')) ?>">
    <div class="pdf-tools">
        <button type="button" disabled data-prev aria-label="<?= h(__d('cde', 'Previous page')) ?>">‹</button>
        <input type="number" disabled data-page value="1" min="1" aria-label="<?= h(__d('cde', 'Page')) ?>">
        <span>/ <span data-pages>–</span></span>
        <button type="button" disabled data-next aria-label="<?= h(__d('cde', 'Next page')) ?>">›</button>
        <button type="button" disabled data-out aria-label="<?= h(__d('cde', 'Zoom out')) ?>">−</button>
        <button type="button" disabled data-fit><?= h(__d('cde', 'Fit width')) ?></button>
        <button type="button" disabled data-in aria-label="<?= h(__d('cde', 'Zoom in')) ?>">+</button>
        <output data-scale></output>
    </div>
    <div class="pdf-window" tabindex="0">
        <p data-notice role="status"><?= h(__d('cde', 'Loading PDF…')) ?></p>
        <canvas hidden></canvas>
    </div>
</section>
<?= $this->Html->script('Cde.pdf', ['defer' => true, 'timestamp' => 'force']) ?>
