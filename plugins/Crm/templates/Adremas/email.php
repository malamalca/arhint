<?php
$this->set('title', h($adrema->title));
$labels = [
    'sent' => __d('crm', 'Sent'),
    'failed' => __d('crm', 'Failed'),
    'sending' => __d('crm', 'In progress or unconfirmed. Verify delivery before resending.'),
];
?>
<h2><?= h($adrema->title) ?></h2>
<?= $this->Html->link(__d('crm', 'Back to mailing'), ['action' => 'view', $adrema->id]) ?>
<?php if ($simulate) : ?>
    <p><?= __d('crm', 'Debug mode. No email will be sent.') ?></p>
<?php endif; ?>
<?php foreach ($errors as $error) : ?>
    <p class="error"><?= h($error) ?></p>
<?php endforeach; ?>
<?php if (!$errors) : ?>
    <h3><?= h($adrema->user_data['subject'] ?? $adrema->kind_type) ?></h3>
    <p><?= nl2br(h($adrema->user_data['body'] ?? '')) ?></p>
    <?php $formFile = $adrema->formFile($adrema->kind_type === 'dopis' ? 'atch' : 'xls'); ?>
    <?php foreach (array_filter([...$adrema->attachments, $formFile]) as $file) : ?>
        <div><?= h($file->filename) ?></div>
    <?php endforeach; ?>
    <table class="striped">
        <thead><tr>
            <th><?= __d('crm', 'Contact') ?></th>
            <th><?= __d('crm', 'Email') ?></th>
            <th><?= __d('crm', 'Status') ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($addresses as $address) : ?>
            <?php $email = strtolower(trim($address->contacts_email->email)); ?>
            <tr>
                <td><?= h($address->contact->title) ?></td>
                <td><?= h($email) ?></td>
                <td><?= h($labels[$statuses[$email] ?? ''] ?? __d('crm', 'Pending')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= $this->Form->create(null, ['type' => 'post']) ?>
    <?= $this->Form->hidden('preview', ['value' => $preview]) ?>
    <?= $this->Form->hidden('action', ['value' => $complete ? 'restart' : 'send']) ?>
    <?php if ($complete && !$simulate) : ?>
        <?= $this->Form->button(__d('crm', 'Prepare a new mailing to everyone')) ?>
    <?php elseif (!$complete) : ?>
        <?= $this->Form->button($simulate ? __d('crm', 'Simulate delivery') : __d('crm', 'Send to unsent recipients')) ?>
    <?php endif; ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
