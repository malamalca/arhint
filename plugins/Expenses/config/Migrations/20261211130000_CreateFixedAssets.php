<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Fixed assets register (register osnovnih sredstev) for straight-line depreciation.
 */
class CreateFixedAssets extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('fixed_assets', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('owner_id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('no', 'string', [
                'default' => null,
                'limit' => 50,
                'null' => true,
                'comment' => 'Inventory number',
            ])
            ->addColumn('title', 'string', ['default' => null, 'limit' => 255, 'null' => false])
            ->addColumn('account_id', 'integer', [
                'default' => null,
                'null' => false,
                'comment' => 'Asset account (0xx)',
            ])
            ->addColumn('correction_account_id', 'integer', [
                'default' => null,
                'null' => false,
                'comment' => 'Accumulated depreciation account (009, 03x, 05x)',
            ])
            ->addColumn('expense_account_id', 'integer', [
                'default' => null,
                'null' => false,
                'comment' => 'Depreciation expense account (43x)',
            ])
            ->addColumn('date_acquired', 'date', ['default' => null, 'null' => true])
            ->addColumn('date_in_use', 'date', [
                'default' => null,
                'null' => false,
                'comment' => 'Depreciation starts on the first day of the next month',
            ])
            ->addColumn('date_disposed', 'date', ['default' => null, 'null' => true])
            ->addColumn('cost', 'decimal', ['default' => 0, 'precision' => 15, 'scale' => 2, 'null' => false])
            ->addColumn('rate', 'decimal', [
                'default' => 0,
                'precision' => 6,
                'scale' => 2,
                'null' => false,
                'comment' => 'Annual depreciation rate in %',
            ])
            ->addColumn('opening_depreciation', 'decimal', [
                'default' => 0,
                'precision' => 15,
                'scale' => 2,
                'null' => false,
                'comment' => 'Depreciation booked before the asset was entered here',
            ])
            ->addColumn('descript', 'text', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['owner_id', 'date_in_use'])
            ->create();
    }
}
