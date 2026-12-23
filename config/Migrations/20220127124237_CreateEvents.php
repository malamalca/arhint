<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateEvents extends BaseMigration
{
    /**
     * Up Method.
     *
     * @return void
     */
    public function up(): void
    {
        // Calendar was a plugin before (calendar_phinxlog); existing databases already have the table.
        if ($this->hasTable('events')) {
            return;
        }

        $table = $this->table('events', ['id' => false, 'primary_key' => ['id']])
        ->addColumn('id', 'uuid', [
            'default' => null,
            'limit' => null,
            'null' => false,
        ])
        ->addColumn('calendar_id', 'uuid', [
            'default' => null,
            'limit' => null,
            'null' => true,
        ])
        ->addColumn('folder_id', 'uuid', [
            'default' => null,
            'limit' => null,
            'null' => true,
        ])
        ->addColumn('title', 'string', [
            'default' => null,
            'limit' => 200,
            'null' => true,
        ])
        ->addColumn('location', 'string', [
            'default' => null,
            'limit' => 200,
            'null' => true,
        ])
        ->addColumn('body', 'text', [
            'default' => null,
            'limit' => null,
            'null' => true,
        ])
        ->addColumn('all_day', 'boolean', [
            'default' => false,
            'limit' => null,
            'null' => false,
        ])
        ->addColumn('dat_start', 'datetime', [
            'default' => null,
            'limit' => null,
            'null' => true,
        ])
        ->addColumn('dat_end', 'datetime', [
            'default' => null,
            'limit' => null,
            'null' => true,
        ])
        ->addColumn('reminder', 'integer', [
            'default' => null,
            'limit' => null,
            'null' => true,
        ])
        ->addColumn('created', 'datetime', [
            'default' => null,
            'limit' => null,
            'null' => true,
        ])
        ->addColumn('modified', 'datetime', [
            'default' => null,
            'limit' => null,
            'null' => true,
        ]);
        $table->create();
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        // up() may have adopted the plugin's table. A rollback must preserve its data.
    }
}
