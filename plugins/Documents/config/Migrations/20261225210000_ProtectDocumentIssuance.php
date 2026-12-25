<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class ProtectDocumentIssuance extends BaseMigration
{
    public function change(): void
    {
        foreach (['documents', 'invoices', 'travel_orders'] as $name) {
            // Historical records may have been renumbered. Do not rewrite or guess their allocation period.
            $this->table($name)
                ->addColumn('allocation_year', 'integer', ['null' => true])
                ->addIndex(['counter_id', 'allocation_year', 'counter'], ['unique' => true])
                ->addForeignKey('counter_id', 'documents_counters', 'id', ['delete' => 'RESTRICT'])
                ->update();
        }
        $this->table('invoices')
            ->addColumn('prepaid', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => true])
            ->update();
        $this->table('documents_mail_imports', ['id' => false, 'primary_key' => ['message_key']])
            ->addColumn('message_key', 'char', ['limit' => 64])
            ->addColumn('document_id', 'uuid', ['null' => true])
            ->addColumn('attempts', 'integer', ['default' => 0])
            ->addColumn('retry_after', 'datetime', ['null' => true])
            ->create();
    }
}
