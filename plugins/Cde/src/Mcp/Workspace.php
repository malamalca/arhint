<?php
declare(strict_types=1);

namespace Cde\Mcp;

use App\Mcp\Exception\ToolException;
use App\Model\Entity\User;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\Issue;
use Cde\Lib\ProjectActionsTrait;
use Cde\Lib\Review;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Cde\Lib\Workflow;
use Projects\Lib\CdeRole;
use Projects\Policy\ProjectPolicy;
use Projects\Policy\ProjectsTablePolicy;

/**
 * One user and one project per call. Only explicitly selected fields leave the portal.
 */
final class Workspace
{
    use LocatorAwareTrait;
    use ProjectActionsTrait;
    use FileToolsTrait;
    use SettingsToolsTrait;

    /**
     * Keep the grant owner and execution mode local to one invocation.
     */
    public function __construct(private User $user, bool $writing, private bool $preview)
    {
        $this->writing = $writing;
    }

    /**
     * Provide the same actor to shared project operations as in the portal.
     */
    private function getCurrentUser(): User
    {
        return $this->user;
    }

    /**
     * Resolve the project through the same view policy before selecting an operation.
     */
    public function run(string $name, array $args): array
    {
        $projects = $this->fetchTable('Projects.Projects');
        if ($name === 'list_cde_projects') {
            $linked = $this->fetchTable('Cde.Spaces')->find()->select(['project_id']);
            $query = (new ProjectsTablePolicy())->scopeIndex($this->user, $projects->find())
                ->where(['Projects.id IN' => $linked])->orderByDesc('no')->orderByAsc('Projects.id');
            if (!$this->user->hasRole('admin')) {
                $members = $this->fetchTable('Projects.ProjectsUsers')->find()->select(['project_id'])
                    ->where(['user_id' => $this->user->id, 'cde_role IN' => array_column(CdeRole::cases(), 'value')]);
                $query->where(['Projects.id IN' => $members]);
            }
            $rows = [];
            foreach ($query as $item) {
                $rows[] = ['project_id' => $item->id] + $item->extract(['no', 'title', 'active']);
            }

            return $this->page($rows, $args);
        }

        $this->project = $projects->get($args['project_id']);
        if (!(new ProjectPolicy())->canView($this->user, $this->project)) {
            throw new ForbiddenException();
        }
        $this->loadMembership($this->writing);
        $stage = $args['stage'] ?? null;
        if ($stage !== null) {
            $this->stage($stage);
        }

        return match ($name) {
            'get_cde_project' => $this->overview(),
            'list_cde_activity' => $this->feed($stage, $args),
            'list_cde_files' => $this->files($stage, $args),
            'list_cde_exports' => $this->page($this->exports($stage), $args),
            'list_cde_documents', 'list_cde_revisions' => $this->catalog($stage, $name, $args),
            'get_cde_document', 'update_cde_document' => $this->document($args),
            'check_cde_issue' => $this->checkIssue($args['revision_id']),
            'read_cde_file', 'read_cde_revision' => $this->readFile($args),
            'submit_cde_file', 'submit_cde_export' => $this->submit($args),
            'upload_cde_file', 'register_cde_document', 'move_cde_file', 'set_cde_export_folder'
                => $this->workingFile($name, $args),
            'get_cde_revision', 'review_cde_revision', 'share_cde_revision', 'publish_cde_revision',
            'withdraw_cde_revision', 'acknowledge_cde_revision', 'transfer_cde_revision'
                => $this->revision($name, $args),
            default => $this->settings($name, $args),
        };
    }

    /**
     * Filter and page the permitted results only.
     */
    private function page(array $rows, array $args): array
    {
        $q = trim($args['q'] ?? '');
        if ($q !== '') {
            $rows = array_filter($rows, static fn($row) => mb_stripos(
                json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $q,
            ) !== false);
        }
        $page = $args['page'] ?? 1;
        $limit = $args['limit'] ?? 50;
        $count = count($rows);

        return [
            'items' => array_slice(array_values($rows), (min($page, $count + 1) - 1) * $limit, $limit),
            'total' => $count, 'next_page' => $page * $limit < $count ? $page + 1 : null,
        ];
    }

    /**
     * List only links for which both the source and target stage are accessible.
     */
    private function overview(): array
    {
        $stages = [];
        foreach ($this->stages as $code => $layout) {
            $stages[$code] = [
                'status' => $layout['status'] ?? 'active', 'disciplines' => $layout['disciplines'],
                'purposes' => Issue::options($code), 'links' => [],
            ];
            if ($this->role->managesFiles() || $this->role === CdeRole::Contributor) {
                $stages[$code]['reviewers'] = $this->participants($code);
                $stages[$code]['exports'] = array_values(array_filter(
                    StageLayout::exportFolders($layout),
                    fn($path) => $this->permits($code, $path, true),
                ));
            }
        }
        if ($stages) {
            $links = $this->fetchTable('Cde.StageLinks')->find()->contain(['Revisions.Documents'])->where([
                'StageLinks.project_id' => $this->project->id, 'Documents.project_id' => $this->project->id,
                'StageLinks.stage IN' => array_keys($stages), 'Documents.stage IN' => array_keys($stages),
            ]);
            foreach ($links as $link) {
                if ($this->canReadRevision($link->revision)) {
                    $stages[$link->stage]['links'][] = $this->summary($link->revision);
                }
            }
        }

        return $this->project->extract(['id', 'no', 'title', 'active']) + [
            'linked' => (bool)$this->space, 'role' => $this->role->value, 'discipline' => $this->discipline,
            'independent_review' => (bool)$this->space?->independent_review, 'stages' => $stages,
        ];
    }

