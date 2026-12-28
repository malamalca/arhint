<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use Cde\Lib\StorageException;
use Cde\Lib\Workflow;

class DocumentsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_documents');
        $this->setDisplayField('title');
        $this->hasMany('Revisions', ['className' => 'Cde.Revisions', 'foreignKey' => 'document_id']);
    }

    /**
     * Keep the original release name after an SMB move, including pre-migration submissions.
     * The path has already been checked on File Station by the caller.
     */
    public function saveMetadata(EntityInterface $doc, array $metadata, string $path): void
    {
        if ($path !== $doc->path) {
            $key = hash('sha256', $doc->stage . '/' . $path);
            if ($this->exists(['project_id' => $doc->project_id, 'path_key' => $key])) {
                throw new StorageException(__d('cde', 'This file already has a document ID.'));
            }
            $metadata['path'] = $path;
            $metadata['path_key'] = $key;
            if ($doc->latest) {
                $metadata['release_path'] = Workflow::destination($doc);
            }
        }
        $metadata['edit_version'] = $doc->edit_version + 1;
        $updated = $this->updateAll($metadata, [
            'id' => $doc->id, 'project_id' => $doc->project_id, 'edit_version' => $doc->edit_version,
            'latest' => $doc->latest,
        ]);
        if (!$updated) {
            throw new StorageException(__d('cde', 'Document changed. Reload and try again.'));
        }
    }
}
