<?php
/**
 * Confirmation of the unsubscribe.
 *
 * @var \App\View\AppView $this
 * @var bool $test
 * @var bool $done
 * @var string $email Empty if the message is no longer in the database.
 */
?>
<?php if ($test) : ?>
    <h1><?= __d('marketing', 'Unsubscribe') ?></h1>
    <p><?= __d('marketing', 'This is the link of a test e-mail. Nobody has been unsubscribed.') ?></p>
<?php elseif ($done) : ?>
    <h1><?= __d('marketing', 'You have unsubscribed') ?></h1>
    <?php if ($email !== '') : ?>
        <p><?= __d('marketing', '{0} will receive no more e-mails of this kind.', '<b>' . h($email) . '</b>') ?></p>
    <?php endif; ?>
<?php else : ?>
    <h1><?= __d('marketing', 'Unsubscribe') ?></h1>
    <p><?= __d('marketing', 'Do you want to stop receiving these e-mails at {0}?', '<b>' . h($email) . '</b>') ?></p>
    <?= $this->Form->create(null) ?>
    <?= $this->Form->button(__d('marketing', 'Unsubscribe')) ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
