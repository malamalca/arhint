<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddTypeToAuthorityCases extends BaseMigration
{
    /**
     * Kind of the procedure a case belongs to; the existing cases collect conditions and opinions.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('projects_authority_cases')
            ->addColumn('type', 'string', ['limit' => 20, 'null' => false, 'default' => 'opinion'])
            ->update();
    }
}
