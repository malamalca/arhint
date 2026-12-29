<?php
declare(strict_types=1);

namespace Cde\Controller;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Cake\Datasource\EntityInterface;
use Cake\Http\Response;
use Cake\Routing\Router;
use Cde\Lib\Integrity;
use Cde\Lib\Issue;
use Cde\Lib\StorageException;

trait ProjectToolsTrait
{
    /**
     * The primary file can be a draft. Additional coordination layers are current, readable releases.
     */
    private function modelLayers(string $stage, string $filename, ?string $primaryChecksum = null): void
    {
        $ifc = in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true);
        $this->set('ifc', $ifc);
        if (!$ifc) {
            return;
        }
        $layers = [];
        $query = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where([
                'Documents.project_id' => $this->project->id, 'Documents.stage' => $stage,
                'OR' => ['Revisions.shared_at IS NOT' => null, 'Revisions.published_at IS NOT' => null],
            ])->orderByDesc('Revisions.number');
        foreach ($query as $revision) {
            $doc = $revision->document;
            if (
                $revision->checksum === $primaryChecksum || isset($layers[$revision->checksum]) ||
                !in_array($revision->number, [$doc->shared, $doc->published], true) ||
                !in_array(strtolower(pathinfo($revision->storage_path, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true) ||
                !$this->canReadRevision($revision)
            ) {
                continue;
            }
            $layers[$revision->checksum] = $revision;
        }
        $this->set('layers', $layers);
    }

    /**
     * Run a read-only check on an administrator's selected project.
     */
    public function verify(string $id): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        $space = $this->fetchTable('Cde.Spaces')->find()->contain(['Projects'])
            ->where(['Spaces.project_id' => $id])->firstOrFail();
        (new Integrity())->run($space);

        return $this->redirect(['action' => 'index', $id, '?' => ['tab' => 'storage']]);
    }

    /**
     * A link never grants access to the source stage.
     */
    private function stageSources(string $id, string $stage): void
    {
        $sources = $this->fetchTable('Cde.StageLinks')->find()->contain(['Revisions.Documents'])
            ->where([
                'StageLinks.project_id' => $id, 'StageLinks.stage' => $stage,
                'Documents.project_id' => $id, 'Documents.stage IN' => array_keys($this->stages),
            ])->orderByDesc('StageLinks.id');
        $links = [];
        foreach ($sources as $item) {
            if ($this->canReadRevision($item->revision)) {
                $links[] = $item->revision;
            }
        }
        $this->set('links', $links);
    }

    /**
     * Carry forward one exact approved revision. No source path, filename or stage root is supplied by the browser.
     */
    public function transfer(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $target = $this->request->getData('target');
        try {
            $result = $this->transferRevision($revision, $target);
            if ($result['mode'] === 'link') {
                return $this->redirect(['action' => 'index', $id, '?' => [
                    'stage' => $result['stage'], 'tab' => 'overview',
                ]]);
            }

            return $this->redirect(['action' => 'document', $id, $result['document_id']]);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'review', $id, $revisionId]);
        }
    }

    /**
     * The code contains an authenticated portal URL. It is never a download token.
     */
    private function revisionQr(EntityInterface $revision): ?array
    {
        if (!Issue::issuedForConstruction($revision)) {
            return null;
        }
        $url = Router::url(['action' => 'check', $this->project->id, $revision->id], true);
        $writer = new Writer(new ImageRenderer(new RendererStyle(320), new SvgImageBackEnd()));

        return ['url' => $url, 'src' => 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($url))];
    }

    /**
     * Verify printed issues without opening obsolete content to site-only users.
     */
    public function check(string $id, string $revisionId): void
    {
        $this->request->allowMethod(['get']);
        $this->openProject($id);
        $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
        $this->set($this->printedIssue($revisionId) + ['id' => $id, 'project' => $this->project, 'stage' => 'PZI']);
    }
}
