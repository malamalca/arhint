<?php
declare(strict_types=1);

namespace Cde\Controller;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cake\Routing\Router;
use Cde\Lib\FileStation;
use Cde\Lib\Integrity;
use Cde\Lib\Issue;
use Cde\Lib\Journal;
use Cde\Lib\Review;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Cde\Lib\Workflow;
use Projects\Lib\CdeRole;

trait ProjectToolsTrait
{
    /**
     * The primary file can be a draft. Additional coordination layers are current, readable releases.
     */
    private function modelLayers(string $stage, string $filename, ?string $selected = null): void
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
                $revision->id === $selected || !in_array($revision->number, [$doc->shared, $doc->published], true) ||
                !in_array(strtolower(pathinfo($revision->storage_path, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true) ||
                !$this->canReadRevision($revision)
            ) {
                continue;
            }
            $layers[] = $revision;
        }
        $this->set('layers', $layers);
    }

    /**
     * Historical content stays readable when a stage is paused or complete.
     */
    private function requireActive(string $stage): void
    {
        $this->stage($stage);
        if (!StageLayout::active($this->stages[$stage])) {
            throw new ForbiddenException();
        }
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
     * Copying retains the source UUID separately from an editable reference field.
     */
    private function origin(EntityInterface $doc): ?EntityInterface
    {
        if (!$doc->origin_revision_id) {
            return null;
        }
        $r = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.id' => $doc->origin_revision_id, 'Documents.project_id' => $doc->project_id])->first();

        return $r && isset($this->stages[$r->document->stage]) && $this->canReadRevision($r) ? $r : null;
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
     * Only active target stages in this member's project assignment.
     */
    private function transferTargets(string $source): array
    {
        $targets = [];
        foreach ($this->stages as $code => $layout) {
            if ($code === $source || !StageLayout::active($layout)) {
                continue;
            }
            $targets[$code . '/link'] = $code . ' · ' . __d('cde', 'Link as reference');
            foreach ($layout['disciplines'] ?: [''] as $discipline) {
                $targets[$code . '/copy/' . $discipline] =
                    $code . ' · ' . __d('cde', 'Copy to WIP') . ' ' . $discipline;
            }
        }

        return $targets;
    }

    /**
     * Carry forward one exact approved revision. No source path, filename or stage root is supplied by the browser.
     */
    public function transfer(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $target = $this->request->getData('target');
        if (
            !$this->role->managesFiles() || !Review::issued($revision) || !is_string($target) ||
            !isset($this->transferTargets($revision->document->stage)[$target])
        ) {
            throw new ForbiddenException();
        }
        [$stage, $mode, $discipline] = explode('/', $target) + [2 => ''];
        $actor = $this->getCurrentUser()->id;
        if ($mode === 'link') {
            $links = $this->fetchTable('Cde.StageLinks');
            $key = ['project_id' => $id, 'stage' => $stage, 'revision_id' => $revisionId];
            if (!$links->exists($key)) {
                $links->getConnection()->transactional(function () use ($key, $links, $revision, $actor): void {
                    $link = $links->newEmptyEntity();
                    $link->patch($key + ['actor_id' => $actor, 'created' => DateTime::now()]);
                    $links->saveOrFail($link);
                    (new Journal())->revision($revision->id, $actor, 'linked');
                });
            }

            return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => 'overview']]);
        }
        try {
            $path = ltrim($discipline . '/' . basename($revision->storage_path), '/');
            $this->workingPath($stage, $path);
            $wip = $this->fileRoot($stage, false);
            $table = $this->fetchTable('Cde.Documents');
            if ($table->exists(['project_id' => $id, 'path_key' => hash('sha256', $stage . '/' . $path)])) {
                throw new StorageException(__d('cde', 'This file already has a document ID.'));
            }
            $doc = (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, dirname($wip, 2)))
                ->carry($revision, $stage, $wip, $path, $actor));

            return $this->redirect(['action' => 'document', $id, $doc->id]);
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
        $this->stage('PZI');
        $table = $this->fetchTable('Cde.Revisions');
        $printed = $table->find()->contain(['Documents'])->where([
            'Revisions.id' => $revisionId, 'Documents.project_id' => $id, 'Documents.stage' => 'PZI',
        ])->firstOrFail();
        $doc = $printed->document;
        $canRead = $this->canReadRevision($printed);
        if (
            !Issue::issuedForConstruction($printed) || !StageLayout::allows($this->stages['PZI'], $doc->path, false) ||
            (!$canRead && $this->role !== CdeRole::Viewer)
        ) {
            throw new ForbiddenException();
        }
        $current = $table->find()->contain(['Documents'])->where([
            'Revisions.document_id' => $doc->id, 'Revisions.number' => $doc->published,
        ])->first();
        if (!$current || !Issue::construction($current) || !$this->canReadRevision($current)) {
            $current = null;
        }
        $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
        $this->set(compact('printed', 'current', 'id', 'canRead'));
        $this->set(['project' => $this->project, 'stage' => 'PZI']);
    }
}
