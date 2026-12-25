<?php
$this->set('title', __d('crm', 'Delete'));
$labels = [
    'contacts' => __d('crm', 'Employees'),
    'contacts_logs' => __d('crm', 'Contact logs'),
    'adremas_contacts' => __d('crm', 'Mailing lists'),
    'documents_clients' => __('Documents'),
    'invoices' => __('Invoices'),
    'documents' => __('Documents'),
    'partners' => __('Partners'),
    'payroll_employees' => __('Employees'),
    'projects_authority_cases' => __('Projects'),
    'users' => __('Users'),
];
?>
<h4><?= h($contact->title) ?></h4>
<?php if ($dependencies) : ?>
    <p><?= __d('crm', 'This contact is still in use and cannot be deleted.') ?></p>
    <ul>
        <?php foreach ($dependencies as $table) : ?>
            <li><?= h($labels[$table] ?? $table) ?></li>
        <?php endforeach; ?>
    </ul>
<?php else : ?>
    <p><?= __d('crm', 'Are you sure you want to delete this contact?') ?></p>
    <?= $this->Form->postLink(__d('crm', 'Delete'), ['action' => 'delete', $contact->id], ['class' => 'btn red']) ?>
<?php endif; ?>
<?= $this->Html->link(__('Back'), ['action' => 'view', $contact->id]) ?>
