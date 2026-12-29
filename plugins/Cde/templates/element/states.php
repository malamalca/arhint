<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\Issue;

/** @var \App\View\AppView $this */
?>
<div class="revision-states">
    <?php foreach (DocumentCatalog::labels() as $key => $label) : ?>
        <?php if (!array_key_exists($key, $versions)) {
            continue;
        } ?>
        <?php $version = $versions[$key]; ?>
        <?php if ($version) : ?>
            <?= $this->Html->link($label . sprintf(' R%02d', $version->number), [
                'action' => 'review', $id, $version->id,
            ], ['class' => 'tag ' . $key, 'title' => Issue::usage($version)]) ?>
        <?php else : ?>
            <span class="tag <?= h($key) ?>"><?= h($label) ?></span>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
