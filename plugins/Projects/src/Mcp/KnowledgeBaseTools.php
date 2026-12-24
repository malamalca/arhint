<?php
declare(strict_types=1);

namespace Projects\Mcp;

use App\Mcp\Tool\CallbackTool;
use App\Model\Entity\User;
use Cake\I18n\Date;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Validation\Validation;
use InvalidArgumentException;
use Projects\Lib\KnowledgeBase\KbDocument;
use Projects\Lib\KnowledgeBase\KbItem;
use Projects\Lib\KnowledgeBase\KbOperationApplier;
use Projects\Lib\KnowledgeBase\KbService;
use Projects\Lib\KnowledgeBase\KbSources;
use Projects\Lib\KnowledgeBase\StaleKnowledgeBaseException;
use Projects\Model\Entity\Project;

class KnowledgeBaseTools
{
    use LocatorAwareTrait;

    /**
     * @return list<\App\Mcp\Tool\CallbackTool>
     */
    public function definitions(): array
    {
        $project = ['project_id' => ['type' => 'string', 'format' => 'uuid']];
        $operation = [
            'type' => 'object',
            'required' => ['op'],
            'additionalProperties' => false,
            'properties' => [
                'op' => ['type' => 'string', 'enum' => KbOperationApplier::OPERATIONS],
                'section' => ['type' => 'string', 'enum' => array_keys(KbDocument::SECTIONS)],
                'text' => ['type' => 'string', 'description' => 'Markdown section or one-line item.'],
                'id' => ['type' => 'string', 'description' => 'Existing item ID returned by the read tool.'],
                'severity' => ['type' => 'string', 'enum' => KbItem::SEVERITIES],
                'date' => ['type' => 'string', 'format' => 'date'],
                'status' => ['type' => 'string', 'enum' => ['open', 'resolved', 'done', 'cancelled']],
                'note' => ['type' => 'string', 'description' => 'Optional resolution note.'],
                'src' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Source references such as document:UUID, log:UUID or task:UUID.',
                ],
            ],
        ];

        return [
            new CallbackTool(
                'get_project_knowledge_base',
                'Projects.get_project_knowledge_base',
                'Read project overview',
                'Current project overview, version, source_version, pending changes and dated items. '
                . 'Use get_project for authority cases and milestones, get_project_tasks, get_project_logs '
                . 'and get_project_documents with include_summaries for evidence.',
                fn(array $args, User $user): array => $this->run($args, $user, false),
                $project,
                ['project_id'],
            ),
            new CallbackTool(
                'update_project_knowledge_base',
                'Projects.update_project_knowledge_base',
                'Update project overview',
                'Atomically apply operations to the overview just read. Use set_section with section and text '
                . 'for status (one line, 180 chars), summary, next_steps (short Markdown action list) or decisions. '
                . 'append_section cannot append to status. Use add_item with section, text and optional src for '
                . 'warnings (severity), deadlines (date required) or open_questions. Use update_item, resolve_item '
                . 'or remove_item with id. Resolve deadlines as done or cancelled, other items as resolved. '
                . 'Pass version as expected_version and copy source_version. Preview before committing.',
                fn(array $args, User $user): array => $this->run($args, $user, true),
                $project + [
                    'expected_version' => ['type' => 'integer', 'minimum' => 0],
                    'source_version' => ['type' => 'string'],
                    'operations' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => KbOperationApplier::MAX_OPERATIONS,
                        'items' => $operation,
                    ],
                    'revision_summary' => ['type' => 'string', 'maxLength' => 300],
                ],
                ['project_id', 'expected_version', 'source_version', 'operations'],
                false,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $args Tool arguments.
     * @param \App\Model\Entity\User $user Acting user.
     * @param bool $write Apply changes.
     * @return array<string, mixed>
     */
    private function run(array $args, User $user, bool $write): array
    {
        $id = $args['project_id'] ?? null;
        if (!is_string($id) || !Validation::uuid($id)) {
            return ['error' => 'A project UUID is required.'];
        }
        $projects = $this->fetchTable('Projects.Projects');
        $project = $user->applyScope('index', $projects->find())->where(['Projects.id' => $id])->first();
        if (!$project instanceof Project || !$user->can($write ? 'edit' : 'knowledgeBase', $project)) {
            return ['error' => 'Project not found or access denied.'];
        }

        $service = new KbService();
        $inputs = new KbSources();
        $sources = $inputs->snapshot($project, $user);
        $token = $inputs->token($project, $sources);
        if ($write) {
            if (
                ($args['expected_version'] ?? null) !== (int)$project->kb_version
                || ($args['source_version'] ?? null) !== $token
            ) {
                return ['error' => 'Project or sources changed. Read get_project_knowledge_base again.'];
            }
            $operations = $args['operations'] ?? null;
            if (
                !is_array($operations) || !array_is_list($operations) || !$operations
                || count($operations) > KbOperationApplier::MAX_OPERATIONS
                || !is_string($args['revision_summary'] ?? '')
            ) {
                return ['error' => 'Provide a nonempty list of operations and an optional revision summary.'];
            }
            try {
                $result = $service->apply(
                    $id,
                    $operations,
                    KbOperationApplier::MCP,
                    (string)$user->id,
                    $args['expected_version'],
                    $args['revision_summary'] ?? null,
                    $sources,
                );
            } catch (InvalidArgumentException | StaleKnowledgeBaseException $e) {
                return ['error' => $e->getMessage()];
            }

            return [
                'version' => $result->revision->version,
                'changes' => $result->result->descriptions,
                'overview' => KbDocument::parse((string)$result->revision->descript)->toDisplayMarkdown(),
            ];
        }

        $doc = $service->document($project);
        $sections = [];
        foreach (KbDocument::TEXT_SECTIONS as $section) {
            $sections[$section] = $doc->text($section);
        }
        $today = Date::today()->format('Y-m-d');
        foreach (KbDocument::ITEM_SECTIONS as $section => $prefix) {
            $sections[$section] = [];
            foreach ($doc->items($section) as $item) {
                $row = ['id' => $item->id, 'text' => $item->text, 'status' => $item->status, 'src' => $item->src];
                if ($section === 'warnings') {
                    $row['severity'] = $item->severity;
                } elseif ($section === 'deadlines') {
                    $row['date'] = $item->date;
                    $row['overdue'] = $item->isOpen() && $item->date && $item->date < $today;
                }
                $sections[$section][] = $row;
            }
        }

        return [
            'project_id' => $id,
            'version' => (int)$project->kb_version,
            'source_version' => $token,
            'last_reviewed' => $project->kb_synced?->format(DATE_ATOM),
            'today' => $today,
            'pending_changes' => $inputs->pending($project, $sources, $doc),
            'sections' => $sections,
        ];
    }
}
