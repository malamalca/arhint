<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateCdeRegister extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_spaces', ['id' => false, 'primary_key' => ['project_id']])
            ->addColumn('project_id', 'uuid')
            ->addColumn('folder', 'string', ['limit' => 255])
            ->addColumn('stages', 'text')
            ->addColumn('location_key', 'string', ['limit' => 64])
            ->addColumn('generation', 'integer', ['default' => 0])
            ->addColumn('scanned', 'datetime', ['null' => true])
            ->addIndex(['location_key'], ['unique' => true])
            ->create();

        $this->table('cde_entries', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid')
            ->addColumn('project_id', 'uuid')
            ->addColumn('path', 'text')
            ->addColumn('stage', 'string', ['limit' => 24])
            ->addColumn('path_key', 'string', ['limit' => 64])
            ->addColumn('is_folder', 'boolean')
            ->addColumn('size', 'biginteger')
            ->addColumn('mtime', 'biginteger')
            ->addColumn('observed', 'biginteger')
            ->addColumn('ready', 'boolean')
            ->addIndex(['project_id', 'path_key'], ['unique' => true])
            ->create();
    }
}
