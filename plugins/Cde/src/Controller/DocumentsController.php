<?php
declare(strict_types=1);

namespace Cde\Controller;

use App\AppPluginsEnum;
use App\Controller\AppController;
use App\Lib\PopplerTools;
use Cake\Cache\Cache;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cde\Lib\BcfExport;
use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\FileStation;
use Cde\Lib\ImagePreview;
use Cde\Lib\Issue;
use Cde\Lib\Journal;
use Cde\Lib\Location;
use Cde\Lib\ProjectActionsTrait;
use Cde\Lib\Register;
use Cde\Lib\Review;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Cde\Lib\Workflow;
use Laminas\Diactoros\Stream;
use Projects\Lib\CdeRole;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

class DocumentsController extends AppController
{
    use ProjectActionsTrait;
    use ProjectToolsTrait;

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
        /** @var \Projects\Model\Table\ProjectsTable $projects */
        $projects = $this->fetchTable('Projects.Projects');
        $this->project = $projects->get($id);
        $this->Authorization->authorize($this->project, 'view');
        $this->loadMembership(!$this->request->is(['get', 'head']));
    }

    /**
     * Managers can inspect the stage log. Everyone sees only their own still-accessible notices.
     * Use a stable cursor even when new activity arrives between requests.
     */
    private function feed(string $stage, bool $audit): void
    {
        [$events, $names, $next] = $this->activity($stage, $audit, $this->request->getQuery('before'));
        $this->set(compact('events', 'audit', 'next', 'names'));
    }

    /**
     * Mark only the displayed activity IDs for this recipient, leaving later arrivals unread.
     */
    public function seen(string $id, string $stage): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $this->stage($stage);
        $ids = $this->request->getData('activities');
        if (!is_string($ids) || !preg_match('/^\d+(,\d+){0,49}$/D', $ids)) {
            throw new ForbiddenException();
        }
        $events = $this->fetchTable('Cde.ActivityLogs')->find()->select(['id'])->where([
            'project_id' => $id, 'stage' => $stage, 'id IN' => explode(',', $ids),
        ]);
        $this->fetchTable('Cde.Notifications')->updateAll(['seen_at' => DateTime::now()], [
            'user_id' => $this->getCurrentUser()->id, 'activity_id IN' => $events, 'seen_at IS' => null,
        ]);
        if ($this->request->is('ajax')) {
            return $this->response->withStatus(204);
        }

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => 'notifications']]);
    }

    /**
     * Search the project's accessible snapshots across stages, including superseded revisions.
     */
    private function annotationList(bool $countOnly): void
    {
        $table = $this->fetchTable('Cde.ReviewEvents');
        $sources = $table->find()->select(['revision_id'])->where(['action' => 'comment']);
        $query = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])->where([
            'Documents.project_id' => $this->project->id, 'Documents.stage IN' => array_keys($this->stages),
            'Revisions.id IN' => $sources,
        ]);
        if ($countOnly) {
            $query->select([
                'Revisions.id', 'Revisions.number', 'Revisions.reviewer_id', 'Revisions.purpose_code',
                'Revisions.suitability', 'Revisions.published_at', 'Revisions.published_by', 'Revisions.review_result',
                'Documents.stage', 'Documents.path', 'Documents.published', 'Documents.shared',
            ]);
        }
        $revisions = $files = [];
        foreach ($query as $revision) {
            if ($this->canReadRevision($revision)) {
                $revisions[$revision->id] = $revision;
                if (!$countOnly) {
                    $files[$revision->id] = DocumentMetadata::label(DocumentMetadata::submitted($revision));
                }
            }
        }
        $threads = $table->discussions(array_keys($revisions), $countOnly);
        $open = array_filter($threads, static fn($thread) => !$thread->resolved);
        $this->set('openCount', count($open));
        if ($countOnly) {
            $this->set('noteCounts', array_count_values(array_column($open, 'revision_id')));

            return;
        }
        $actors = array_column($threads, 'actor_id');
        foreach ($threads as $thread) {
            foreach ($thread->replies as $reply) {
                $actors[] = $reply->actor_id;
            }
        }
        $names = $this->names($actors);
        $filters = ['q' => '', 'phase' => '', 'status' => 'open'];
        foreach ($filters as $key => $default) {
            $value = $this->request->getQuery($key);
            $filters[$key] = is_string($value) ? trim($value) : $default;
        }
        $matches = [];
        foreach ($threads as $thread) {
            $revision = $revisions[$thread->revision_id];
            $replyAuthors = array_map(fn($reply) => $names[$reply->actor_id] ?? '', $thread->replies);
            $search = [
                $files[$revision->id], basename($revision->storage_path), sprintf('R%02d', $revision->number),
                $names[$thread->actor_id] ?? '', $thread->comment, ...array_column($thread->replies, 'comment'),
                ...$replyAuthors,
            ];
            if (
                ($filters['phase'] !== '' && $revision->document->stage !== $filters['phase']) ||
                ($filters['status'] !== '' && $filters['status'] !== ($thread->resolved ? 'resolved' : 'open')) ||
                ($filters['q'] !== '' && mb_stripos(implode(' ', $search), $filters['q']) === false)
            ) {
                continue;
            }
            $matches[] = $thread;
        }
        usort($matches, static fn($a, $b) => $b->last_event <=> $a->last_event);
        $total = count($matches);
        $page = $this->request->getQuery('page');
        $page = max(1, min((int)ceil($total / 50), is_string($page) ? (int)$page : 1));
        $matches = array_slice($matches, ($page - 1) * 50, 50);
        $this->set(compact('matches', 'total', 'page', 'revisions', 'files', 'filters', 'names'));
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
        $stage = is_string($stage) && isset($this->stages[$stage]) ? $stage : array_key_first($this->stages);
        $unseen = $stage && $this->space && $this->viewBuilder()->isAutoLayoutEnabled()
            ? $this->activity($stage, false, null, true)[0] : [];
        $this->set([
            'projects' => $this->accessibleProjects(),
            'stages' => $this->stages,
            'space' => $this->space,
            'role' => $this->role,
            'memberDiscipline' => $this->discipline,
            'readOnly' => !$this->project->active || (is_string($stage) && isset($this->stages[$stage]) &&
                !StageLayout::active($this->stages[$stage])),
            'stage' => $stage, 'unseen' => $unseen,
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
            'overview', 'storage', 'notifications', 'audit', 'published', 'site', 'annotations' => $tab,
            'exports' => $canWork ? 'catalog' : $landing,
            'documents', 'models', 'trash' => $canWork ? $tab : $landing,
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
            // History and archive need superseded revisions. Other views need current pointers
            // and the latest review for the navigation counter.
            if (!in_array($tab, ['archive', 'activity', 'catalog'], true)) {
                $pointers = ['Revisions.number = Documents.latest'];
                if (in_array($tab, ['documents', 'models', 'shared'], true)) {
                    $pointers[] = 'Revisions.number = Documents.shared';
                }
                if (in_array($tab, ['documents', 'models', 'published', 'site'], true)) {
                    $pointers[] = 'Revisions.number = Documents.published';
                }
                $revisions->where(['OR' => $pointers]);
            }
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
            if ($canWork && in_array($tab, ['documents', 'models', 'catalog'], true)) {
                foreach ($this->fetchTable('Cde.Documents')->find()->where($scope) as $document) {
                    if ($this->permits($stage, $document->path)) {
                        $documents[$document->path] = $document;
                    }
                }
            }
            if ($canWork && $tab === 'catalog') {
                $matches = $scanFailures = [];
                $layout = $this->stages[$stage];
                foreach ($this->fetchTable('Cde.Entries')->find()->where($scope) as $entry) {
                    if (
                        !$this->permits($stage, $entry->path) || !Register::isExport($entry->path, $layout) ||
                        $entry->is_folder || !Register::workingFile($entry->path)
                    ) {
                        continue;
                    }
                    if ($entry->read_failed) {
                        $scanFailures[] = $entry->path;
                    }
                    if ($entry->ready && $entry->checksum && !isset($documents[$entry->path])) {
                        $key = Register::matchKey($stage, $layout, $entry->path, $entry->checksum);
                        $matches[$key][] = $entry->path;
                    }
                    if (isset($documents[$entry->path])) {
                        $exports[$entry->path] = $entry;
                    }
                }
                $suggestions = [];
                foreach ($documents as $doc) {
                    $last = $latest[$doc->id] ?? null;
                    if ($last && !isset($exports[$doc->path]) && Register::isExport($doc->path, $layout)) {
                        $key = Register::matchKey($stage, $layout, $doc->path, $last->checksum);
                        $suggestions[$doc->id] = $matches[$key] ?? [];
                    }
                }
                $this->set(compact('scanFailures', 'suggestions'));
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
                    [$folder, $visible] = (new FileStation())->run(function (FileStation $fs) use (
                        $location,
                        $root,
                        $stage,
                        $folder,
                        $recursive,
                    ): array {
                        $register = new Register($fs, $location);
                        $layout = $this->stages[$stage];
                        $items = $register->browse($root, $layout, $folder, $recursive);
                        if (!$recursive && $folder === '') {
                            $folders = array_filter($items, function ($item) use ($stage) {
                                return $item->is_folder && $this->permits($stage, $item->path, true);
                            });
                            if (count($folders) === 1) {
                                $folder = reset($folders)->path;
                                $items = $register->browse($root, $layout, $folder, false);
                            }
                        }

                        return [$folder, $items];
                    });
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
        $reviewers = $stage && $canWork && in_array($tab, ['documents', 'models', 'catalog'], true)
            ? $this->participants($stage) : [];
        $this->set(compact('reviews', 'reviewers'));
        if (in_array($tab, ['audit', 'notifications'], true) && $stage !== null) {
            $this->feed($stage, $tab === 'audit');
        }
        if ($stage !== null) {
            $this->annotationList($tab !== 'annotations');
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
        $lists = ['catalog', 'activity', 'archive', 'shared', 'published', 'reviews'];
        if ($stage !== null && ($site || in_array($tab, $lists, true))) {
            $layout = $this->stages[$stage];
            $filters = array_fill_keys(['q', 'state', 'discipline', 'type', 'purpose'], '');
            if ($tab !== 'reviews') {
                $fields = array_keys($filters);
                if (!$site && in_array($tab, ['shared', 'published'], true)) {
                    $fields = array_diff($fields, ['state']);
                }
                foreach ($fields as $key) {
                    $value = $this->request->getQuery($key);
                    $filters[$key] = is_string($value) ? $value : '';
                }
                $this->set('filters', $filters);
            }
            if ($tab === 'catalog') {
                $catalog = DocumentCatalog::rows(
                    $documents,
                    $history,
                    $layout,
                    $filters['state'],
                    $exports,
                    $this->space?->scanned !== null,
                );
                $names = $this->names(array_map(static fn($row) => $row['metadata']['responsible_id'], $catalog));
                $catalog = DocumentCatalog::filter($catalog, $filters, $names);
                $conflicts = DocumentCatalog::conflicts($documents, $layout);
                $this->set(compact('catalog', 'names', 'conflicts'));
            } else {
                $actors = [];
                foreach ($rows as $revision) {
                    $actors[] = $revision->document_metadata['responsible_id'] ?? null;
                    if (!$site) {
                        array_push($actors, $revision->author_id, $revision->shared_by, $revision->published_by);
                    }
                }
                $names = $this->names($actors);
                if (!$site || array_diff($filters, [''])) {
                    $rows = DocumentCatalog::filter(DocumentCatalog::revisionRows($rows, $layout), $filters, $names);
                    if ($site) {
                        $rows = array_column($rows, 'revision');
                    }
                }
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
        if (!$this->project->active) {
            throw new ForbiddenException();
        }
        $version = $this->settingsVersion();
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
                    $independent = $this->request->getData('independent_review', (int)$space?->independent_review);
                    $independent = (string)$independent === '1';
                    if ($space) {
                        $register->updateStages($space, $codes, (array)$selection, $statuses, $independent);
                    } else {
                        $folder = (string)$this->request->getData('folder');
                        $register->link($id, $folder, $codes, $selection, $statuses, $independent);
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
            $permissions = $this->permissionPlan();
            ['rows' => $rows, 'plan' => $plan, 'ready' => $ready, 'space' => $space] = $permissions;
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
        $this->set($permissions);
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
                ->setExportFolder($this->linkedSpace(), $code, $path, $enabled === '1'));
            $this->Flash->success($enabled === '1'
                ? __d('cde', 'Export folder added. Stable files will appear in the register.')
                : __d('cde', 'Export folder removed. Files and revisions are unchanged.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        $back = in_array($this->request->getQuery('from'), ['exports', 'catalog'], true)
            ? ['tab' => 'catalog']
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
        // Invalidate a scan already in flight so it cannot clear this new request.
        $this->fetchTable('Cde.Spaces')->updateAll([
            'scan_requested' => true, 'generation' => new QueryExpression('generation + 1'),
        ], ['project_id' => $id]);
        $this->Flash->success(__d('cde', 'Full export scan queued for the next scheduled run.'));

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
            $this->moveWorking($code, $path, $size, $mtime, $restore);
            $this->Flash->success($restore ? __d('cde', 'Restored to WIP') : __d('cde', 'Moved to Trash'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }
        $back = match ($data['from'] ?? '') {
            'exports' => ['tab' => 'catalog'],
            'models', 'trash' => ['tab' => $data['from']],
            'all' => ['tab' => 'documents', 'all' => 1],
            default => ['tab' => 'documents', 'folder' => dirname($path) === '.' ? '' : dirname($path)],
        };

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $code] + $back]);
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
        $proposed = $this->request->getQuery('relink');
        if (
            !$editable || !is_string($proposed) || !$this->permits($stage, $proposed) || !$rows ||
            !$this->fetchTable('Cde.Entries')->exists([
                'project_id' => $id, 'stage' => $stage, 'path_key' => hash('sha256', $stage . '/' . $proposed),
                'ready' => true, 'checksum' => $rows[0]->checksum,
            ])
        ) {
            $proposed = null;
        }
        $this->set('proposed', $proposed);
        $metadata = $editable ? DocumentMetadata::current($doc) : DocumentMetadata::submitted($rows[0]);
        if ($this->role->managesFiles() && $editable && $doc->shared) {
            $this->set('sharedRevision', array_find($rows, fn($row) => $row->number === $doc->shared));
            $this->set('publicToken', $table::publicToken($doc));
            $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store'));
        }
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
                $values = DocumentMetadata::validate($data, $people, $sources, $references, $metadata);
                $path = $this->relinkPath($doc, $data['path'] ?? $doc->path, $layout, $discipline);
                $this->saveDetails($doc, $values, $path);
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
     * Public access is a separate, explicit grant by a project manager.
     */
    public function publicLink(string $id, string $revisionId, string $operation): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $this->requireActive($revision->document->stage);
        if (!$this->role->managesFiles() || !in_array($operation, ['create', 'revoke'], true)) {
            throw new ForbiddenException();
        }
        /** @var \Cde\Model\Table\DocumentsTable $table */
        $table = $this->fetchTable('Cde.Documents');
        $create = $operation === 'create';
        if ($table->changePublicLink($revision, $create, $this->getCurrentUser()->id)) {
            $this->Flash->success($create ? __d('cde', 'Public link created') : __d('cde', 'Public link revoked'));
        } else {
            $this->Flash->error(__d('cde', 'Document changed. Reload and try again.'));
        }

        return $this->redirect(['action' => 'document', $id, $revision->document_id, '#' => 'public-link']);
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
            $reviewer = $this->reviewer($stage, false, $this->request->getData('reviewer_id'));
            $revision = (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->submit(
                $entry,
                $this->stages[$stage],
                is_string($data['purpose'] ?? null) ? trim($data['purpose']) : '',
                $this->getCurrentUser()->id,
                $reviewer,
                is_string($data['reissue'] ?? null) ? $data['reissue'] : null,
                true,
            ));
            $this->Flash->success(__d('cde', 'Revision submitted for review.'));

            return $this->redirect(['action' => 'review', $id, $revision->id]);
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
        try {
            if (!$entry->ready || !$entry->checksum || $entry->checksum !== $this->request->getData('checksum')) {
                throw new StorageException(__d('cde', 'The export changed. Scan again before submitting.'));
            }
            $folder = $this->stage($entry->stage);
            $root = dirname($this->stageRoot($folder));
            $purpose = $this->request->getData('purpose');
            $reviewer = $this->reviewer($entry->stage, false, $this->request->getData('reviewer_id'));
            $reissue = $this->request->getData('reissue');
            $revision = (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->submit(
                $entry,
                $this->stages[$entry->stage],
                is_string($purpose) ? trim($purpose) : '',
                $this->getCurrentUser()->id,
                $reviewer,
                is_string($reissue) ? $reissue : null,
            ));
            $this->Flash->success(__d('cde', 'Revision submitted for review.'));

            return $this->redirect(['action' => 'review', $id, $revision->id]);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $entry->stage, 'tab' => 'catalog']]);
        }
    }

    /**
     * Resolve a submitted revision against the current membership and active layout.
     */
    private function revision(string $id, string $revisionId): EntityInterface
    {
        $this->openProject($id);

        return $this->readableRevision($revisionId);
    }

    /**
     * Bind the signed form and the preview download to the same working file version.
     * Register rows without a scan request this form only when the user expands the action.
     */
    private function workingSubmission(string $stage, array &$query): ?array
    {
        if (isset($query['trash']) || !$this->project->active || !StageLayout::active($this->stages[$stage])) {
            return null;
        }
        $path = $query['path'];
        $key = ['project_id' => $this->project->id, 'path_key' => hash('sha256', $stage . '/' . $path)];
        $doc = $this->fetchTable('Cde.Documents')->find()->where($key)->first();
        $last = $doc?->latest ? $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.document_id' => $doc->id, 'Revisions.number' => $doc->latest])->firstOrFail() : null;
        if (!isset($query['size'], $query['mtime'])) {
            $source = $this->fileRoot($stage, false) . '/' . $path;
            [$query['size'], $query['mtime']] = (new FileStation())->run(fn($fs) => $fs->metadata($source));
        }
        $size = (int)$query['size'];
        $mtime = (int)$query['mtime'];
        $unchanged = $last && $last->size === $size && $last->mtime === $mtime;
        $entry = null;
        if (Register::isExport($path, $this->stages[$stage])) {
            $entry = $this->fetchTable('Cde.Entries')->find()->where($key + ['is_folder' => false])->first();
            if (
                $entry && (!$entry->ready || $entry->read_failed || !$entry->checksum ||
                $entry->size !== $size || $entry->mtime !== $mtime)
            ) {
                return null;
            }
            if ($entry && $last) {
                $unchanged = $last->checksum === $entry->checksum;
            }
        }
        if ($size < 1 || ($unchanged && !Review::canResubmit($last, $doc))) {
            return null;
        }
        $item = $entry ?? (object)compact('path', 'size', 'mtime');

        return compact('item', 'last') + ['direct' => !$entry, 'reviewers' => $this->participants($stage)];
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
        $formOnly = $this->request->getQuery('submission') === '1';
        try {
            $submission = $this->workingSubmission($code, $query);
        } catch (StorageException $e) {
            // A metadata failure must not block opening the preview or download link.
            $submission = null;
        }
        $this->set(compact('submission'));
        if ($formOnly) {
            if (!$submission) {
                throw new NotFoundException();
            }
            $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
            $this->viewBuilder()->disableAutoLayout()->setTemplate('submission');
            $this->set(['id' => $id, 'stage' => $code]);

            return;
        }
        $this->modelLayers($code, $path);
        $this->set([
            'id' => $id, 'project' => $this->project, 'stage' => $code, 'path' => $path,
            'download' => ['action' => 'download', $id, $code, '?' => $query],
        ]);
    }

    /**
     * Register rows without a working copy preview the exact readable snapshot.
     */
    public function previewRevision(string $id, string $revisionId): void
    {
        $this->request->allowMethod(['get']);
        $revision = $this->revision($id, $revisionId);
        $doc = $revision->document;
        $stage = $doc->stage;
        $events = $this->fetchTable('Cde.ReviewEvents')->find()->select(['action'])
            ->where(['revision_id' => $revisionId, 'action IN' => ['revoked', 'unshared']])->all()->toList();
        $this->set(compact('id', 'revision', 'doc', 'stage', 'events') + [
            'project' => $this->project,
            'download' => ['action' => 'snapshot', $id, $revisionId],
        ]);
        $this->modelLayers($stage, $revision->storage_path, $revision->checksum);
    }

    /**
     * A receipt belongs to a publication recipient and is independent of the approval history.
     */
    public function acknowledge(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $this->acknowledgeRevision($revision);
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
        $this->set($this->reviewDetails($revision) + compact('id', 'revision', 'doc', 'stage') + [
            'project' => $this->project,
            'download' => ['action' => 'snapshot', $id, $revisionId],
            'qr' => $this->revisionQr($revision),
        ]);
        $this->modelLayers($stage, $revision->storage_path, $revision->checksum);
    }

    /**
     * Respond to a specific comment without granting decision or publication rights.
     */
    public function discuss(string $id, string $revisionId, string $note, string $operation): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $this->requireActive($revision->document->stage);
        if (!$this->reviewParticipant($revision) || !ctype_digit($note)) {
            throw new ForbiddenException();
        }
        $action = match ($operation) {
            'reply' => 'note_reply', 'resolve' => 'note_resolved', 'reopen' => 'note_reopened',
            default => throw new ForbiddenException(),
        };
        try {
            $text = $this->reviewComment($revision, $operation === 'reply', $this->request->getData());
            (new Review())->discuss(
                $revision,
                $this->getCurrentUser()->id,
                (int)$note,
                $action,
                $operation === 'reply' ? $text : '',
            );
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'review', $id, $revisionId, '?' => ['note' => $note]]);
    }

    /**
     * Only the internal review audience can export comments or their marked snapshots.
     */
    public function bcf(string $id, string $revisionId): Response
    {
        $this->request->allowMethod(['get']);
        $revision = $this->revision($id, $revisionId);
        $details = $this->reviewDetails($revision);
        if (!$details['internal']) {
            throw new ForbiddenException();
        }
        $notes = $details['notes'];
        if (!$notes) {
            throw new NotFoundException();
        }
        $events = $this->fetchTable('Cde.ReviewEvents')->withSnapshots($revisionId, $notes);
        $body = BcfExport::archive($revision, $events, $details['names']);

        $name = pathinfo($revision->storage_path, PATHINFO_FILENAME);

        return $this->response->withBody($body)->withType('application/zip')
            ->withDownload(sprintf('%s-R%02d.bcfzip', $name, $revision->number))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * An assignment grants access to this revision only. Reassignment revokes the old grant.
     */
    public function decide(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $action = $this->request->getData('decision');
        $annotation = $this->request->getData('annotation') !== null;
        if ($action !== 'comment' && $annotation) {
            throw new ForbiddenException();
        }
        if (in_array($action, ['shared', 'published'], true)) {
            return $this->authorizeRelease($id, $revisionId, $action, $action === 'published');
        }
        $revision = $this->revision($id, $revisionId);
        try {
            $this->decideReview($revision, $this->request->getData());
            if ($annotation && $this->request->is('ajax')) {
                return $this->response->withStatus(204);
            }
            $this->Flash->success(__d('cde', 'Review saved.'));
        } catch (StorageException $e) {
            if ($annotation && $this->request->is('ajax')) {
                return $this->response->withStatus(422)->withType('text/plain')->withStringBody($e->getMessage());
            }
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
        try {
            $this->releaseRevision($revision, $state, $direct, $this->request->getData());
            $this->Flash->success(__d('cde', 'Revision authorized.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'review', $id, $revisionId]);
    }

    /**
     * Withdraw only the channel and revision shown on the signed form.
     */
    public function withdraw(string $id, string $revisionId, string $state): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        try {
            $removed = $this->withdrawRevision($revision, $state, $this->request->getData());
            if ($removed) {
                $this->Flash->success($state === 'shared'
                    ? __d('cde', 'Withdrawn from Shared') : __d('cde', 'Publication revoked'));
            } else {
                $this->Flash->error(__d('cde', 'Withdrawn in CDE. Check the copy in File Station immediately.'));
            }
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'review', $id, $revisionId]);
    }

    /**
     * A short-lived ticket binds the rendered frame to a user, project and verified IFC version.
     */
    public function capture(string $id): Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $cache = Cache::pool('cde_thumbnails');
        $ticket = $this->request->getData('ticket');
        if (!is_string($ticket) || !preg_match('/^[a-f0-9]{48}$/D', $ticket)) {
            throw new ForbiddenException();
        }
        $grant = $cache->get('capture_' . $ticket);
        if (!$grant || $grant['user'] !== $this->getCurrentUser()->id || $grant['project'] !== $id) {
            throw new ForbiddenException();
        }
        $file = $this->request->getUploadedFile('image');
        if (!$file || $file->getError() !== UPLOAD_ERR_OK || !$file->getSize() || $file->getSize() > 1048576) {
            return $this->response->withStatus(400);
        }
        try {
            $png = ImagePreview::capture((string)$file->getStream());
        } catch (RuntimeException) {
            return $this->response->withStatus(400);
        }
        $cache->delete('capture_' . $ticket);
        $cache->set($grant['key'], $png);

        return $this->response->withStatus(204);
    }

    /**
     * Check the cache only after authorization. Defer the full download until needed.
     *
     * @param callable(): resource $download
     */
    private function attachment(
        string $path,
        int $size,
        int|string $version,
        callable $download,
    ): Response {
        $response = $this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $thumbnail = $this->request->getHeaderLine('X-CDE-Preview') === 'thumbnail';
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $model = in_array($extension, ['ifc', 'ifczip'], true);
        $viewer = $model && $this->request->getHeaderLine('X-CDE-Preview') === 'ifc';
        if ($model && $thumbnail) {
            $cache = Cache::pool('cde_thumbnails');
            $checksum = is_int($version) ? $cache->get($this->modelCacheKey([$path, $size, $version])) : $version;
            $png = $checksum ? $cache->get($this->modelCacheKey([$checksum])) : null;

            return $png ? $response->withType('png')->withStringBody($png) : $response->withStatus(204);
        }
        if ($thumbnail && ($extension === 'pdf' || ImagePreview::supports($path))) {
            $cache = Cache::pool('cde_thumbnails');
            $key = hash('sha256', $this->project->id . "\0" . $this->linkedSpace()->location_key . "\0" . $path);
            $cached = $cache->get($key);
            if (($cached['version'] ?? null) === [$size, $version]) {
                return $response->withType('png')->withStringBody($cached['png']);
            }

            $stream = $download();
            try {
                $png = $extension === 'pdf'
                    ? (new PopplerTools())->thumbnail($stream) : ImagePreview::thumbnail($stream, $size);
                $cache->set($key, ['version' => [$size, $version], 'png' => $png]);

                return $response->withType('png')->withStringBody($png);
            } catch (RuntimeException) {
                // Fall back to the browser decoder or PDF.js.
                rewind($stream);
            }
        } else {
            $stream = $download();
        }

        if ($viewer) {
            $checksum = $version;
            if (is_int($version)) {
                $checksum = FileStation::checksum($stream, $size);
                $response = $response->withHeader('X-CDE-Checksum', $checksum);
            }
            if ($this->request->getHeaderLine('X-CDE-Capture') === '1' && function_exists('imagecreatefromstring')) {
                $cache = Cache::pool('cde_thumbnails');
                if (is_int($version)) {
                    $cache->set($this->modelCacheKey([$path, $size, $version]), $checksum);
                }
                $key = $this->modelCacheKey([$checksum]);
                if (!$cache->has($key)) {
                    $ticket = bin2hex(random_bytes(24));
                    $cache->set('capture_' . $ticket, [
                        'user' => $this->getCurrentUser()->id, 'project' => $this->project->id, 'key' => $key,
                    ], 600);
                    $response = $response->withHeader('X-CDE-Capture', $ticket);
                }
            }
        }

        return $response->withBody(new Stream($stream))
            ->withDownload(basename($path))
            ->withType('application/octet-stream')
            ->withLength($size);
    }

    /**
     * Share the still for identical WIP and revision bytes, only within the capturing user's project.
     */
    private function modelCacheKey(array $source): string
    {
        return 'ifc_' . hash('sha256', serialize([
            $this->getCurrentUser()->id, $this->project->id, $this->linkedSpace()->location_key, $source,
        ]));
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
            $response = $this->attachment(
                $revision->storage_path,
                $revision->size,
                $revision->checksum,
                fn() => (new FileStation())->run(fn(FileStation $fs) => (new Workflow($fs, $root))->content($revision)),
            );
            if ($response->getStatusCode() === 204) {
                return $response;
            }

            (new Journal())->log(
                $id,
                $code,
                $this->getCurrentUser()->id,
                $this->transferAction(),
                Workflow::destination($revision->document),
                $revision->document_id,
                $revision->id,
            );

            return $response;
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
            'pdf', 'image' => 'preview',
            'thumbnail' => 'thumbnail',
            'ifc' => 'model',
            default => 'download',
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
            $response = (new FileStation())->run(function (FileStation $fs) use ($source): Response {
                $size = $this->request->getQuery('size');
                $mtime = $this->request->getQuery('mtime');
                $thumbnail = $this->request->getHeaderLine('X-CDE-Preview') === 'thumbnail';
                if ($thumbnail || ($size === null && $mtime === null)) {
                    // Never use client-supplied metadata to validate a cached thumbnail.
                    [$size, $mtime] = $fs->metadata($source);
                }

                return $this->attachment(
                    $source,
                    (int)$size,
                    (int)$mtime,
                    fn() => $fs->download($source, (int)$size, (int)$mtime),
                );
            });

            if ($response->getStatusCode() !== 204) {
                (new Journal())->log($id, $code, $this->getCurrentUser()->id, $this->transferAction(), $path);
            }

            return $response;
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $code]]);
        }
    }
}
