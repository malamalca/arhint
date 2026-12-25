<?php
declare(strict_types=1);

namespace Projects\Lib;

use Cake\Database\Driver\Sqlite;
use Cake\Datasource\EntityInterface;
use Cake\I18n\Date;
use Cake\ORM\Exception\PersistenceFailedException;
use Cake\ORM\TableRegistry;
use Cake\Routing\Exception\MissingRouteException;
use Cake\Routing\Router;
use Cake\Utility\Text;

/**
 * Records authority procedures (cases and their events) the same way for the web forms and the AI/MCP tools:
 * the project lock, the validation of the event chain, the document links and the audit log.
 *
 * The caller authorizes the project ('authorities') and passes the documents the user may link.
 */
class AuthorityRecorder
{
    /**
     * @param \Projects\Lib\AuthorityWorkflow $workflow Workflow.
     */
    public function __construct(private AuthorityWorkflow $workflow = new AuthorityWorkflow())
    {
    }

    /**
     * Add a case (one authority of the project) and log it.
     *
     * @param \Cake\Datasource\EntityInterface $project Authorized project.
     * @param array<string, mixed> $data Fields: type, contact_id, title, reference, descript,
     *   exempt_reason, user_id.
     * @param string $userId Acting user.
     * @return \Cake\Datasource\EntityInterface
     * @throws \Cake\ORM\Exception\PersistenceFailedException When the data is invalid.
     */
    public function addCase(EntityInterface $project, array $data, string $userId): EntityInterface
    {
        $table = TableRegistry::getTableLocator()->get('Projects.ProjectsAuthorityCases');
        $case = $table->newEntity(array_intersect_key($data, array_flip([
            'type', 'contact_id', 'title', 'reference', 'descript', 'exempt_reason', 'user_id',
        ])));
        $case->project_id = $project->id;
        if (!$case->hasErrors()) {
            $case->type = AuthorityType::of($case);
        }
        if (trim((string)$case->exempt_reason) === '') {
            $case->exempt_reason = null;
        }
        $case->revision = Text::uuid();

        $table->getConnection()->transactional(function () use ($project, $table, $case, $userId): void {
            $this->lockProject((string)$project->id);
            $last = $table->find()->where(['project_id' => $project->id])
                ->orderBy(['sort_order' => 'DESC'])->first();
            $case->sort_order = ($last->sort_order ?? 0) + 1;
            $table->saveOrFail($case);
            $this->log(
                (string)$project->id,
                $userId,
                __d('projects', 'Authority case added: {0}', $case->title),
            );
        });

        return $case;
    }

    /**
     * Add an event to a case: an application, a response, a supplement request or an invalidation.
     *
     * A response without a parent answers the open application it belongs to. Conditions, opinions, supplement
     * requests, permits and rejections need a response document of the project.
     *
     * @param \Cake\Datasource\EntityInterface $project Authorized project.
     * @param string $caseId Case of the project.
     * @param array<string, mixed> $data Fields: kind, event_date, parent_id, date_due, date_valid, descript.
     * @param array<string> $documentIds Documents to link.
     * @param array<string> $allowedDocumentIds Documents of the project the user may link.
     * @param string $userId Acting user.
     * @return \Cake\Datasource\EntityInterface
     * @throws \Cake\ORM\Exception\PersistenceFailedException When the data is invalid.
     */
    public function addEvent(
        EntityInterface $project,
        string $caseId,
        array $data,
        array $documentIds,
        array $allowedDocumentIds,
        string $userId,
    ): EntityInterface {
        $table = TableRegistry::getTableLocator()->get('Projects.ProjectsAuthorityEvents');
        $event = $table->newEntity(array_intersect_key($data, array_flip([
            'kind', 'event_date', 'parent_id', 'date_due', 'date_valid', 'descript',
        ])));
        $event->event_date ??= Date::today();
        $event->case_id = $caseId;
        $event->user_id = $userId;

        $table->getConnection()->transactional(function () use (
            $project,
            $caseId,
            $table,
            $event,
            $documentIds,
            $allowedDocumentIds,
            $userId,
        ): void {
            $this->lockProject((string)$project->id);
            $case = null;
            foreach ($this->workflow->cases((string)$project->id) as $candidate) {
                if ($candidate->id === $caseId) {
                    $case = $candidate;
                }
            }
            if ($case === null) {
                $event->setError('case_id', __d('projects', 'Select a valid case of this project.'));
                throw new PersistenceFailedException($event, ['addEvent']);
            }

            $last = $table->find()->where(['case_id' => $caseId])->orderBy(['sequence' => 'DESC'])->first();
            $event->sequence = ($last->sequence ?? 0) + 1;
            $event->parent_id = $event->parent_id ?:
                $this->workflow->defaultParent($case->events, (string)$event->kind, AuthorityType::of($case));
            $this->validateEvent($event, $case);

            $documentIds = array_values(array_unique($documentIds));
            foreach ($documentIds as $documentId) {
                if (!in_array($documentId, $allowedDocumentIds, true)) {
                    $event->setError('document_ids', __d('projects', 'Select accessible documents from this project.'));
                }
            }
            if (in_array($event->kind, AuthorityWorkflow::DOCUMENT_KINDS, true) && !$documentIds) {
                $event->setError('document_ids', __d('projects', 'A response document is required.'));
            }

            $table->saveOrFail($event);
            $linkTable = TableRegistry::getTableLocator()->get('Projects.ProjectsAuthorityEventDocuments');
            foreach ($documentIds as $documentId) {
                $link = $linkTable->newEmptyEntity();
                $link->event_id = $event->id;
                $link->document_id = $documentId;
                $link->role = 'primary';
                $linkTable->saveOrFail($link);
            }
            $this->log((string)$project->id, $userId, __d(
                'projects',
                '{0}: {1}.',
                $case->title,
                AuthorityWorkflow::kinds()[$event->kind],
            ), $caseId);
        });

        return $event;
    }

