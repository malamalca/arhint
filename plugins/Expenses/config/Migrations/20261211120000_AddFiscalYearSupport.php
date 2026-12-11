<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Fiscal year support: kind of booking order (e.g. opening) and a per-company
 * date until which the ledger is locked.
 */
class AddFiscalYearSupport extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('booking_orders')
            ->addColumn('kind', 'string', [
                'default' => null,
                'limit' => 20,
                'null' => true,
                'after' => 'status',
                'comment' => 'null for regular orders, "opening" for the opening order of a year',
            ])
            ->addIndex(['owner_id', 'kind', 'date_created'])
            ->update();

        $this->table('booking_locks', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', [
                'default' => null,
                'null' => false,
            ])
            ->addColumn('owner_id', 'uuid', [
                'default' => null,
                'null' => false,
            ])
            ->addColumn('locked_until', 'date', [
                'default' => null,
                'null' => true,
                'comment' => 'Booking orders dated on or before this day cannot be changed',
            ])
            ->addColumn('user_id', 'uuid', [
                'default' => null,
                'null' => true,
                'comment' => 'User who last changed the lock',
            ])
            ->addColumn('created', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->addColumn('modified', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->addIndex(['owner_id'], ['unique' => true])
            ->create();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->table('booking_locks')->drop()->save();
        $this->table('booking_orders')
            ->removeIndex(['owner_id', 'kind', 'date_created'])
            ->removeColumn('kind')
            ->update();
    }
}
