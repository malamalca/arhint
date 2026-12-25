<?php
declare(strict_types=1);

use Migrations\BaseMigration;
use Migrations\Db\Adapter\MysqlAdapter;

class AddContactCardDav extends BaseMigration
{
    /**
     * Legacy contacts keep their existing ID as both URI and UID.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('contacts')
            ->addColumn('dav_uri', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('dav_uid', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('dav_extra', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true])
            ->addIndex(['owner_id', 'dav_uri'], ['unique' => true])
            ->addIndex(['owner_id', 'dav_uid'], ['unique' => true])
            ->update();

        $this->table('carddav_books', ['id' => false, 'primary_key' => ['owner_id']])
            ->addColumn('owner_id', 'uuid', ['null' => false])
            ->addColumn('revision', 'biginteger', ['null' => false])
            ->create();

        $this->table('carddav_changes', ['id' => false, 'primary_key' => ['owner_id', 'revision']])
            ->addColumn('owner_id', 'uuid', ['null' => false])
            ->addColumn('revision', 'biginteger', ['null' => false])
            ->addColumn('uri', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('operation', 'string', ['limit' => 8, 'null' => false])
            ->create();
    }
}
