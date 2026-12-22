<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class TravelOrderRecords extends BaseMigration
{
    public function change(): void
    {
        $optional = ['null' => true, 'default' => null];
        $money = $optional + ['precision' => 15, 'scale' => 2];
        $this->table('travel_orders')
            ->addColumn('transport', 'string', $optional)
            ->addColumn('was_issued', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('signed_by_id', 'uuid', $optional)
            ->addColumn('signed_at', 'datetime', $optional)
            ->addColumn('cancellation_reason', 'text', $optional)
            ->addColumn('settlement_basis', 'string', $optional)
            ->addColumn('taxable_total', 'decimal', $money)
            ->addColumn('revision', 'integer', ['default' => 0, 'null' => false])
            ->update();

        $this->table('travel_orders_expenses')
            ->addColumn('category', 'string', $optional)
            ->addColumn('evidence', 'string', $optional)
            ->addColumn('destination', 'string', $optional)
            ->addColumn('breakfast', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('exchange_rate', 'decimal', $optional + ['precision' => 18, 'scale' => 9])
            ->addColumn('rate_date', 'date', $optional)
            ->addColumn('rate_source', 'string', $optional)
            ->addColumn('approved_by_id', 'uuid', $optional)
            ->addColumn('approved_at', 'datetime', $optional)
            ->update();

        // No cascading foreign keys. A record must survive removal of the originating data.
        $this->table('travel_order_history')
            ->addColumn('travel_order_id', 'uuid', ['null' => false])
            ->addColumn('owner_id', 'uuid', ['null' => false])
            ->addColumn('actor_id', 'uuid', $optional)
            ->addColumn('event', 'string', ['null' => false])
            ->addColumn('snapshot', 'text', ['limit' => 16777215, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['owner_id', 'travel_order_id'])
            ->create();
    }
}
