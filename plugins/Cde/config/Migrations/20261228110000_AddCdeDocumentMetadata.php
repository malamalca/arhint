<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeDocumentMetadata extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_documents')
            ->addColumn('document_no', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('document_type', 'string', ['limit' => 32, 'null' => true])
            ->addColumn('location', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('responsible_id', 'uuid', ['null' => true])
            ->addColumn('source_document_id', 'uuid', ['null' => true])
            ->addColumn('reference_revision_id', 'uuid', ['null' => true])
            ->addColumn('release_path', 'text', ['null' => true])
            ->addColumn('edit_version', 'integer', ['default' => 0])
            ->addIndex(['project_id', 'stage', 'document_no'])
            ->addIndex(['source_document_id'])
            ->addIndex(['reference_revision_id'])
            ->update();

        $this->table('cde_revisions')
            ->addColumn('document_metadata', 'text', ['null' => true])
            ->update();
    }
}
