<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeSubmissions extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_entries')
            ->addColumn('checksum', 'string', ['limit' => 64, 'null' => true])
            ->update();

        $this->table('cde_documents', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid')
            ->addColumn('project_id', 'uuid')
            ->addColumn('stage', 'string', ['limit' => 24])
            ->addColumn('path', 'text')
            ->addColumn('path_key', 'string', ['limit' => 64])
            ->addColumn('target_key', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('latest', 'integer', ['default' => 0])
            ->addColumn('shared', 'integer', ['default' => 0])
            ->addColumn('published', 'integer', ['default' => 0])
            ->addIndex(['project_id', 'path_key'], ['unique' => true])
            ->addIndex(['project_id', 'target_key'], ['unique' => true])
            ->create();

        $this->table('cde_revisions', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid')
            ->addColumn('document_id', 'uuid')
            ->addColumn('number', 'integer')
            ->addColumn('storage_path', 'text')
            ->addColumn('size', 'biginteger')
            ->addColumn('mtime', 'biginteger')
            ->addColumn('checksum', 'string', ['limit' => 64])
            ->addColumn('author_id', 'uuid')
            ->addColumn('created', 'datetime')
            ->addColumn('purpose', 'string', ['limit' => 255])
            ->addColumn('shared_by', 'uuid', ['null' => true])
            ->addColumn('shared_at', 'datetime', ['null' => true])
            ->addColumn('published_by', 'uuid', ['null' => true])
            ->addColumn('published_at', 'datetime', ['null' => true])
            ->addIndex(['document_id', 'number'], ['unique' => true])
            ->addForeignKey('document_id', 'cde_documents', 'id')
            ->create();
    }
}
