<?php
declare(strict_types=1);

namespace Cde\Controller;

use App\AppPluginsEnum;
use App\Controller\AppController;
use App\Model\Entity\User;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cde\Lib\Audience;
use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\FileStation;
use Cde\Lib\Issue;
use Cde\Lib\Journal;
use Cde\Lib\Location;
use Cde\Lib\PermissionPlan;
use Cde\Lib\Register;
use Cde\Lib\Review;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Cde\Lib\SyncPlan;
use Cde\Lib\Workflow;
use Laminas\Diactoros\Stream;
use Projects\Lib\CdeRole;
use Projects\Model\Entity\Project;
use Psr\Http\Message\UploadedFileInterface;

class DocumentsController extends AppController
{
    use ProjectToolsTrait;

    private Project $project;
    private CdeRole $role;
    private ?string $discipline = null;
    private ?EntityInterface $space;
    private array $stages = [];

    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        if ($this->hasCurrentUser() && !$this->getCurrentUser()->hasAccess(AppPluginsEnum::Projects)) {
            throw new ForbiddenException();
        }
        $this->viewBuilder()->setClassName('Cde.Portal')->setLayout('Cde.portal');
        $this->Flash->setConfig('plugin', 'Cde');
    }

    /**
     * Resolve membership afresh on every request, including direct file links.
     */
    private function openProject(string $id): void
    {
        $user = $this->getCurrentUser();
        /** @var \Projects\Model\Table\ProjectsTable $projects */
        $projects = $this->fetchTable('Projects.Projects');
        $this->project = $projects->get($id);
        $this->Authorization->authorize($this->project, 'view');
        $this->space = $this->fetchTable('Cde.Spaces')->find()->where(['project_id' => $id])->first();
        $this->stages = StageLayout::read($this->space->stages ?? []);
        if ($user->hasRole('admin')) {
            $this->role = CdeRole::Administrator;

            return;
        }

        $member = $this->fetchTable('Projects.ProjectsUsers')->find()
            ->where(['project_id' => $id, 'user_id' => $user->id])->firstOrFail();
        $this->role = CdeRole::tryFrom((string)$member->cde_role) ?? throw new ForbiddenException();
        $this->discipline = $member->cde_discipline;
        $this->stages = array_intersect_key($this->stages, array_flip((array)$member->cde_stages));
        if ($this->role === CdeRole::Contributor) {
            $this->stages = array_filter(
                $this->stages,
                fn($stage) => in_array($this->discipline, $stage['disciplines'], true),
            );
        }
    }

    /**
     * Resolve a permitted stage code to its saved directory.
     */
    private function stage(string $code): string
    {
        if (!isset($this->stages[$code])) {
            throw new ForbiddenException();
        }

        return $this->stages[$code]['folder'];
    }

    /**
     * Check an exact, case-sensitive discipline boundary on a relative WIP path.
     */
    private function permits(string $code, string $path, bool $isFolder = false): bool
    {
        if (!Location::validPath($path) || !StageLayout::allows($this->stages[$code], $path, $isFolder)) {
            return false;
        }

        return $this->role->managesFiles() || (
            $this->role === CdeRole::Contributor &&
            (($isFolder && $path === $this->discipline) || str_starts_with($path, $this->discipline . '/'))
        );
    }

    /**
     * Managers can inspect the stage log. Everyone sees only their own still-accessible notices.
     * Use a stable cursor even when new activity arrives between requests.
     */
    private function feed(string $stage, bool $audit): void
    {
        if ($audit && !$this->role->managesFiles()) {
            throw new ForbiddenException();
        }
        $userId = $this->getCurrentUser()->id;
        $query = $this->fetchTable('Cde.ActivityLogs')->find()->contain(['Revisions.Documents'])
            ->where(['ActivityLogs.project_id' => $this->project->id, 'ActivityLogs.stage' => $stage])
            ->orderByDesc('ActivityLogs.id');
        if (!$audit) {
            $mine = $this->fetchTable('Cde.Notifications')->find()->select(['activity_id'])
                ->where(['user_id' => $userId, 'status !=' => 'skipped']);
            $query->where(['ActivityLogs.id IN' => $mine]);
        }
        $cursor = $this->request->getQuery('before');
        if (is_string($cursor) && ctype_digit($cursor)) {
            $query->where(['ActivityLogs.id <' => (int)$cursor]);
        }
        $events = $actors = [];
        $next = null;
        $batch = $query->limit(51)->all()->toList();
        if (count($batch) > 50) {
            array_pop($batch);
            $next = $batch[49]->id;
        }
        foreach ($batch as $event) {
            $r = $event->revision;
            if ($r && !$this->canReadRevision($r)) {
                continue;
            }
            if (!$r && !$this->permits($stage, $event->path)) {
                continue;
            }
            if (
                !$audit && (!$r || !Audience::interested($r, $event->action, $this->role, $userId, $this->discipline))
            ) {
                continue;
            }
            $events[] = $event;
            $actors[] = $event->actor_id;
        }
        $this->set(compact('events', 'audit', 'next'));
        $this->set('names', $this->names($actors));
    }

    /**
     * Keep the same scoped project switcher on detail pages and in settings.
     */
    private function accessibleProjects(): array
    {
        $user = $this->getCurrentUser();
        $linked = $this->fetchTable('Cde.Spaces')->find()->select(['project_id']);
        $projects = $this->Authorization->applyScope($this->fetchTable('Projects.Projects')->find(), 'index')
            ->where(['Projects.active' => true, 'Projects.id IN' => $linked])
            ->select(['id', 'no', 'title'])->orderByDesc('no');
        if (!$user->hasRole('admin')) {
            $members = $this->fetchTable('Projects.ProjectsUsers')->find()->select(['project_id'])
                ->where(['user_id' => $user->id, 'cde_role IN' => array_column(CdeRole::cases(), 'value')]);
            $projects->where(['Projects.id IN' => $members]);
        }

        return $projects->all()->toList();
    }

    /**
     * Use the current document's stage and the signed-in member's own assignment in the header.
     */
    public function beforeRender(EventInterface $event): void
    {
        parent::beforeRender($event);
        if (!isset($this->project, $this->role)) {
            return;
        }
        $stage = $this->viewBuilder()->getVar('stage') ?? $this->request->getQuery('stage');
        $this->set([
            'projects' => $this->accessibleProjects(),
            'stages' => $this->stages,
            'space' => $this->space,
            'role' => $this->role,
            'memberDiscipline' => $this->discipline,
            'readOnly' => is_string($stage) && isset($this->stages[$stage]) &&
                !StageLayout::active($this->stages[$stage]),
            'stage' => is_string($stage) && isset($this->stages[$stage]) ? $stage : array_key_first($this->stages),
        ]);
    }

    /**
     * Browse private working files separately from the export index and revision history.
     */
    public function index(?string $id = null): ?Response
    {
        $user = $this->getCurrentUser();
        if (!$id) {
            $projects = $this->accessibleProjects();
            if (!$projects) {
                $this->viewBuilder()->setTemplate('empty');

                return null;
            }

            return $this->redirect(['action' => 'index', $projects[0]->id]);
        }
        $this->openProject($id);
        $default = $this->role === CdeRole::Viewer && isset($this->stages['PZI'])
            ? 'PZI' : array_key_first($this->stages);
        $stage = $this->request->getQuery('stage') ?? $default;
        $visible = $history = $documents = $exports = $latest = $currentStates = [];
        $uploadFolder = null;
        $canWork = $this->role->managesFiles() || $this->role === CdeRole::Contributor;
        $canApprove = $this->role->managesFiles() || $this->role === CdeRole::Reviewer;
        $landing = $canWork ? 'documents' : ($canApprove ? 'reviews' : 'published');
        $tab = $this->request->getQuery('tab', $landing);
        $folder = $this->request->getQuery('folder', $this->role === CdeRole::Contributor ? $this->discipline : '');
        if (!is_string($folder) || !is_string($tab)) {
            throw new ForbiddenException();
        }
        if (($tab === 'storage' && !$user->hasRole('admin')) || ($tab === 'audit' && !$this->role->managesFiles())) {
            throw new ForbiddenException();
        }
        // Keep bookmarked views working, including the former Team and viewer register links.
        $tab = match ($tab) {
            'team' => 'overview',
            'overview', 'storage', 'notifications', 'audit', 'published', 'site' => $tab,
            'documents', 'models', 'exports', 'trash' => $canWork ? $tab : $landing,
            'reviews' => $canApprove ? $tab : $landing,
            'catalog', 'archive', 'activity', 'shared' => $canWork || $canApprove ? $tab : $landing,
            default => $landing,
        };
        if ($stage !== null) {
            if (!is_string($stage)) {
                throw new ForbiddenException();
            }
            $this->stage($stage);
            if ($tab === 'overview') {
                $this->stageSources($id, $stage);
            }
            $scope = ['project_id' => $id, 'stage' => $stage];
            $revisions = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
                ->where(['Documents.project_id' => $id, 'Documents.stage' => $stage])
                ->orderByDesc('Revisions.created')->orderByDesc('Revisions.number');
            foreach ($revisions as $revision) {
                if ($this->canReadRevision($revision)) {
                    $history[] = $revision;
                    if ($revision->number === $revision->document->latest) {
                        $latest[$revision->document_id] = $revision;
                    }
                    $states = DocumentCatalog::states($revision);
                    if (!in_array('archive', $states, true)) {
                        foreach ($states as $state) {
                            $currentStates[$revision->document_id][$state] = $revision;
                        }
                    }
                }
            }
            if ($canWork && in_array($tab, ['documents', 'models', 'exports', 'catalog'], true)) {
                foreach ($this->fetchTable('Cde.Documents')->find()->where($scope) as $document) {
                    if ($this->permits($stage, $document->path)) {
                        $documents[$document->path] = $document;
                    }
                }
            }
            if ($canWork && $tab === 'exports') {
                foreach ($this->fetchTable('Cde.Entries')->find()->where($scope)->orderByAsc('path') as $entry) {
                    if (
                        !$entry->is_folder && Register::isExport($entry->path, $this->stages[$stage]) &&
                        $this->permits($stage, $entry->path) && Register::workingFile($entry->path)
                    ) {
                        $exports[$entry->path] = $entry;
                    }
                }
            }
            if ($canWork && in_array($tab, ['documents', 'models', 'trash'], true)) {
                if ($folder !== '' ? !$this->permits($stage, $folder, true) : !$this->role->managesFiles()) {
                    throw new ForbiddenException();
                }
                $recursive = $tab !== 'documents' || $this->request->getQuery('q', '') !== '' ||
                    $this->request->getQuery('all') === '1';
                try {
                    $location = new Location($this->project->owner_id);
                    $root = $this->fileRoot($stage, $tab === 'trash');
                    $visible = (new FileStation())->run(fn(FileStation $fs) => (new Register($fs, $location))
                        ->browse($root, $this->stages[$stage], $folder, $recursive));
                    if (!$recursive && $folder !== '') {
                        $uploadFolder = $folder;
                    }
                } catch (StorageException $e) {
                    // The protected mirror is created on the first move to Trash.
                    if ($tab !== 'trash' || $e->getCode() !== 408) {
                        $this->Flash->error($e->getMessage());
                    }
                }
            }
        }
        $reviews = array_filter($history, fn($r) => Review::mine($r, $this->role, $user->id));
        $reviewers = $stage && $canWork && in_array($tab, ['documents', 'models', 'exports'], true)
            ? $this->participants($stage) : [];
        $this->set(compact('reviews', 'reviewers'));
        if (in_array($tab, ['audit', 'notifications'], true) && $stage !== null) {
            $this->feed($stage, $tab === 'audit');
        }
        $rows = match ($tab) {
            'reviews' => $reviews,
            'activity' => $history,
            'shared', 'published', 'archive' => array_filter(
                $history,
                fn($r) => in_array($tab, DocumentCatalog::states($r), true),
            ),
            default => [],
        };
        $site = $tab === 'site' || ($this->role === CdeRole::Viewer && $tab === 'published');
        if ($site && $stage !== null) {
            $rows = array_filter($history, Issue::construction(...));
            usort($rows, static fn($a, $b) => $b->published_at <=> $a->published_at);
            $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
        }
        if ($stage !== null && ($site || in_array($tab, ['catalog', 'activity', 'archive'], true))) {
            $filters = [];
            foreach (['q', 'state', 'discipline', 'type', 'purpose'] as $key) {
                $value = $this->request->getQuery($key);
                $filters[$key] = is_string($value) ? $value : '';
            }
            $layout = $this->stages[$stage];
            $this->set('filters', $filters);
            if ($tab === 'catalog') {
                $catalog = DocumentCatalog::rows($documents, $history, $layout, $filters['state']);
                $names = $this->names(array_map(static fn($row) => $row['metadata']['responsible_id'], $catalog));
                $catalog = DocumentCatalog::filter($catalog, $filters, $names);
                $this->set(compact('catalog', 'names'));
            } else {
                $designers = array_map(static fn($r) => $r->document_metadata['responsible_id'] ?? null, $rows);
                $names = $this->names($designers);
                $rows = DocumentCatalog::filterRevisions($rows, $layout, $filters, $names);
                $this->set('names', $names);
            }
        }
        $this->set(compact(
            'rows',
            'stage',
            'visible',
            'documents',
            'exports',
            'latest',
            'currentStates',
            'canWork',
            'canApprove',
            'tab',
            'folder',
            'uploadFolder',
            'site',
        ));
        $this->set(['project' => $this->project, 'discipline' => $this->discipline]);

        return null;
    }

    /**
     * Create the project directory once, then let its administrator choose the stages.
     */
    public function create(string $id): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        if (!$this->project->active) {
            throw new ForbiddenException();
        }
        if ($this->space) {
            return $this->redirect(['action' => 'index', $id]);
        }
        try {
            $location = new Location($this->project->owner_id);
            (new FileStation())->run(function (FileStation $station) use ($location): void {
                (new Register($station, $location))->create($this->project);
            });
            $this->Flash->success(__d('cde', 'CDE created. Select the stages and disciplines.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'index', $id]);
        }

        return $this->redirect(['action' => 'setup', $id]);
    }

    /**
     * Only company administrators may browse unassigned NAS project names.
     */
    public function setup(string $id): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        $space = $this->space;
        if (!$space && !$this->project->active) {
            throw new ForbiddenException();
        }
        $version = hash('sha256', json_encode($this->stages, JSON_THROW_ON_ERROR));
        $folders = [];
        $setupError = null;
        try {
            $location = new Location($this->project->owner_id);
            if ($this->request->is('post')) {
                if ($space && $version !== $this->request->getData('version')) {
                    throw new StorageException(__d('cde', 'Project settings changed. Reload and try again.'));
                }
                (new FileStation())->run(function (FileStation $station) use ($location, $id, $space): void {
                    $register = new Register($station, $location);
                    $codes = (array)$this->request->getData('stages');
                    $selection = $this->request->getData('disciplines');
                    if ($selection !== null && !is_array($selection)) {
                        throw new StorageException(__d('cde', 'Check the discipline selection for each stage.'));
                    }
                    $additional = $this->request->getData('additional', []);
                    if ($additional) {
                        $selection = StageLayout::withAdditional($codes, (array)$selection, (array)$additional);
                    }
                    $statuses = (array)$this->request->getData('status', []);
                    if ($space) {
                        $register->updateStages($space, $codes, (array)$selection, $statuses);
                    } else {
                        $folder = (string)$this->request->getData('folder');
                        $register->link($id, $folder, $codes, $selection, $statuses);
                    }
                });
                $this->Flash->success($space
                    ? __d('cde', 'Stages and disciplines saved.')
                    : __d('cde', 'Project linked. The next scan will check export folders.'));

                return $this->redirect(['action' => 'index', $id]);
            }
            if (!$space) {
                $folders = (new FileStation())->run(
                    fn(FileStation $fs) => (new Register($fs, $location))->choices(),
                );
            }
        } catch (StorageException $e) {
            if ($this->request->is('post')) {
                $this->Flash->error($e->getMessage());

                return $this->redirect(['action' => 'setup', $id]);
            }
            $setupError = $e->getMessage();
        }
        $this->set([
            'project' => $this->project, 'folders' => $folders, 'setupError' => $setupError,
            'root' => $location->root ?? null, 'space' => $space, 'stages' => $this->stages, 'version' => $version,
        ]);

        return null;
    }

    /**
     * Company administrators can link identities and inspect a local plan. Never apply DSM changes here.
     */
    public function permissions(string $id, ?string $userId = null): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        if (!$this->space) {
            throw new NotFoundException();
        }
        try {
            $path = (new Location($this->project->owner_id))->project($this->space);
            $rows = (new PermissionPlan())->participants($this->project, $this->stages);
            $space = $this->space;
            $plan = SyncPlan::project($space, $rows);
            $configured = SyncPlan::key($this->project->owner_id) !== null;
            $report = $space->smb_report ?? [];
            $fresh = $configured && ($report['version'] ?? '') === $plan['version'] &&
                ($report['time'] ?? 0) >= time() - 300;
            $ready = $fresh && (array)$plan['groups'] && in_array($report['mode'], ['preview', 'disabled'], true);
            foreach ($plan['groups'] as $group) {
                foreach ($group['accounts'] as $accountId) {
                    if (($report['accounts'][$accountId] ?? '') !== 'verified') {
                        $ready = false;
                    }
                }
            }
            if ($this->request->is('post')) {
                $data = $this->request->getData();
                if ($userId === null) {
                    $enable = ($data['sync'] ?? null) === '1';
                    if (
                        !in_array($data['sync'] ?? null, ['0', '1'], true) ||
                        $plan['version'] !== ($data['version'] ?? null) || ($enable && !$ready)
                    ) {
                        throw new StorageException(__d('cde', 'Project settings changed. Reload and try again.'));
                    }
                    $this->fetchTable('Cde.Spaces')->updateAll(['smb_sync' => $enable], ['project_id' => $id]);
                    $this->Flash->success(__d('cde', 'Saved. The next NAS task will process the change.'));

                    return $this->redirect(['action' => 'permissions', $id]);
                }
                $row = $rows[$userId] ?? throw new ForbiddenException();
                if ($row['reason'] && ($data['enabled'] ?? '') === '1') {
                    throw new StorageException($row['reason']);
                }
                /** @var \Cde\Model\Table\SynologyAccountsTable $accounts */
                $accounts = $this->fetchTable('Cde.SynologyAccounts');
                $accounts->saveChoice($row['user'], $id, $row['membershipId'], $data);
                $this->Flash->success($space->smb_sync
                    ? __d('cde', 'Saved. The next NAS task will process the change.')
                    : __d('cde', 'Saved in Arhint. Synology permissions have not changed.'));

                return $this->redirect(['action' => 'permissions', $id, '#' => 'user-' . $userId]);
            }
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(isset($rows) ? ['action' => 'permissions', $id] : ['action' => 'index', $id]);
        }
        $this->set(compact('path', 'rows', 'configured', 'fresh', 'report', 'ready', 'plan', 'space'));
        $this->set('project', $this->project);

        return null;
    }

    /**
     * Configure recursive export indexing for a WIP directory.
     */
    public function exportFolder(string $id, string $code): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $this->requireActive($code);
        $path = $this->request->getData('path');
        $enabled = $this->request->getData('enabled');
        if (
            !$this->role->managesFiles() || !is_string($path) || !$this->permits($code, $path, true) ||
            substr_count($path, '/') > 48 || !in_array($enabled, ['0', '1'], true)
        ) {
            throw new ForbiddenException();
        }
        try {
            $location = new Location($this->project->owner_id);
            (new FileStation())->run(fn(FileStation $fs) => (new Register($fs, $location))
                ->setExportFolder($this->space, $code, $path, $enabled === '1'));
            $this->Flash->success($enabled === '1'
                ? __d('cde', 'Export folder added. Files will appear after the next scan.')
                : __d('cde', 'Export folder removed. Files and revisions are unchanged.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        $back = $this->request->getQuery('from') === 'exports'
            ? ['tab' => 'exports']
            : ['tab' => 'documents', 'folder' => dirname($path) === '.' ? '' : dirname($path)];

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $code] + $back]);
    }

    /**
     * Refresh all stages for a company administrator.
     */
    public function scan(string $id): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $space = $this->space;
        if (!$this->getCurrentUser()->hasRole('admin') || !$space) {
            throw new ForbiddenException();
        }
        try {
            $location = new Location($this->project->owner_id);
            (new FileStation())->run(fn(FileStation $fs) => (new Register($fs, $location))->scan($space, time(), true));
            $this->Flash->success(__d('cde', 'Scan complete. New or changed files need a second stable scan.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', $id, '?' => [
            'stage' => $this->request->getQuery('stage'), 'tab' => 'storage',
        ]]);
    }

    /**
     * Accept new files only in an authorized WIP directory.
     */
    public function upload(string $id, string $code): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $stage = $this->stage($code);
        $this->requireActive($code);
        $folder = $this->request->getData('folder');
        if (!is_string($folder) || !$this->permits($code, $folder, true)) {
            throw new ForbiddenException();
        }
        try {
            $file = $this->request->getData('file');
            if (!$file instanceof UploadedFileInterface) {
                throw new StorageException(__d('cde', 'Select a file.'));
            }
            $path = $this->stageRoot($stage) . '/01_WIP/' . $folder;
            (new FileStation())->run(fn(FileStation $fs) => $fs->upload($path, $file));
            (new Journal())->log(
                $id,
                $code,
                $this->getCurrentUser()->id,
                'uploaded',
                $folder . '/' . $file->getClientFilename(),
            );
            $this->Flash->success(__d('cde', 'Uploaded to WIP.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $code, 'folder' => $folder]]);
    }

    /**
     * Resolve only WIP or its protected mirror, never a caller-supplied root.
     */
    private function fileRoot(string $stage, bool $trash): string
    {
        $folder = $this->stage($stage);
        $root = $this->stageRoot($folder);

        return $trash ? dirname($root) . '/_CDE_STORAGE/_TRASH/' . $folder : $root . '/01_WIP';
    }

    /**
     * Move one current file to Trash or restore it at its original relative path.
     */
    public function recycle(string $id, string $code, string $operation): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $data = $this->request->getData();
        $path = $this->workingPath($code, $data['path'] ?? null);
        $restore = $operation === 'restore';
        $size = filter_var($data['size'] ?? null, FILTER_VALIDATE_INT);
        $mtime = filter_var($data['mtime'] ?? null, FILTER_VALIDATE_INT);
        if ((!$restore && $operation !== 'trash') || !$size || $size < 1 || $mtime === false) {
            throw new ForbiddenException();
        }
        try {
            $source = $this->fileRoot($code, $restore) . '/' . $path;
            $destination = dirname($this->fileRoot($code, !$restore) . '/' . $path);
            (new FileStation())->run(fn(FileStation $fs) => $fs->moveFile($source, $destination, $size, $mtime));
            $spaces = $this->fetchTable('Cde.Spaces');
            $spaces->getConnection()->transactional(function () use ($spaces, $id, $code, $path, $restore): void {
                // Invalidate in-flight export scans and require a new stable scan after restoration.
                $spaces->updateAll(['generation' => new QueryExpression('generation + 1')], ['project_id' => $id]);
                $key = ['project_id' => $id, 'path_key' => hash('sha256', $code . '/' . $path)];
                $this->fetchTable('Cde.Entries')->deleteAll($key);
                $document = $this->fetchTable('Cde.Documents')->find()->where($key)->first();
                (new Journal())->log(
                    $id,
                    $code,
                    $this->getCurrentUser()->id,
                    $restore ? 'restored' : 'trashed',
                    $path,
                    $document?->id,
                );
            });
            $this->Flash->success($restore ? __d('cde', 'Restored to WIP') : __d('cde', 'Moved to Trash'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }
        $back = match ($data['from'] ?? '') {
            'models', 'exports', 'trash' => ['tab' => $data['from']],
            'all' => ['tab' => 'documents', 'all' => 1],
            default => ['tab' => 'documents', 'folder' => dirname($path) === '.' ? '' : dirname($path)],
        };

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $code] + $back]);
    }

    /**
     * Build the remote path from the saved project and stage mapping.
     */
    private function stageRoot(string $stage): string
    {
        $location = new Location($this->project->owner_id);

        return $location->project($this->space ?? throw new NotFoundException()) . '/' . $stage;
    }

    /**
     * Site viewers see only current PZI construction releases. Other disciplines can use the
     * current shared and published copies without gaining access to private WIP.
     */
    private function canReadRevision(EntityInterface $revision): bool
    {
        $doc = $revision->document;
        $this->stage($doc->stage);
        if (!StageLayout::allows($this->stages[$doc->stage], $doc->path, false)) {
            return false;
        }

        return Audience::canRead($revision, $this->role, $this->getCurrentUser()->id, $this->discipline);
    }

    /**
     * Resolve names only for visible documents and their approval history.
     */
    private function names(array $ids): array
    {
        $ids = array_unique(array_filter($ids));
        if (!$ids) {
            return [];
        }

        return $this->fetchTable('App.Users')->find()->select(['id', 'name'])
            ->where(['company_id' => $this->project->owner_id, 'id IN' => array_values($ids)])
            ->all()->combine('id', 'name')->toArray();
    }

    /**
     * A discipline selects designers with working access. Otherwise list stage reviewers.
     */
    private function participants(string $stage, ?string $discipline = null): array
    {
        $members = $this->fetchTable('Projects.ProjectsUsers')->find()->where(['project_id' => $this->project->id]);
        $eligible = [];
        foreach ($members as $member) {
            $role = CdeRole::tryFrom((string)$member->cde_role);
            $eligibleRole = $discipline === null ? $role === CdeRole::Reviewer :
                ($role === CdeRole::Contributor && $member->cde_discipline === $discipline);
            if (in_array($stage, (array)$member->cde_stages, true) && ($role?->managesFiles() || $eligibleRole)) {
                $eligible[] = $member->user_id;
            }
        }
        $filter = ['privileges <=' => 5];
        if ($eligible) {
            $filter['id IN'] = $eligible;
        }
        $people = [];
        $users = $this->fetchTable('App.Users')->find()
            ->select(['id', 'name', 'privileges', 'access'])
            ->where(['company_id' => $this->project->owner_id, 'active' => true, 'OR' => $filter])->orderByAsc('name');
        foreach ($users as $user) {
            if ($user instanceof User && $user->hasAccess(AppPluginsEnum::Projects)) {
                $people[$user->id] = $user->name;
            }
        }

        return $people;
    }

    /**
     * An export can point to one registered working source. A source may have multiple exports.
     */
    private function relatedFiles(EntityInterface $doc, array $layout, string $discipline): array
    {
        $sources = $outputs = [];
        $export = Register::isExport($doc->path, $layout);
        $conditions = ['project_id' => $doc->project_id, 'stage' => $doc->stage, 'id !=' => $doc->id];
        if (!$export) {
            $conditions['source_document_id'] = $doc->id;
        }
        foreach ($this->fetchTable('Cde.Documents')->find()->where($conditions)->orderByAsc('path') as $other) {
            if (
                !$this->permits($doc->stage, $other->path) ||
                DocumentMetadata::discipline($other->path, $layout) !== $discipline ||
                Register::isExport($other->path, $layout) === $export
            ) {
                continue;
            }
            $meta = DocumentMetadata::current($other);
            $label = DocumentMetadata::label($meta) . ' (' . $other->path . ')';
            if ($export) {
                $sources[$other->id] = $label;
            } else {
                $outputs[$other->id] = $label;
            }
        }

        return [$sources, $outputs];
    }

    /**
     * A reference pins one authorized revision, never a moving latest-version pointer.
     */
    private function references(EntityInterface $doc): array
    {
        $references = [];
        $query = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where([
                'Documents.project_id' => $doc->project_id, 'Documents.id !=' => $doc->id,
                'Documents.stage IN' => array_keys($this->stages),
                'OR' => ['Revisions.shared_at IS NOT' => null, 'Revisions.published_at IS NOT' => null],
            ])->orderByAsc('Documents.stage')->orderByDesc('Revisions.number');
        foreach ($query as $revision) {
            if ($this->canReadRevision($revision)) {
                $meta = DocumentMetadata::submitted($revision);
                $references[$revision->id] = sprintf(
                    '%s · %s · %s · R%02d',
                    $revision->document->stage,
                    $meta['document_no'],
                    Workflow::destination($revision->document),
                    $revision->number,
                );
            }
        }

        return $references;
    }

    /**
     * Relink after an SMB move, keeping discipline, type of working area and released filenames.
     */
    private function relinkPath(EntityInterface $doc, mixed $path, array $layout, string $discipline): string
    {
        $path = $this->workingPath($doc->stage, $path);
        if ($path === $doc->path) {
            return $path;
        }
        if (
            DocumentMetadata::discipline($path, $layout) !== $discipline ||
            Register::isExport($path, $layout) !== Register::isExport($doc->path, $layout) ||
            strcasecmp(pathinfo($path, PATHINFO_EXTENSION), pathinfo($doc->path, PATHINFO_EXTENSION)) !== 0
        ) {
            throw new StorageException(__d('cde', 'Keep the same discipline, working area and file extension.'));
        }
        $source = $this->stageRoot($layout['folder']) . '/01_WIP/' . $path;
        (new FileStation())->run(fn(FileStation $fs) => $fs->metadata($source));

        return $path;
    }

    /**
     * The UUID is stable across path changes. Restrict draft metadata to working-file readers.
     */
    public function document(string $id, string $documentId): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->openProject($id);
        /** @var \Cde\Model\Table\DocumentsTable $table */
        $table = $this->fetchTable('Cde.Documents');
        $doc = $table->find()->where(['id' => $documentId, 'project_id' => $id])->firstOrFail();
        $stage = $doc->stage;
        $this->stage($stage);
        $layout = $this->stages[$stage];
        $discipline = DocumentMetadata::discipline($doc->path, $layout);
        $editable = $this->permits($stage, $doc->path);
        if ($this->request->is('post')) {
            $this->requireActive($stage);
        }
        $this->set('origin', $this->origin($doc));
        $rows = [];
        $actors = [];
        $query = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.document_id' => $doc->id])->orderByDesc('Revisions.number');
        foreach ($query as $revision) {
            if ($this->canReadRevision($revision)) {
                $rows[] = $revision;
                array_push($actors, $revision->author_id, $revision->shared_by, $revision->published_by);
                $actors[] = $revision->document_metadata['responsible_id'] ?? null;
            }
        }
        if (!$editable && (!$rows || $this->request->is('post'))) {
            throw new ForbiddenException();
        }
        $metadata = $editable ? DocumentMetadata::current($doc) : DocumentMetadata::submitted($rows[0]);
        $actors[] = $metadata['responsible_id'];
        $names = $this->names($actors);
        $people = $sources = $outputs = $references = [];
        $isExport = Register::isExport($doc->path, $layout);
        if ($editable) {
            $people = $this->participants($stage, $discipline);
            [$sources, $outputs] = $this->relatedFiles($doc, $layout, $discipline);
            $references = $this->references($doc);
        }
        if ($this->request->is('post')) {
            try {
                $data = $this->request->getData();
                if ((string)$doc->edit_version !== ($data['edit_version'] ?? null)) {
                    throw new StorageException(__d('cde', 'Document changed. Reload and try again.'));
                }
                $values = DocumentMetadata::validate($data, $people, $sources, $references);
                $path = $this->relinkPath($doc, $data['path'] ?? $doc->path, $layout, $discipline);
                $table->getConnection()->transactional(function () use ($table, $doc, $values, $path): void {
                    $table->saveMetadata($doc, $values, $path);
                    (new Journal())->log(
                        $doc->project_id,
                        $doc->stage,
                        $this->getCurrentUser()->id,
                        $doc->path === $path ? 'edited' : 'relinked',
                        $path,
                        $doc->id,
                    );
                });
                $this->Flash->success(__d('cde', 'Document details saved.'));

                return $this->redirect(['action' => 'document', $id, $doc->id]);
            } catch (StorageException $e) {
                $this->Flash->error($e->getMessage());
            }
        }
        $this->set(compact(
            'id',
            'doc',
            'stage',
            'discipline',
            'metadata',
            'editable',
            'people',
            'sources',
            'outputs',
            'references',
            'isExport',
            'rows',
            'names',
        ));
        $this->set([
            'project' => $this->project,
            'canApprove' => $this->role->managesFiles() || $this->role === CdeRole::Reviewer,
        ]);

        return null;
    }

    /**
     * Enforce stage, discipline and exclusions even for direct requests.
     */
    private function workingPath(string $code, mixed $path): string
    {
        $this->stage($code);
        if ($this->request->is('post')) {
            $this->requireActive($code);
        }
        if (!is_string($path) || !Register::workingFile($path) || !$this->permits($code, $path)) {
            throw new ForbiddenException();
        }

        return $path;
    }

    /**
     * Assign a permanent identifier without taking a snapshot.
     */
    public function register(string $id, string $code): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $path = $this->workingPath($code, $this->request->getData('path'));
        try {
            $root = $this->stageRoot($this->stage($code));
            $doc = (new FileStation())->run(function (FileStation $fs) use ($root, $id, $code, $path) {
                $fs->metadata($root . '/01_WIP/' . $path);

                return (new Workflow($fs, dirname($root)))->register($id, $code, $path, $this->getCurrentUser()->id);
            });
            $this->Flash->success(__d('cde', 'Document registered. No revision was created.'));

            return $this->redirect(['action' => 'document', $id, $doc->id]);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', $id, '?' => [
            'stage' => $code, 'folder' => dirname($path) === '.' ? '' : dirname($path),
        ]]);
    }

    /**
     * Explicit WIP submission. The temporary entity is never added to the export index.
     */
    public function submitWorking(string $id, string $stage): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $data = $this->request->getData();
        $path = $this->workingPath($stage, $data['path'] ?? null);
        $size = filter_var($data['size'] ?? null, FILTER_VALIDATE_INT);
        $mtime = filter_var($data['mtime'] ?? null, FILTER_VALIDATE_INT);
        if (!$size || $size < 1 || $mtime === false || $mtime < 0) {
            throw new ForbiddenException();
        }
        try {
            $entry = $this->fetchTable('Cde.Entries')->newEmptyEntity();
            $entry->patch(['project_id' => $id] + compact('stage', 'path', 'size', 'mtime'));
            $folder = $this->stage($stage);
            $root = dirname($this->stageRoot($folder));
            $reviewer = $this->reviewer($stage, false);
            (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->submit(
                $entry,
                $this->stages[$stage],
                is_string($data['purpose'] ?? null) ? trim($data['purpose']) : '',
                $this->getCurrentUser()->id,
                $reviewer,
                is_string($data['reissue'] ?? null) ? $data['reissue'] : null,
                true,
            ));
            $this->Flash->success(__d('cde', 'Revision submitted for review.'));

            return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => 'activity']]);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'index', $id, '?' => [
                'stage' => $stage, 'folder' => dirname($path) === '.' ? '' : dirname($path),
            ]]);
        }
    }

    /**
     * Submit a stable indexed export. Bind the form to the content the user selected.
     */
    public function submit(string $id, string $entryId): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $entry = $this->fetchTable('Cde.Entries')->find()->where([
            'id' => $entryId, 'project_id' => $id, 'is_folder' => false,
        ])->firstOrFail();
        $this->workingPath($entry->stage, $entry->path);
        if (!Register::isExport($entry->path, $this->stages[$entry->stage])) {
            throw new ForbiddenException();
        }
        $tab = 'exports';
        try {
            if (!$entry->ready || !$entry->checksum || $entry->checksum !== $this->request->getData('checksum')) {
                throw new StorageException(__d('cde', 'The export changed. Scan again before submitting.'));
            }
            $folder = $this->stage($entry->stage);
            $root = dirname($this->stageRoot($folder));
            $purpose = $this->request->getData('purpose');
            $reviewer = $this->reviewer($entry->stage, false);
            $reissue = $this->request->getData('reissue');
            (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->submit(
                $entry,
                $this->stages[$entry->stage],
                is_string($purpose) ? trim($purpose) : '',
                $this->getCurrentUser()->id,
                $reviewer,
                is_string($reissue) ? $reissue : null,
            ));
            $tab = 'activity';
            $this->Flash->success(__d('cde', 'Revision submitted for review.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $entry->stage, 'tab' => $tab]]);
    }

    /**
     * Resolve a submitted revision against the current membership and active layout.
     */
    private function revision(string $id, string $revisionId): EntityInterface
    {
        $this->openProject($id);
        $revision = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.id' => $revisionId, 'Documents.project_id' => $id])->firstOrFail();
        if (!$this->canReadRevision($revision)) {
            throw new ForbiddenException();
        }

        return $revision;
    }

    /**
     * Select only active reviewers with access to this project and stage.
     */
    private function reviewer(string $stage, bool $required): ?string
    {
        $id = $this->request->getData('reviewer_id', '');
        if (!$required && ($id === '' || $id === null)) {
            return null;
        }
        if (!is_string($id) || !isset($this->participants($stage)[$id])) {
            throw new StorageException(__d('cde', 'Choose an eligible reviewer for this stage.'));
        }

        return $id;
    }

    /**
     * Require an explanation for negative decisions. Never silently truncate a review.
     */
    private function reviewComment(EntityInterface $revision, bool $required): string
    {
        $version = $this->request->getData('review_version', '0');
        if ((!is_string($version) && !is_int($version)) || (string)$version !== (string)$revision->review_version) {
            throw new StorageException(__d('cde', 'Review changed. Reload and try again.'));
        }
        $text = $this->request->getData('comment', '');
        if (!is_string($text) || mb_strlen($text) > 4000 || ($required && trim($text) === '')) {
            throw new StorageException(__d('cde', 'Enter a review comment of up to 4000 characters.'));
        }

        return trim($text);
    }

    /**
     * The browser fetches bytes separately through the normal guarded download action.
     */
    public function preview(string $id, string $code): void
    {
        $this->request->allowMethod(['get']);
        $this->openProject($id);
        $path = $this->workingPath($code, $this->request->getQuery('path'));
        $query = ['path' => $path];
        if ($this->request->getQuery('from') === 'trash') {
            $query['trash'] = '1';
        }
        foreach (['size', 'mtime'] as $key) {
            $value = $this->request->getQuery($key);
            if (is_string($value) && ctype_digit($value)) {
                $query[$key] = $value;
            }
        }
        $this->modelLayers($code, $path);
        $this->set([
            'id' => $id, 'project' => $this->project, 'stage' => $code, 'path' => $path,
            'download' => ['action' => 'download', $id, $code, '?' => $query],
        ]);
    }

    /**
     * A receipt belongs to a publication recipient and is independent of the approval history.
     */
    public function acknowledge(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $actor = $this->getCurrentUser()->id;
        $doc = $revision->document;
        $queue = $this->fetchTable('Cde.Notifications');
        $notice = $queue->find()->contain(['ActivityLogs'])->where([
            'Notifications.user_id' => $actor, 'ActivityLogs.revision_id' => $revisionId,
            'ActivityLogs.action' => 'published', 'ActivityLogs.project_id' => $id,
        ])->first();
        if (!$notice || $doc->published !== $revision->number) {
            throw new ForbiddenException();
        }
        $queue->getConnection()->transactional(function () use ($queue, $notice, $actor, $doc, $revisionId): void {
            $changed = $queue->updateAll(
                ['acknowledged' => DateTime::now()],
                ['id' => $notice->id, 'acknowledged IS' => null],
            );
            if ($changed) {
                (new Journal())->log(
                    $doc->project_id,
                    $doc->stage,
                    $actor,
                    'acknowledged',
                    Workflow::destination($doc),
                    $doc->id,
                    $revisionId,
                );
            }
        });
        $this->Flash->success(__d('cde', 'Receipt acknowledged'));

        return $this->redirect(['action' => 'review', $id, $revisionId]);
    }

    /**
     * Read a specific submission. Keep internal comments out of read-only release views.
     */
    public function review(string $id, string $revisionId): void
    {
        $this->request->allowMethod(['get']);
        $revision = $this->revision($id, $revisionId);
        $doc = $revision->document;
        $stage = $doc->stage;
        $manager = $this->role->managesFiles();
        $userId = $this->getCurrentUser()->id;
        $internal = $this->permits($stage, $doc->path) ||
            ($this->role === CdeRole::Reviewer && $revision->reviewer_id === $userId);
        $events = [];
        $actors = [$revision->author_id, $revision->shared_by, $revision->published_by];
        if ($internal) {
            $actors[] = $revision->reviewer_id;
            $events = $this->fetchTable('Cde.ReviewEvents')->find()->where(['revision_id' => $revisionId])
                ->orderByAsc('id')->all()->toList();
            foreach ($events as $event) {
                array_push($actors, $event->actor_id, $event->reviewer_id);
            }
        }
        $receipts = [];
        $mine = null;
        if ($revision->published_at) {
            $query = $this->fetchTable('Cde.Notifications')->find()->contain(['ActivityLogs'])->where([
                'ActivityLogs.revision_id' => $revisionId, 'ActivityLogs.action' => 'published',
                'ActivityLogs.project_id' => $id,
            ]);
            if (!$manager) {
                $query->where(['Notifications.user_id' => $userId]);
            }
            foreach ($query as $item) {
                if ($manager) {
                    $receipts[] = $item;
                    $actors[] = $item->user_id;
                }
                if ($item->user_id === $userId && $doc->published === $revision->number) {
                    $mine = $item;
                }
            }
        }
        $this->set(compact('id', 'revision', 'doc', 'stage', 'internal', 'events', 'receipts', 'mine'));
        $active = StageLayout::active($this->stages[$stage]);
        $this->set('targets', $manager && Review::issued($revision) ? $this->transferTargets($stage) : []);
        $this->set('qr', $this->revisionQr($revision));
        $this->modelLayers($stage, $revision->storage_path, $revisionId);
        $canDecide = $active && Review::mine($revision, $this->role, $userId);
        $this->set([
            'project' => $this->project, 'names' => $this->names($actors),
            'download' => ['action' => 'snapshot', $id, $revisionId],
            'reviewers' => $active && $manager && Review::pending($revision) ? $this->participants($stage) : [],
            'canDecide' => $canDecide,
            'canPublishDirectly' => $canDecide && $manager && Review::publishable($revision, true),
            'canReview' => $manager || $this->role === CdeRole::Reviewer,
            'canPublish' => $active && $manager && Review::publishable($revision),
        ]);
    }

    /**
     * An assignment grants access to this revision only. Reassignment revokes the old grant.
     */
    public function decide(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $action = $this->request->getData('decision');
        if (in_array($action, ['shared', 'published'], true)) {
            return $this->authorizeRelease($id, $revisionId, $action, $action === 'published');
        }
        $revision = $this->revision($id, $revisionId);
        $actor = $this->getCurrentUser()->id;
        $this->requireActive($revision->document->stage);
        $assign = $action === 'assigned';
        if (
            !in_array($action, ['assigned', 'comment', 'returned', 'rejected'], true) ||
            ($assign ? !$this->role->managesFiles() : !Review::mine($revision, $this->role, $actor))
        ) {
            throw new ForbiddenException();
        }
        try {
            $comment = $this->reviewComment($revision, !$assign);
            $reviewer = $assign ? $this->reviewer($revision->document->stage, true) : null;
            (new Review())->decide($revision, $actor, $action, $comment, $reviewer);
            $this->Flash->success(__d('cde', 'Review saved.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'review', $id, $revisionId]);
    }

    /**
     * Explicit authorization for a specific revision and its recorded purpose.
     */
    public function release(string $id, string $revisionId, string $state): ?Response
    {
        $this->request->allowMethod(['post']);

        return $this->authorizeRelease($id, $revisionId, $state, false);
    }

    /**
     * A direct publication is both a review decision and a release. Enforce both permissions.
     */
    private function authorizeRelease(string $id, string $revisionId, string $state, bool $direct): ?Response
    {
        $revision = $this->revision($id, $revisionId);
        $actor = $this->getCurrentUser()->id;
        $deciding = $state === 'shared' || $direct;
        if (
            !in_array($state, ['shared', 'published'], true) ||
            ($state === 'published' && !$this->role->managesFiles()) ||
            ($deciding && !Review::mine($revision, $this->role, $actor))
        ) {
            throw new ForbiddenException();
        }
        $code = $revision->document->stage;
        $this->requireActive($code);
        try {
            $comment = $deciding ? $this->reviewComment($revision, false) : '';
            $folder = $this->stage($code);
            $root = dirname($this->stageRoot($folder));
            (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->release(
                $revision,
                $folder,
                $state,
                $actor,
                $comment,
                $this->request->getData('construction') === '1',
                $direct,
            ));
            $this->Flash->success(__d('cde', 'Revision authorized.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'review', $id, $revisionId]);
    }

    /**
     * @param resource $stream
     */
    private function attachment($stream, string $path, int $size): Response
    {
        return $this->response->withBody(new Stream($stream))
            ->withDownload(basename($path))
            ->withType('application/octet-stream')
            ->withLength($size)
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * Download a verified protected copy, even after WIP has moved or changed.
     */
    public function snapshot(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['get']);
        $revision = $this->revision($id, $revisionId);
        $code = $revision->document->stage;
        try {
            $root = dirname($this->stageRoot($this->stage($code)));
            $stream = (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->content($revision));

            (new Journal())->log(
                $id,
                $code,
                $this->getCurrentUser()->id,
                $this->transferAction(),
                Workflow::destination($revision->document),
                $revision->document_id,
                $revision->id,
            );

            return $this->attachment($stream, $revision->storage_path, $revision->size);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $code, 'tab' => 'activity']]);
        }
    }

    /**
     * Record the requested delivery mode, not a claim that the client finished reading.
     */
    private function transferAction(): string
    {
        return match ($this->request->getHeaderLine('X-CDE-Preview')) {
            'pdf' => 'preview', 'ifc' => 'model', default => 'download',
        };
    }

    /**
     * Serve a live WIP file without requiring an index entry.
     */
    public function download(string $id, string $code): ?Response
    {
        $this->request->allowMethod(['get']);
        $this->openProject($id);
        $path = $this->workingPath($code, $this->request->getQuery('path'));
        try {
            $source = $this->fileRoot($code, $this->request->getQuery('trash') === '1') . '/' . $path;
            [$stream, $size] = (new FileStation())->run(function (FileStation $fs) use ($source): array {
                $size = $this->request->getQuery('size');
                $mtime = $this->request->getQuery('mtime');
                if ($size === null && $mtime === null) {
                    // A register link identifies the current file, without a cached directory listing.
                    [$size, $mtime] = $fs->metadata($source);
                }

                return [$fs->download($source, (int)$size, (int)$mtime), (int)$size];
            });

            (new Journal())->log($id, $code, $this->getCurrentUser()->id, $this->transferAction(), $path);

            return $this->attachment($stream, $path, $size);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $code]]);
        }
    }
}
