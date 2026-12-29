<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<p class="message error" data-offline hidden>
    <?= h(__d('cde', 'Offline. Current authorization cannot be verified.')) ?>
</p>
<p data-result><?= h(__d('cde', 'Checked online at {0}', date('d.m.Y H:i:s'))) ?> ·
    <?= $this->Html->link(__d('cde', 'Refresh'), $this->getRequest()->getRequestTarget()) ?></p>
