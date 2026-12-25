<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddInvoiceHistory extends BaseMigration
{
    public function change(): void
    {
        $this->table('invoice_history')
            ->addColumn('invoice_id', 'uuid')
            ->addColumn('owner_id', 'uuid')
            ->addColumn('actor_id', 'uuid', ['null' => true])
            ->addColumn('event', 'string', ['limit' => 40])
            ->addColumn('created', 'datetime')
            ->addColumn('snapshot', 'text', ['limit' => 16777215])
            ->addIndex(['owner_id', 'invoice_id'])
            ->create();
    }
}
