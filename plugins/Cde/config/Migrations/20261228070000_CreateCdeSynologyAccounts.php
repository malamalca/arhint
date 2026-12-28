<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateCdeSynologyAccounts extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_synology_accounts', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid')
            ->addColumn('server_key', 'string', ['limit' => 64])
            ->addColumn('company_id', 'uuid')
            ->addColumn('user_id', 'uuid')
            ->addColumn('username', 'string', ['limit' => 64])
            ->addColumn('username_key', 'string', ['limit' => 64])
            ->addIndex(['server_key', 'user_id'], ['unique' => true])
            ->addIndex(['server_key', 'username_key'], ['unique' => true])
            ->create();

        $this->table('cde_smb_assignments', ['id' => false, 'primary_key' => ['account_id', 'project_id']])
            ->addColumn('account_id', 'uuid')
            ->addColumn('project_id', 'uuid')
            ->addColumn('membership_id', 'uuid', ['null' => true])
            ->addIndex(['project_id'])
            ->addForeignKey('account_id', 'cde_synology_accounts', 'id', ['delete' => 'CASCADE'])
            ->create();
    }
}
