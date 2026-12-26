<?php
declare(strict_types=1);

namespace Projects\Controller;

use Cake\Event\EventInterface;
use Cake\Http\Response;
use Cake\ORM\TableRegistry;
use Projects\Filter\ProjectsTasksFilter;
use Projects\Lib\ProjectsFuncs;
use Projects\Model\Table\ProjectsTasksCommentsTable;

/**
 * ProjectsTasks Controller
 *
 * @property \Projects\Model\Table\ProjectsTasksTable $ProjectsTasks
 * @method \Cake\Datasource\Paging\PaginatedInterface<int, mixed> paginate($object = null, array $settings = [])
 */
class ProjectsTasksController extends AppController
{
    /**
     * beforeFilterCallback
     *
     * @param \Cake\Event\EventInterface $event Event object
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        $this->FormProtection->setConfig('unlockedActions', ['edit']);
    }

    /**
     * Index method
     *
     * @param string $projectId
     * @return void
     */
    public function index(string $projectId): void
    {
        /** @var \Projects\Model\Entity\Project $project */
        $project = $this->ProjectsTasks->getAssociation('Projects')->get($projectId);

        $this->Authorization->authorize($project, 'view');

        $filter = new ProjectsTasksFilter($this->getRequest()->getQuery('q', ''));
        $params = $filter->getParams($projectId, $this->getCurrentUser());

        $query = $this->Authorization->applyScope($this->ProjectsTasks->find(), 'index')
            ->select($this->ProjectsTasks)
            ->select(['Users.id', 'Users.name'])
            ->contain(['Users'])
            ->where(['project_id' => $project->id])
            ->where($params['conditions']);

        if (isset($params['commentOrder'])) {
            $comments = $this->ProjectsTasks->Comments->find();
            $comments->select(['total' => $comments->func()->count('*')])
                ->where([
                    'Comments.task_id = ProjectsTasks.id',
                    'Comments.kind' => ProjectsTasksCommentsTable::KIND_TASK_COMMENT,
                ]);
            $query->select(['comment_count' => $comments]);
            $query->orderBy(['comment_count' => $params['commentOrder'], 'ProjectsTasks.no' => 'DESC']);
        } else {
            $query->orderBy($params['order'] ?? ['ProjectsTasks.created DESC'])->orderByDesc('ProjectsTasks.no');
        }

        $projectsTasks = $this->paginate($query, ['limit' => 10]);

        $tasksCount = $this->ProjectsTasks->find('tasksCount', $project->id, $this->getCurrentUser(), clone $filter)
            ->firstOrFail()
            ->toArray();

        /** @var \App\Model\Table\UsersTable $UsersTable */
        $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
        $users = $UsersTable->fetchForCompany($this->getCurrentUser()->get('company_id'));

        $milestones = $this->ProjectsTasks->getAssociation('Milestones')
            ->find()
            ->select(['id', 'title'])
            ->where(['project_id' => $projectId])
            ->orderBy('title')
            ->all()
            ->combine('id', fn($entity) => $entity)
            ->toArray();

        $this->set(compact('project', 'projectsTasks', 'filter', 'users', 'milestones', 'tasksCount'));
    }

    /**
     * Edit method
     *
     * @param string|null $id Projects Status id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        if (!empty($id)) {
            $projectsTask = $this->ProjectsTasks->get($id);
        } else {
            $projectsTask = $this->ProjectsTasks->newEmptyEntity();
            $projectsTask->user_id = $this->getCurrentUser()->get('id');
            $projectsTask->project_id = $this->getRequest()->getQuery('project');
        }

        $this->Authorization->authorize($projectsTask);

        $milestoneId = $this->getRequest()->getQuery('milestone');
        if (
            $projectsTask->isNew() && is_string($milestoneId) && $this->ProjectsTasks->Milestones->exists([
                'id' => $milestoneId, 'project_id' => $projectsTask->project_id,
            ])
        ) {
            $projectsTask->milestone_id = $milestoneId;
        }

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $requestData = $this->getRequest()->getData();
            // CakePHP does not auto-parse raw JSON bodies; decode manually if needed
            if (
                empty($requestData) &&
                str_contains($this->getRequest()->getHeaderLine('Content-Type'), 'application/json')
            ) {
                $requestData = (array)json_decode((string)$this->getRequest()->getBody(), true);
            }

            $projectsTask = $this->ProjectsTasks->patchEntity($projectsTask, $requestData, [
                'fields' => ['title', 'descript', 'milestone_id', 'assigned_user_id', 'status'],
                'associated' => [],
            ]);

            $newMilestone = $requestData['new_milestone'] ?? null;
            if (
                $projectsTask->isNew() && !$projectsTask->getErrors() &&
                is_string($newMilestone) && trim($newMilestone) !== ''
            ) {
                $projectsTask->milestone_id = $this->firstMilestone(
                    (string)$projectsTask->project_id,
                    trim($newMilestone),
                );
            }

            $isJson = str_contains($this->getRequest()->getHeaderLine('Content-Type'), 'application/json')
                || str_contains($this->getRequest()->getHeaderLine('Accept'), 'application/json')
                || $this->getRequest()->is('json');

            if ($this->ProjectsTasks->save($projectsTask, ['auditUserId' => $this->getCurrentUser()->get('id')])) {
                if ($isJson) {
                    return $this->getResponse()
                        ->withType('application/json')
                        ->withStringBody((string)json_encode(['success' => true, 'id' => $projectsTask->id]));
                }

                $this->Flash->success(__d('projects', 'The projects task has been saved.'));

                return $this->redirect($this->getRequest()->getData('referer', [
                    'controller' => 'Projects',
                    'action' => 'view',
                    $projectsTask->project_id,
                    '?' => ['tab' => 'milestones'],
                ]));
            } else {
                if ($isJson) {
                    return $this->getResponse()
                        ->withStatus(422)
                        ->withType('application/json')
                        ->withStringBody((string)json_encode([
                            'success' => false,
                            'errors' => $projectsTask->getErrors(),
                        ]));
                }

                $this->Flash->error(__d('projects', 'The projects task could not be saved. Please, try again.'));
            }
        }

        $this->set(compact('projectsTask'));
        $this->set('project', $this->ProjectsTasks->Projects->get($projectsTask->project_id));
        $this->set('milestones', $this->ProjectsTasks->Milestones->find('list')
            ->where(['project_id' => $projectsTask->project_id])
            ->orderBy('title')
            ->toArray());
        $this->set('users', $this->ProjectsTasks->Users->fetchForCompany($this->getCurrentUser()->get('company_id')));

        return null;
    }

    /**
     * View method
     *
     * @param string $id Projects Task id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function view(string $id): ?Response
    {
        $task = $this->ProjectsTasks->get($id, contain: [
            'Users', 'Milestones', 'Projects', 'Comments' => ['Users'],
        ]);

        $this->Authorization->authorize($task);

        /** @var \Projects\Model\Table\ProjectsTasksCommentsTable  $TasksCommentsTable */
        $TasksCommentsTable = TableRegistry::getTableLocator()->get('Projects.ProjectsTasksComments');

