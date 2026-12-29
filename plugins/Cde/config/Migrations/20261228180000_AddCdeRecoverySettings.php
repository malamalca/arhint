<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeRecoverySettings extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_spaces')
            ->addColumn('disabled_stages', 'text', ['null' => true])
            ->addColumn('independent_review', 'boolean', ['default' => false])
            ->addColumn('scan_requested', 'boolean', ['default' => false])
            ->update();
        $this->table('cde_entries')
            ->addColumn('read_failed', 'boolean', ['default' => false])
            ->update();
        $this->table('cde_activity_logs')
            ->addIndex(['document_id', 'action'])
            ->update();
    }
}
