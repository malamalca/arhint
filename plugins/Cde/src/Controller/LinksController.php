<?php
declare(strict_types=1);

namespace Cde\Controller;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use Cake\Http\Response;
use Cake\Validation\Validation;
use Cde\Lib\FileStation;
use Cde\Lib\Journal;
use Cde\Lib\Location;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Cde\Lib\Workflow;
use Cde\Model\Table\DocumentsTable;
use Laminas\Diactoros\Stream;

class LinksController extends AppController
{
    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['download']);
    }

    /**
     * The link grants access only to the snapshot currently designated as Shared.
     */
    public function download(string $documentId = '', string $token = ''): Response
    {
        $this->request->allowMethod(['get']);
        $this->Authorization->skipAuthorization();
        $response = $this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Referrer-Policy', 'no-referrer');
        $missing = $response->withStatus(404);
        if (!Validation::uuid($documentId) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return $missing;
        }
        $revision = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])->where([
            'Documents.id' => $documentId, 'Revisions.number = Documents.shared',
            'Documents.public_link_nonce IS NOT' => null, 'Revisions.shared_at IS NOT' => null,
        ])->first();
        if (!$revision || !hash_equals((string)DocumentsTable::publicToken($revision->document), $token)) {
            return $missing;
        }
        $doc = $revision->document;
        $space = $this->fetchTable('Cde.Spaces')->find()->contain(['Projects'])
            ->where(['Spaces.project_id' => $doc->project_id, 'Projects.active' => true])->first();
        if (!$space) {
            return $missing;
        }
        try {
            $stage = StageLayout::read($space->stages)[$doc->stage] ?? null;
            if (!$stage || !StageLayout::active($stage) || !StageLayout::allows($stage, $doc->path, false)) {
                return $missing;
            }
            $root = (new Location($space->project->owner_id))->project($space);
            $stream = (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->content($revision));
        } catch (StorageException) {
            return $response->withStatus(503);
        }
        (new Journal())->log(
            $doc->project_id,
            $doc->stage,
            Journal::ANONYMOUS,
            'public_download',
            Workflow::destination($doc),
            $doc->id,
            $revision->id,
        );

        return $response->withBody(new Stream($stream))
            ->withDownload(basename($revision->storage_path))
            ->withType('application/octet-stream')
            ->withLength($revision->size);
    }
}
