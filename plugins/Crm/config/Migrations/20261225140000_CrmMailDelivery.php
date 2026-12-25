<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CrmMailDelivery extends BaseMigration
{
    public function change(): void
    {
        $this->table('crm_mailboxes', ['id' => false, 'primary_key' => ['mailbox']])
            ->addColumn('mailbox', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('last_uid', 'biginteger', ['null' => false])
            ->create();

        $this->table('adremas')
            ->addColumn('mail_batch', 'integer', ['default' => 1, 'null' => false])
            ->update();

        $this->table('adrema_deliveries')
            ->addColumn('adrema_id', 'uuid', ['null' => false])
            ->addColumn('batch', 'integer', ['null' => false])
            ->addColumn('recipient', 'string', ['limit' => 254, 'null' => false])
            ->addColumn('status', 'string', ['limit' => 12, 'null' => false])
            ->addColumn('modified', 'datetime', ['null' => false])
            ->addIndex(['adrema_id', 'batch', 'recipient'], ['unique' => true])
            ->create();
    }
}