    /**
     * Rules of the event chain that need the whole case: the parent and the reason of an invalidation.
     *
     * @param \Cake\Datasource\EntityInterface $event Event.
     * @param \Cake\Datasource\EntityInterface $case Case with its events.
     * @return void
     */
    public function validateEvent(EntityInterface $event, EntityInterface $case): void
    {
        $parent = null;
        foreach ($this->workflow->selectableEvents($case->events) as $candidate) {
            if ($candidate->id === $event->parent_id) {
                $parent = $candidate;
            }
        }
        if ($event->parent_id && !$parent) {
            $event->setError('parent_id', __d('projects', 'Select a valid event from this case.'));
        }
        if ($parent && !AuthorityWorkflow::canFollow((string)$event->kind, (string)$parent->kind)) {
            $event->setError('parent_id', __d('projects', 'The related event must match the event type.'));
        }
        if (!$event->parent_id && in_array($event->kind, AuthorityWorkflow::PARENT_REQUIRED_KINDS, true)) {
            $event->setError('parent_id', __d('projects', 'Select a valid event from this case.'));
        }
        if ($event->kind === 'void' && trim((string)$event->descript) === '') {
            $event->setError('descript', __d('projects', 'A reason is required.'));
        }
    }

    /**
     * Lock the project to serialize all procedure changes and confirmations.
     *
     * @param string $id Project ID.
     * @return void
     */
    public function lockProject(string $id): void
    {
        $table = TableRegistry::getTableLocator()->get('Projects.Projects');
        $query = $table->find()->where(['id' => $id]);
        if (!$table->getConnection()->getDriver() instanceof Sqlite) {
            $query->epilog('FOR UPDATE');
        }
        $query->firstOrFail();
    }

    /**
     * Write the audit entry into the project log.
     *
     * @param string $projectId Project ID.
     * @param string $userId Acting user.
     * @param string $message Plain text audit message.
     * @param string|null $caseId Optional case link.
     * @return void
     */
    public function log(string $projectId, string $userId, string $message, ?string $caseId = null): void
    {
        $table = TableRegistry::getTableLocator()->get('App.Logs');
        $log = $table->newEntity([
            'model' => 'Project',
            'foreign_id' => $projectId,
            'user_id' => $userId,
            'action' => 'Comment',
            'descript' => h($message),
        ]);
        if ($caseId) {
            try {
                $url = Router::url([
                    'plugin' => 'Projects', 'controller' => 'ProjectsAuthorities', 'action' => 'view', $caseId,
                ]);
            } catch (MissingRouteException) {
                $url = '/projects/projects-authorities/view/' . $caseId;
            }
            $log->descript .= ' <a href="' . h($url) . '">' . h(__d('projects', 'Procedure history')) . '</a>';
        }
        $table->saveOrFail($log);
    }
}
