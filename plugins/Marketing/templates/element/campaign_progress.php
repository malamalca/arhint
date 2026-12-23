<?php
/**
 * @var int $total
 * @var int $sent
 * @var int $remaining
 */
$other = $total - $sent - $remaining;
?>
<div class="campaign-progress">
    <div class="bar" role="progressbar" aria-label="<?= h(__d('marketing', 'Sending')) ?>"
         aria-valuenow="<?= $total - $remaining ?>" aria-valuemax="<?= max(1, $total) ?>">
        <span class="sent" style="flex: <?= $sent ?>"></span>
        <span class="other" style="flex: <?= $other ?>"></span>
        <span style="flex: <?= $remaining ?>"></span>
    </div>
    <div class="counts">
        <span><?= __d('marketing', 'Sent') ?> <strong><?= $sent ?> / <?= $total ?></strong></span>
        <?php if ($other) : ?>
            <span><?= __d('marketing', 'Unsent or unconfirmed') ?> <strong><?= $other ?></strong></span>
        <?php endif; ?>
        <span><?= __d('marketing', 'Remaining') ?> <strong><?= $remaining ?></strong></span>
    </div>
</div>
