<?php
declare(strict_types=1);

namespace Projects\Controller;

use Cake\Event\EventInterface;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Projects\Filter\ProjectsWorkhoursFilter;

/**
 * ProjectsWorkhours Controller
 *
 * @property \Projects\Model\Table\ProjectsWorkhoursTable $ProjectsWorkhours
 * @method \Cake\Datasource\Paging\PaginatedInterface<int, mixed> paginate($object = null, array $settings = [])
 */
class ProjectsWorkhoursController extends AppController
{
    /**
     * BeforeFilter event handler
     *
     * @param \Cake\Event\EventInterface $event Event interface
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        if ($this->getRequest()->getParam('action') == 'import') {
            $this->FormProtection->setConfig('validate', false);
        }
    }

    /**
     * Index method
     *
     * @return void
     */
    public function index(): void
    {
        $filter = new ProjectsWorkhoursFilter($this->getRequest()->getQuery('q', ''));
        $params = $filter->getParams($this->getCurrentUser());

        $query = $this->Authorization->applyScope($this->ProjectsWorkhours->find(), 'index')
            ->select($this->ProjectsWorkhours)
            ->select(['Users.id', 'Users.name']) // User can be inactive so it wont be included in users dropdown
            ->select(['Projects.id', 'Projects.no', 'Projects.title'])
            ->contain(['Users', 'Projects'])
            ->where($params['conditions']);

        $projectsWorkhours = $this->paginate($query, [
            'order' => [...($params['order'] ?? ['ProjectsWorkhours.created DESC']), 'ProjectsWorkhours.id DESC'],
            'limit' => 20,
        ]);

        $workhourCount = $this->ProjectsWorkhours->find('workhoursCount', $this->getCurrentUser(), clone $filter)
            ->firstOrFail()
            ->toArray();

        /** @var \App\Model\Table\UsersTable $UsersTable */
        $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
        $users = $UsersTable->fetchForCompany($this->getCurrentUser()->get('company_id'));

        $projects = $this->Authorization->applyScope($this->ProjectsWorkhours->Projects->find(), 'index')
            ->where(['active' => true])
            ->orderBy(['no DESC', 'title'])
            ->all()
            ->combine('id', function ($entity) {
                return $entity;
            })
            ->toArray();

        $this->set(compact('projectsWorkhours', 'filter', 'users', 'projects', 'workhourCount'));
    }

    /**
     * List method
     *
     * @return void
     */
    public function list(): void
    {
        $sourceUrl = $this->getRequest()->getQuery('source');
        $sourceRequest = [];
        if (!empty($sourceUrl)) {
            $request = new ServerRequest(['url' => $this->getRequest()->getQuery('source')]);
            $sourceRequest = Router::parseRequest($request);

            $sourceRequest = array_merge($sourceRequest, $sourceRequest['pass']);
            unset($sourceRequest['_matchedRoute']);
            unset($sourceRequest['pass']);
        }

        $filter = [];
        $filter['project'] = $sourceRequest[0] ?? null;

        $params = $this->ProjectsWorkhours->filter($filter);

        $query = $this->Authorization->applyScope($this->ProjectsWorkhours->find(), 'index')
            ->select(['id', 'project_id', 'user_id', 'started', 'duration', 'dat_confirmed'])
            ->where($params['conditions']);

        $data = $this->paginate($query, ['limit' => 5, 'order' => ['started' => 'desc']]);

        /** @var \App\Model\Table\UsersTable $UsersTable */
        $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
        $users = $UsersTable->fetchForCompany($this->getCurrentUser()->get('company_id'), ['inactive' => true]);

        $this->set(compact('data', 'sourceRequest', 'users'));
    }

    /**
     * Edit method
     *
     * @param string|null $id Projects Workhour id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        if ($id) {
            $projectsWorkhour = $this->ProjectsWorkhours->get($id);
        } else {
            $projectsWorkhour = $this->ProjectsWorkhours->newEmptyEntity();
            $projectsWorkhour->user_id = $this->getCurrentUser()->get('id');
            $projectsWorkhour->project_id = $this->getRequest()->getQuery('project');
        }
        if ($id || $projectsWorkhour->project_id) {
            $this->Authorization->authorize($projectsWorkhour, 'edit');
        } else {
            $this->Authorization->authorize($this->ProjectsWorkhours, 'add');
        }

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $fields = ['project_id', 'started', 'duration', 'descript'];
            if ($this->getCurrentUser()->hasRole('admin')) {
                $fields[] = 'user_id';
                $fields[] = 'dat_confirmed';
            }
            $this->ProjectsWorkhours->patchEntity($projectsWorkhour, $this->getRequest()->getData(), [
                'fields' => $fields, 'associated' => [],
            ]);
            $this->Authorization->authorize($projectsWorkhour, 'edit');
            if ($projectsWorkhour->isDirty('dat_confirmed')) {
                $this->Authorization->authorize($projectsWorkhour, 'approve');
            }
            if ($projectsWorkhour->is_running) {
                $projectsWorkhour->setError('duration', __d('projects', 'Stop the timer before editing.'));
            }
            if ($this->ProjectsWorkhours->save($projectsWorkhour)) {
                $this->Flash->success(__d('projects', 'The projects workhour has been saved.'));

                $redirect = $this->getRequest()->getData(
                    'referer',
                    ['action' => 'index', '?' => ['project' => $projectsWorkhour->project_id]],
                );

                return $this->redirect($redirect);
            }
            $this->Flash->error(__d('projects', 'The projects workhour could not be saved. Please, try again.'));
        }

        /** @var \App\Model\Table\UsersTable $UsersTable */
        $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
        $users = $UsersTable->fetchForCompany(
            $this->getCurrentUser()->get('company_id'),
            ['includeUsers' => $projectsWorkhour->user_id],
        );

