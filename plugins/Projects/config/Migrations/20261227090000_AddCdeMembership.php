<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeMembership extends BaseMigration
{
    public function change(): void
    {
        $this->table('projects_users')
            ->addColumn('cde_role', 'string', ['limit' => 24, 'null' => true])
            ->addColumn('cde_discipline', 'string', ['limit' => 24, 'null' => true])
            ->addColumn('cde_stages', 'text', ['null' => true])
            ->update();
    }
}
