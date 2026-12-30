<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Table;
use Cake\Utility\Security;
use Cde\Lib\Journal;
use Cde\Lib\StorageException;
use Cde\Lib\Workflow;

class DocumentsTable extends Table
{
    use LocatorAwareTrait;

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
     * Sign the document independently of the current revision. A fresh nonce invalidates older links.
     */
    public static function publicToken(EntityInterface $doc): ?string
    {
        if (!$doc->shared || !$doc->public_link_nonce) {
            return null;
        }

        return hash_hmac('sha256', 'cde/shared/' . $doc->id . '/' . $doc->public_link_nonce, Security::getSalt());
    }

    /**
     * Only change the link for the shared revision the manager saw.
     */
    public function changePublicLink(EntityInterface $revision, bool $create, string $actor): bool
    {
        $doc = $revision->document;
        $guard = ['id' => $doc->id, 'shared' => $revision->number];
        if ($create) {
            $guard['public_link_nonce IS'] = null;
        } elseif ($doc->public_link_nonce) {
            $guard['public_link_nonce'] = $doc->public_link_nonce;
        } else {
            return false;
        }

        return $this->getConnection()->transactional(function () use ($guard, $doc, $revision, $create, $actor) {
            if (!$this->updateAll(['public_link_nonce' => $create ? bin2hex(random_bytes(16)) : null], $guard)) {
                return false;
            }
            (new Journal())->log(
                $doc->project_id,
                $doc->stage,
                $actor,
                $create ? 'link_created' : 'link_revoked',
                Workflow::destination($doc),
                $doc->id,
                $revision->id,
            );

            return true;
        });
    }

    /**
     * Keep the original release name after an SMB move, including pre-migration submissions.
     * The path has already been checked on File Station by the caller.
     */
    public function saveMetadata(EntityInterface $doc, array $metadata, string $path): void
    {
        if ($path !== $doc->path) {
            $key = hash('sha256', $doc->stage . '/' . $path);
            $occupied = $this->find()->where(['project_id' => $doc->project_id, 'path_key' => $key])->first();
            if ($occupied) {
                // Only discard an untouched scanner placeholder in the caller's relink transaction.
                $guard = ['id' => $occupied->id, 'path_key' => $key, 'latest' => 0, 'edit_version' => 0];
                if (
                    !$this->getConnection()->inTransaction() || $occupied->origin_revision_id ||
                    !$this->fetchTable('Cde.ActivityLogs')->exists([
                        'document_id' => $occupied->id, 'actor_id' => Journal::SCANNER, 'action' => 'registered',
                    ]) ||
                    $this->exists(['source_document_id' => $occupied->id]) ||
                    !$this->deleteAll($guard)
                ) {
                    throw new StorageException(__d('cde', 'This file already has a document ID.'));
                }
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
