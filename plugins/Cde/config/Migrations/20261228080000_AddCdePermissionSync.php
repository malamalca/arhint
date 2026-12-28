<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdePermissionSync extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_spaces')
            ->addColumn('smb_sync', 'boolean', ['default' => false])
            ->addColumn('smb_report', 'text', ['null' => true])
            ->update();
    }
}