    /**
     * Strip associated revision entities from activity and withdrawal notifications.
     */
    private function feed(string $stage, array $args): array
    {
        [$events, $names, $next] = $this->activity($stage, $args['audit'] ?? false, (string)($args['before'] ?? ''));
        $items = [];
        foreach ($events as $event) {
            $items[] = $event->extract(['id', 'actor_id', 'action', 'created', 'path', 'document_id', 'revision_id']);
        }

        return ['items' => $items, 'names' => $names, 'next_before' => $next];
    }

    /**
     * Return submitted metadata without exposing later WIP edits or protected storage locations.
     */
    private function summary(EntityInterface $r): array
    {
        $doc = $r->document;

        return [
            'revision_id' => $r->id, 'stage' => $doc->stage, 'filename' => Workflow::destination($doc),
            'states' => DocumentCatalog::states($r), 'metadata' => DocumentMetadata::submitted($r),
            'usage' => Issue::usage($r), 'construction' => Issue::construction($r),
            'mine' => Review::mine($r, $this->role, $this->user->id),
        ] + $r->extract([
            'document_id', 'number', 'review_version', 'size', 'checksum', 'purpose', 'purpose_code',
            'created', 'author_id', 'shared_at', 'shared_by', 'published_at', 'published_by',
        ]);
    }

    /**
     * Build a register or a revision list from the history visible to the current user.
     */
    private function catalog(string $stage, string $name, array $args): array
    {
        $scope = ['project_id' => $this->project->id, 'stage' => $stage];
        $query = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where(['Documents.project_id' => $this->project->id, 'Documents.stage' => $stage])
            ->orderByDesc('Revisions.created')->orderByDesc('Revisions.number')->orderByAsc('Revisions.id');
        $rows = $history = $documents = [];
        foreach ($query as $r) {
            if (!$this->canReadRevision($r)) {
                continue;
            }
            if ($name === 'list_cde_documents') {
                $history[] = $r;
                continue;
            }
            $include = match ($args['state'] ?? '') {
                '' => true,
                'site' => Issue::construction($r),
                'mine' => Review::mine($r, $this->role, $this->user->id),
                default => in_array($args['state'], DocumentCatalog::states($r), true),
            };
            if ($include) {
                $rows[] = $this->summary($r);
            }
        }
        if ($name === 'list_cde_revisions') {
            return $this->page($rows, $args);
        }
        foreach ($this->fetchTable('Cde.Documents')->find()->where($scope)->orderByAsc('id') as $doc) {
            if ($this->permits($stage, $doc->path)) {
                $documents[$doc->path] = $doc;
            }
        }
        $layout = $this->stages[$stage];
        $exports = $documents ? $this->exportEntries($stage) : [];
        $catalog = DocumentCatalog::rows($documents, $history, $layout, '', $exports, $this->space->scanned !== null);
        $conflicts = DocumentCatalog::conflicts($documents, $layout);
        foreach ($catalog as $id => $row) {
            $rows[] = [
                'document_id' => $id, 'filename' => $row['filename'], 'metadata' => $row['metadata'],
                'states' => array_keys($row['states']), 'revision_id' => $row['revision']?->id,
                'working' => $row['working'], 'conflict' => $conflicts[$id] ?? null,
            ];
        }

        return $this->page($rows, $args);
    }