        $projectsFilter = ['active' => true];
        if (!empty($projectsWorkhour->project_id)) {
            $projectsFilter = ['OR' => ['active' => true, 'id' => $projectsWorkhour->project_id]];
        }
        $projects = $this->Authorization->applyScope($this->ProjectsWorkhours->Projects->find(), 'index')
            ->where($projectsFilter)
            ->orderBy(['no DESC', 'title'])
            ->all()
            ->combine('id', function ($entity) {
                return $entity;
            })
            ->toArray();

        $this->set(compact('projectsWorkhour', 'projects', 'users'));

        return null;
    }

    /**
     * Delete method
     *
     * @param string|null $id Projects Workhour id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $projectsWorkhour = $this->ProjectsWorkhours->get($id);
        $this->Authorization->authorize($projectsWorkhour);

        if ($this->ProjectsWorkhours->delete($projectsWorkhour)) {
            $this->Flash->success(__d('projects', 'The projects workhour has been deleted.'));
        } else {
            $this->Flash->error(__d('projects', 'The projects workhour could not be deleted. Please, try again.'));
        }

        return $this->redirect(
            $this->getRequest()->referer() ??
            ['action' => 'index', '?' => ['project' => $projectsWorkhour->project_id]],
        );
    }

    /**
     * Start or stop the timer of the current user on a project. POST only.
     *
     * @param string $projectId Project id.
     * @return \Cake\Http\Response|null
     */
    public function timer(string $projectId): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        $project = $this->fetchTable('Projects.Projects')->get($projectId);
        $this->Authorization->authorize($project, 'authorities');

        $result = $this->ProjectsWorkhours->recordTimer(
            (string)$this->getCurrentUser()->id,
            $projectId,
            (string)$this->getRequest()->getData('mode'),
            DateTime::now(),
        );
        if ($result === 'saved') {
            $this->Flash->success(__d('projects', 'The projects workhour has been saved.'));
        } else {
            $this->Flash->error(__d('projects', 'The projects workhour could not be saved. Please, try again.'));
        }

        return $this->redirect([
            'controller' => 'Projects', 'action' => 'view', $projectId, '?' => ['tab' => 'workhours'],
        ]);
    }

    /**
     * Import from timetracking software
     *
     * @return \Cake\Http\Response
     */
    public function import(): Response
    {
        $this->getRequest()->allowMethod(['post']);

        $projects = $this->Authorization->applyScope($this->ProjectsWorkhours->Projects->find(), 'index')
            ->select(['id'])->where(['active' => true])->all()->extract('id')->toArray();
        $results = [];
        foreach ((array)$this->getRequest()->getData('data') as $key => $registration) {
            $projectId = $registration['project_id'] ?? null;
            $value = $registration['datetime'] ?? null;
            $mode = $registration['mode'] ?? null;
            if (!in_array($projectId, $projects, true) || !is_string($value) || !is_string($mode)) {
                $results[$key] = 'invalid_registration';
                continue;
            }

            $time = DateTime::parseDateTime($value, 'yyyy-MM-dd HH:mm:ss');
            if (!$time || $time->format('Y-m-d H:i:s') !== $value) {
                $results[$key] = 'invalid_datetime';
                continue;
            }
            $results[$key] = $this->ProjectsWorkhours->recordTimer(
                $this->getCurrentUser()->id,
                $projectId,
                $mode,
                $time,
            );
        }

        return $this->getResponse()->withType('application/json')
            ->withStringBody(json_encode(['results' => $results], JSON_THROW_ON_ERROR));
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

        if (!in_array($action, ['delete', 'approve'], true) || empty($ids)) {
            $this->Authorization->skipAuthorization();
            $this->Flash->error(__d('projects', 'Invalid bulk action or no ids selected.'));

            return $this->redirect($this->getRequest()->getData('redirect') ?? ['action' => 'index']);
        }

        $bulkCount = $this->applyBulk(
            $this->ProjectsWorkhours,
            $ids,
            $action,
            function ($workhour) use ($action): ?bool {
                if ($action === 'delete') {
                    return $this->ProjectsWorkhours->delete($workhour);
                }
                if ($workhour->dat_confirmed) {
                    return null;
                }
                $workhour->dat_confirmed = Date::today();

                return (bool)$this->ProjectsWorkhours->save($workhour);
            },
        );

        if ($bulkCount > 0) {
            $this->Flash->success(__d('projects', '{0} workhours have been modified or deleted.', $bulkCount));
        } else {
            $this->Flash->error(__d('projects', 'No workhours have been updated. Please, try again.'));
        }

        return $this->redirect($this->getRequest()->getData('redirect') ?? ['action' => 'index']);
    }
}
