<?php
declare(strict_types=1);

namespace Cde\Lib;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Projects\Lib\CdeRole;
use Projects\Model\Entity\Project;

/**
 * Portal and MCP both resolve membership after the project view policy has authorized the actor.
 */
trait ProjectAccessTrait
{
    private Project $project;
    private CdeRole $role;
    private ?string $discipline = null;
    private ?EntityInterface $space;
    private array $stages = [];
    private bool $writing;

    /**
     * Reload the current assignment and stage restrictions after project authorization.
     */
    private function loadMembership(bool $writing): void
    {
        $this->writing = $writing;
        $id = $this->project->id;
        $user = $this->getCurrentUser();
        if (!$this->project->active && $writing) {
            throw new ForbiddenException();
        }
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
     * Resolve only WIP or its protected mirror, never a caller-supplied root.
     */
    private function fileRoot(string $stage, bool $trash): string
    {
        $folder = $this->stage($stage);
        $root = $this->stageRoot($folder);

        return $trash ? dirname($root) . '/_CDE_STORAGE/_TRASH/' . $folder : $root . '/01_WIP';
    }

    /**
     * File operations require a linked project folder.
     */
    private function linkedSpace(): EntityInterface
    {
        return $this->space ?? throw new NotFoundException();
    }

    /**
     * Build the remote path from the saved project and stage mapping.
     */
    private function stageRoot(string $stage): string
    {
        $location = new Location($this->project->owner_id);

        return $location->project($this->linkedSpace()) . '/' . $stage;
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
     * Enforce stage, discipline and exclusions even for direct requests.
     */
    private function workingPath(string $code, mixed $path): string
    {
        $this->stage($code);
        if ($this->writing) {
            $this->requireActive($code);
        }
        if (!is_string($path) || !Register::workingFile($path) || !$this->permits($code, $path)) {
            throw new ForbiddenException();
        }

        return $path;
    }

    /**
     * Resolve a submitted revision against the current membership and active layout.
     */
    private function readableRevision(string $revisionId): EntityInterface
    {
        $id = $this->project->id;
        $revision = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.id' => $revisionId, 'Documents.project_id' => $id])->firstOrFail();
        if (!$this->canReadRevision($revision)) {
            throw new ForbiddenException();
        }

        return $revision;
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
     * Managers can inspect the stage log. Everyone sees only their own still-accessible notices.
     * Use a stable cursor even when new activity arrives between requests.
     */
    private function activity(string $stage, bool $audit, mixed $cursor, bool $unseenOnly = false): array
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
            if ($unseenOnly) {
                $mine->where(['seen_at IS' => null]);
            }
            $query->where(['ActivityLogs.id IN' => $mine]);
        }
        if (is_string($cursor) && ctype_digit($cursor)) {
            $query->where(['ActivityLogs.id <' => (int)$cursor]);
        }
        $events = $actors = [];
        $next = null;
        $batch = $unseenOnly ? $query->disableBufferedResults() : $query->limit(51)->all()->toList();
        if (!$unseenOnly && count($batch) > 50) {
            array_pop($batch);
            $next = $batch[49]->id;
        }
        foreach ($batch as $event) {
            $r = $event->revision;
            $withdrawal = Audience::withdrawal($event->action);
            if (
                $r && !$this->canReadRevision($r) &&
                (!$withdrawal || !StageLayout::allows($this->stages[$stage], $r->document->path, false))
            ) {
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
            if ($unseenOnly) {
                $events[] = $event->id;
            } else {
                $events[] = $event;
                $actors[] = $event->actor_id;
            }
        }

        return [$events, $this->names($actors), $next];
    }

    /**
     * Allow a site user to verify an obsolete print without granting access to the snapshot.
     */
    private function printedIssue(string $revisionId): array
    {
        $id = $this->project->id;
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
        $revoked = $this->fetchTable('Cde.ReviewEvents')->exists([
            'revision_id' => $revisionId, 'action' => 'revoked',
        ]);

        return compact('printed', 'current', 'canRead', 'revoked');
    }

    /**
     * Bind setup changes to the complete saved configuration.
     */
    private function settingsVersion(): string
    {
        $space = $this->space;
        $settings = $this->stages;
        if ($space?->disabled_stages || $space?->independent_review) {
            $settings = [$settings, $space->disabled_stages, $space->independent_review];
        }

        return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    }

    /**
     * Check the most recent NAS report against the exact project permission plan.
     */
    private function permissionPlan(): array
    {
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

        return compact('path', 'rows', 'configured', 'fresh', 'report', 'ready', 'plan', 'space');
    }
}