        /* Create new comment entity */
        $comment = $TasksCommentsTable->newEmptyEntity();
        $comment->task_id = $task->id;
        $comment->user_id = $this->getCurrentUser()->id;
        $comment->kind = $TasksCommentsTable::KIND_TASK_COMMENT;

        $milestoneTitles = $this->ProjectsTasks->Milestones->find('list')
            ->where(['project_id' => $task->project_id])->toArray();

        $users = $this->ProjectsTasks->Users->fetchForCompany($this->getCurrentUser()->get('company_id'));

        $this->set(compact('task', 'comment', 'milestoneTitles', 'users'));

        return null;
    }

    /**
     * Delete method
     *
     * @param string|null $id Projects Status id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $projectsTask = $this->ProjectsTasks->get($id);
        $this->Authorization->authorize($projectsTask);
        if ($this->ProjectsTasks->delete($projectsTask)) {
            $this->Flash->success(__d('projects', 'The projects task has been deleted.'));
        } else {
            $this->Flash->error(__d('projects', 'The projects task could not be deleted. Please, try again.'));
        }

        return $this->redirect(['action' => 'index', $projectsTask->project_id]);
    }

    /**
     * A task needs a milestone, so the first task of a project brings its own one.
     *
     * @param string $projectId Project id.
     * @param string $title Title of the milestone.
     * @return string|null Id of the milestone, of the existing one when the project already has any.
     */
    private function firstMilestone(string $projectId, string $title): ?string
    {
        $milestones = $this->fetchTable('Projects.ProjectsMilestones');
        $milestone = $milestones->find()->where(['project_id' => $projectId])->orderBy(['created' => 'ASC'])->first();
        if ($milestone === null) {
            $milestone = $milestones->newEntity([
                'project_id' => $projectId,
                'user_id' => $this->getCurrentUser()->get('id'),
                'title' => $title,
            ]);
            if (!$milestones->save($milestone)) {
                return null;
            }
        }

        return (string)$milestone->get('id');
    }

    /**
     * Bulk action method
     *
     * @return \Cake\Http\Response|null
     */
    public function bulk(): ?Response
    {
        $this->getRequest()->allowMethod(['post']);

        $action = $this->getRequest()->getData('action');
        $ids = (array)$this->getRequest()->getData('ids');
        $redirect = $this->getRequest()->getData('redirect') ?? ['controller' => 'Projects', 'action' => 'index'];

        if (!in_array($action, ['delete', 'close'], true) || empty($ids)) {
            $this->Authorization->skipAuthorization();
            $this->Flash->error(__d('projects', 'Invalid bulk action or no tasks selected.'));

            return $this->redirect($redirect);
        }

        $bulkCount = $this->applyBulk(
            $this->ProjectsTasks,
            $ids,
            $action === 'delete' ? 'delete' : 'edit',
            function ($task) use ($action): ?bool {
                if ($action === 'delete') {
                    return $this->ProjectsTasks->delete($task);
                }
                if ($task->closed !== null) {
                    return null;
                }
                $task->status = ProjectsFuncs::STATUS_CLOSED;

                return (bool)$this->ProjectsTasks->save($task, ['auditUserId' => $this->getCurrentUser()->id]);
            },
        );

        if ($bulkCount > 0) {
            $this->Flash->success(__d('projects', '{0} tasks have been modified or deleted.', $bulkCount));
        } else {
            $this->Flash->error(__d('projects', 'No tasks have been updated. Please, try again.'));
        }

        return $this->redirect($redirect);
    }
}
