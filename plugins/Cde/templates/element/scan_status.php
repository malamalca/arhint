<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<p class="scan-status"><?= h($space->scanned
    ? __d('cde', 'Last export scan · {0}', $space->scanned->i18nFormat('dd MMM yyyy HH:mm'))
    : __d('cde', 'Waiting for first export scan')) ?></p>
