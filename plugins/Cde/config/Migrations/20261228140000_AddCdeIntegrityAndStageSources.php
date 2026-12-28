<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeIntegrityAndStageSources extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_spaces')
            ->addColumn('integrity_report', 'text', ['null' => true, 'limit' => 16777215])
            ->update();
        $this->table('cde_documents')
            ->addColumn('origin_revision_id', 'uuid', ['null' => true])
            ->addIndex(['origin_revision_id'])
            ->update();
        $this->table('cde_stage_links')
            ->addColumn('project_id', 'uuid')
            ->addColumn('stage', 'string', ['limit' => 24])
            ->addColumn('revision_id', 'uuid')
            ->addColumn('actor_id', 'uuid')
            ->addColumn('created', 'datetime')
            ->addIndex(['project_id', 'stage', 'revision_id'], ['unique' => true])
            ->addForeignKey('revision_id', 'cde_revisions', 'id')
            ->create();
    }
}