    /**
     * Restrict draft fields and metadata choices to users with working access.
     */
    private function document(array $args): array
    {
        $doc = $this->fetchTable('Cde.Documents')->find()->where([
            'project_id' => $this->project->id, 'id' => $args['document_id'],
        ])->firstOrFail();
        $stage = $doc->stage;
        $this->stage($stage);
        $working = $this->permits($stage, $doc->path);
        $rows = [];
        $query = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.document_id' => $doc->id])->orderByDesc('Revisions.number');
        foreach ($query as $r) {
            if ($this->canReadRevision($r)) {
                $rows[] = $this->summary($r);
            }
        }
        $result = ['document_id' => $doc->id, 'stage' => $stage, 'revisions' => $rows];
        if (!$working) {
            if (!$rows || $this->writing) {
                throw new ForbiddenException();
            }

            return $result + ['metadata' => $rows[0]['metadata'], 'editable' => false];
        }
        $layout = $this->stages[$stage];
        $discipline = DocumentMetadata::discipline($doc->path, $layout);
        $people = $this->participants($stage, $discipline);
        [$sources, $outputs] = $this->relatedFiles($doc, $layout, $discipline);
        $references = $this->references($doc);
        $metadata = DocumentMetadata::current($doc);
        if (!$this->writing) {
            return $result + compact('people', 'sources', 'outputs', 'references', 'metadata') + [
                'editable' => $this->project->active && StageLayout::active($layout),
                'edit_version' => $doc->edit_version, 'path' => $doc->path, 'origin' => $this->origin($doc)?->id,
            ];
        }
        $this->requireActive($stage);
        if ($args['edit_version'] !== $doc->edit_version) {
            throw new StorageException(__d('cde', 'Document changed. Reload and try again.'));
        }
        $fields = ['document_no', 'title', 'document_type', 'location'];
        $data = $args + array_intersect_key($metadata, array_flip($fields));
        $values = DocumentMetadata::validate($data, $people, $sources, $references, $metadata);
        $path = $this->relinkPath($doc, $args['path'] ?? $doc->path, $layout, $discipline);
        $this->saveDetails($doc, $values, $path);

        return ['document_id' => $doc->id, 'edit_version' => $doc->edit_version + 1, 'path' => $path,
            'metadata' => $values + $metadata];
    }

    /**
     * Return the printed issue status without exposing obsolete content.
     */
    private function checkIssue(string $revisionId): array
    {
        $issue = $this->printedIssue($revisionId);
        $printed = $issue['printed'];

        return [
            'label' => DocumentMetadata::label(DocumentMetadata::submitted($printed)),
            'number' => $printed->number, 'revoked' => $issue['revoked'],
            'valid' => $issue['current']?->id === $revisionId,
            'current_revision_id' => $issue['current']?->id,
        ];
    }

    /**
     * Read or change one authorized snapshot, guarding review decisions with the client version.
     */
    private function revision(string $name, array $args): array
    {
        $r = $this->readableRevision($args['revision_id']);
        $summary = $this->summary($r);
        if (!$this->writing) {
            $details = $this->reviewDetails($r);
            $receipts = array_map(
                static fn($item) => $item->extract(['user_id', 'status', 'acknowledged']),
                $details['receipts'],
            );
            $events = array_map(static fn($item) => $item->extract([
                'actor_id', 'reviewer_id', 'created', 'action', 'comment',
            ]), $details['events']);
            $active = $this->project->active && StageLayout::active($this->stages[$r->document->stage]);

            return $summary + [
                'events' => $events, 'receipts' => $receipts,
                'my_receipt' => $details['mine']?->extract(['acknowledged']),
                'reviewer_id' => $details['internal'] ? $r->reviewer_id : null,
                'withdrawable' => array_values(array_filter(
                    ['shared', 'published'],
                    fn($state) => $active && Review::canWithdraw($r, $state, $this->role, $this->user->id),
                )),
            ] + array_intersect_key($details, array_flip([
                'names', 'targets', 'reviewers', 'canDecide', 'canPublish', 'canPublishDirectly',
                'independentRequired', 'newerPublication',
            ]));
        }
        if (isset($args['review_version']) && $args['review_version'] !== $r->review_version) {
            throw new StorageException(__d('cde', 'Review changed. Reload and try again.'));
        }
        $result = ['revision_id' => $r->id, 'action' => $name];
        switch ($name) {
            case 'acknowledge_cde_revision':
                $this->acknowledgeRevision($r);

                return $result;
            case 'transfer_cde_revision':
                return $result + $this->transferRevision($r, $args['target'], $this->preview);
            case 'review_cde_revision':
                $this->decideReview($r, $args);
                $result += array_intersect_key($args, array_flip(['decision', 'comment', 'reviewer_id']));
                break;
            case 'withdraw_cde_revision':
                $removed = $this->withdrawRevision($r, $args['state'], $args, $this->preview);
                if (!$removed) {
                    $result['warning'] = 'Withdrawn in CDE. Check the copy in File Station immediately.';
                }
                $result['state'] = $args['state'];
                break;
            case 'publish_cde_revision':
            case 'share_cde_revision':
                $state = $name === 'publish_cde_revision' ? 'published' : 'shared';
                $direct = $args['direct'] ?? false;
                if ($state === 'published' && !$direct && !empty($args['comment'])) {
                    throw new ToolException('Comments belong to the review. Omit comment for an already shared issue.');
                }
                $args['construction'] = $args['construction'] ?? false ? '1' : '0';
                $args['confirm_older'] = isset($args['confirm_older']) ? (string)$args['confirm_older'] : null;
                $this->releaseRevision($r, $state, $direct, $args, $this->preview);
                $result['state'] = $state;
                break;
        }

        return $this->preview ? $result + $summary : $result + ['review_version' => $r->review_version + 1];
    }
}
