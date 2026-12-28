<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$stem = pathinfo($path, PATHINFO_FILENAME);
$number = $meta['document_no'];
$title = $meta['title'];
if (($title === '' || $title === $stem) && $number === mb_substr($stem, 0, 100)) {
    $number = $stem;
    $title = '';
}
$format = strtoupper(pathinfo($path, PATHINFO_EXTENSION));
$file = in_array($stem, [$number, $title], true) ? $format : basename($path);
?>
<a href="<?= $this->Url->build($target) ?>" title="<?= h($path) ?>">
    <strong><?= h($number) ?></strong><?= $title === '' ? '' : h(' · ' . $title) ?>
</a>
<small>
    <?= h(implode(' · ', array_filter($attributes))) ?>
    <?php if (isset($previewUrl)) : ?>
        · <?= $this->Html->link(trim(__d('cde', 'Open') . ' ' . $file), $previewUrl, ['title' => $path]) ?>
    <?php elseif ($file !== '') : ?>
        · <?= h($file) ?>
    <?php endif; ?>
    <?php if (isset($documentUrl)) : ?>
        · <?= $this->Html->link(__d('cde', 'Document details'), $documentUrl) ?>
    <?php endif; ?>
</small>
