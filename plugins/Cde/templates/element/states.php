<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\Issue;

/** @var \App\View\AppView $this */
// A single snapshot can be both shared and published. Give it one review link.
$flags = $reviews = [];
foreach (DocumentCatalog::labels() as $key => $label) {
    if (!array_key_exists($key, $versions)) {
        continue;
    }
    $version = $versions[$key];
    if (!$version) {
        $flags[$key] = $label;
    } elseif ($version->id !== ($skip ?? null)) {
        $reviews[$version->id]['revision'] = $version;
        $reviews[$version->id]['states'][$key] = $label;
    }
}
if (!empty($menu)) {
    foreach ($reviews as $review) {
        $version = $review['revision'];
        $open = __d('cde', 'Review {0}', sprintf('R%02d', $version->number));
        echo $this->Html->link($open . ' · ' . implode(', ', $review['states']), [
            'action' => 'review', $id, $version->id,
        ]);
    }

    return;
}
?>
<div class="revision-states">
    <?php foreach ($flags as $key => $label) : ?>
        <span class="tag <?= h($key) ?>"><?= h($label) ?></span>
    <?php endforeach; ?>
    <?php foreach ($reviews as $review) : ?>
        <?php
        $version = $review['revision'];
        $number = sprintf('R%02d', $version->number);
        $description = __d('cde', 'Review {0}', $number) . ' · ' . implode(', ', $review['states']);
        $count = $noteCounts[$version->id] ?? 0;
        if ($count) {
            $description .= ' · ' . __d('cde', 'Open annotations') . ' ' . $count;
        }
        ?>
        <a href="<?= $this->Url->build(['action' => 'review', $id, $version->id]) ?>"
            aria-label="<?= h($description) ?>" title="<?= h(Issue::usage($version)) ?>">
            <span class="open-label revision">
                <svg aria-hidden="true"><use href="#review"/></svg>
                <?= h($number) ?>
            </span>
            <?php foreach ($review['states'] as $key => $label) : ?>
                <span class="tag <?= h($key) ?>"><?= h($label) ?></span>
            <?php endforeach; ?>
            <?php if ($count) : ?>
                <span class="note-count" title="<?= h(__d('cde', 'Open annotations')) ?>">
                    <svg aria-hidden="true" viewBox="0 0 24 24">
                        <path d="M5 4h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-9l-6 4v-4a2 2 0 0 1-1-2V6a2 2 0 0 1 2-2Z"/>
                    </svg>
                    <?= $count ?>
                </span>
            <?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>
