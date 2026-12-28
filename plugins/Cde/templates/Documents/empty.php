<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<p><?= h(__d('cde', 'No active CDE projects are available to you.')) ?></p>
<?= $this->Html->link(__d('projects', 'Projects'), [
    'plugin' => 'Projects', 'controller' => 'Projects', 'action' => 'index',
]) ?>
