<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeIssueAndActivity extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_revisions')
            ->addColumn('purpose_code', 'string', ['limit' => 32, 'null' => true])
            ->addColumn('suitability', 'string', ['limit' => 32, 'null' => true])
            ->update();

        $this->table('cde_activity_logs')
            ->addColumn('project_id', 'uuid')
            ->addColumn('stage', 'string', ['limit' => 24])
            ->addColumn('actor_id', 'uuid')
            ->addColumn('action', 'string', ['limit' => 32])
            ->addColumn('document_id', 'uuid', ['null' => true])
            ->addColumn('revision_id', 'uuid', ['null' => true])
            ->addColumn('path', 'text')
            ->addColumn('created', 'datetime')
            ->addIndex(['project_id', 'stage', 'id'])
            ->addIndex(['revision_id'])
            ->create();

        $this->table('cde_notifications')
            ->addColumn('activity_id', 'integer')
            ->addColumn('user_id', 'uuid')
            ->addColumn('status', 'string', ['limit' => 16, 'default' => 'pending'])
            ->addColumn('attempts', 'integer', ['default' => 0])
            ->addColumn('available', 'datetime')
            ->addColumn('sent', 'datetime', ['null' => true])
            ->addIndex(['activity_id', 'user_id'], ['unique' => true])
            ->addIndex(['user_id', 'id'])
            ->addIndex(['status', 'available'])
            ->addForeignKey('activity_id', 'cde_activity_logs', 'id')
            ->create();
    }
}
