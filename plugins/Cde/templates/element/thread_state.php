<?php
declare(strict_types=1);

?>
<span class="thread-state <?= $resolved ? 'resolved' : 'open' ?>">
    <svg viewBox="0 0 24 24" aria-hidden="true">
        <circle cx="12" cy="12" r="9"/>
        <path d="<?= $resolved ? 'M8 12l3 3 5-6' : 'M12 7v5l3 2' ?>"/>
    </svg>
    <?= h($resolved ? __d('cde', 'Resolved') : __dx('cde', 'annotation', 'Open')) ?>
</span>
