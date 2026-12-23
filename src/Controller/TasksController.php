<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\TasksUtils;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Tasks Controller
 *
 * @property \App\Model\Table\TasksTable $Tasks
 */
class TasksController extends AppController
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

        $this->FormProtection->setConfig('unlockedActions', ['edit', 'toggle', 'delete']);
    }

    /**
     * Tasks card of the dashboard; with the query parameter `apply` the filter of the card is changed.
     *
     * @return void
     */
    public function card(): void
    {
        $this->Authorization->skipAuthorization();

        $requestFilter = $this->getRequest()->getQuery('apply') ? $this->getRequest()->getQueryParams() : null;

        $this->set(TasksUtils::cardData($this, $requestFilter));
    }

    /**
     * Checks if the client expects a JSON response.
     *
     * @return bool
     */
    private function wantsJson(): bool
    {
        $request = $this->getRequest();

        return $request->is('ajax')
            || $request->is('json')
            || str_contains($request->getHeaderLine('Content-Type'), 'application/json')
            || str_contains($request->getHeaderLine('Accept'), 'application/json');
    }

    /**
     * JSON response.
     *
     * @param array<string, mixed> $data Data.
     * @param int $status HTTP status.
     * @return \Cake\Http\Response
     */
    private function jsonResponse(array $data, int $status = 200): Response
    {
        return $this->getResponse()
            ->withStatus($status)
            ->withType('application/json')
            ->withStringBody((string)json_encode($data));
    }

    /**
     * Index method
     *
     * @return void
     */
    public function index(): void
    {
        $query = $this->getRequest()->getQueryParams();

        /** @var \App\Model\Table\TasksFoldersTable $TasksFolders */
        $TasksFolders = TableRegistry::getTableLocator()->get('TasksFolders');
        $folders = $TasksFolders->listForOwner($this->getCurrentUser()->get('company_id'));
        $defaultFolderId = (string)array_key_first($folders);

        // filter of the list: due, folder, status (open|closed) and search
        $filter = ['user' => $this->getCurrentUser()->get('id')];
        $due = (string)($query['due'] ?? '');
        if (in_array($due, TasksUtils::DUE_FILTERS, true) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
            $filter['due'] = $due;
        }
        if (!empty($query['folder'])) {
            if (!isset($folders[$query['folder']])) {
                throw new NotFoundException(__d('tasks', 'Folder does not exist.'));
            }
            $filter['folder'] = (string)$query['folder'];
        }
        $search = trim((string)($query['q'] ?? ''));
        $status = ($query['completed'] ?? null) === 'only' ? 'closed' : 'open';

        $find = function (string $status) use ($filter, $search) {
            $statusFilter = $filter + ['completed' => $status === 'closed' ? 'only' : 'notyet'];
            $params = $this->Tasks->filter($statusFilter);

            $find = $this->Authorization->applyScope($this->Tasks->find())
                ->where($params['conditions'] ?? [])
                ->contain(['TasksFolders']);
            if ($search !== '') {
                $find->where(['OR' => [
                    'Tasks.title LIKE' => '%' . $search . '%',
                    'Tasks.descript LIKE' => '%' . $search . '%',
                ]]);
            }

            return $find;
        };

        $counts = [
            'open' => $find('open')->count(),
            'closed' => $find('closed')->count(),
        ];

        $list = $find($status);
        if ($status === 'closed') {
            $list->orderByDesc('Tasks.completed');
        } else {
            // same order as on the dashboard card: by list, then by due date (no due date last)
            $list
                ->orderByAsc($list->expr()->case()->when(['TasksFolders.id' => $defaultFolderId])->then(0)->else(1))
                ->orderByAsc('TasksFolders.sort')
                ->orderByAsc('TasksFolders.title')
                ->orderByAsc($list->expr('Tasks.deadline IS NULL'))
                ->orderByAsc('Tasks.deadline')
                ->orderByDesc('Tasks.priority')
                ->orderByAsc('Tasks.created');
        }
        $tasks = $list->all();

        /** @var \App\Model\Table\UsersTable $UsersTable */
        $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
        $users = $UsersTable->fetchForCompany($this->getCurrentUser()->get('company_id'));

        $this->set(compact('tasks', 'filter', 'users', 'folders', 'counts', 'status', 'search', 'defaultFolderId'));
    }

    /**
     * Edit method
     *
     * @param string|null $id Task id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        if ($id) {
            $task = $this->Tasks->get($id);
        } else {
            $task = $this->Tasks->newEmptyEntity();
            $task->owner_id = $this->getCurrentUser()->get('company_id');
            $task->user_id = $this->getCurrentUser()->id;
        }

        $this->Authorization->authorize($task);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $requestData = $this->getRequest()->getData();

            // CakePHP does not auto-parse raw JSON bodies; decode manually if needed
            if (
                empty($requestData) &&
                str_contains($this->getRequest()->getHeaderLine('Content-Type'), 'application/json')
            ) {
                $requestData = (array)json_decode((string)$this->getRequest()->getBody(), true);
            }

            /** @var \App\Model\Table\TasksFoldersTable $TasksFolders */
            $TasksFolders = TableRegistry::getTableLocator()->get('TasksFolders');
            $companyId = (string)$this->getCurrentUser()->get('company_id');
            $folders = $TasksFolders->listForOwner($companyId);

            // a task without a folder goes to the default folder of the company (e.g. Roundcube requests)
            if (!array_key_exists('folder_id', $requestData) && $task->folder_id) {
                // A partial edit does not move an existing task.
                $requestData['folder_id'] = $task->folder_id;
            } elseif (empty($requestData['folder_id'])) {
                $requestData['folder_id'] = array_key_first($folders);
            }

            // owner, author and id are never taken from the request
            $task = $this->Tasks->patchEntity($task, $requestData, ['fields' => [
                'folder_id', 'tasker_id', 'title', 'descript', 'started', 'deadline', 'completed', 'priority',
                'model', 'foreign_id', 'message_guid',
            ]]);

            // the list and the assignee must belong to the company of the user
            if (!isset($folders[(string)$task->folder_id])) {
                $task->setError('folder_id', ['company' => __d('tasks', 'Folder does not exist.')]);
            }
            if (!empty($task->tasker_id)) {
                /** @var \App\Model\Table\UsersTable $UsersTable */
                $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
                $companyUsers = $UsersTable->fetchForCompany($companyId, ['inactive' => true]);
                if (!isset($companyUsers[$task->tasker_id])) {
                    $task->setError('tasker_id', ['company' => __d('tasks', 'User not found.')]);
                }
            }

            if ($this->Tasks->save($task)) {
                if ($this->wantsJson()) {
                    return $this->jsonResponse(['success' => true, 'id' => $task->id]);
                }

                $this->Flash->success(__d('tasks', 'The task has been saved.'));

                return $this->redirect(['action' => 'index']);
            } else {
                // the popup on the dashboard shows the form with the errors again
                $isPopup = $this->getRequest()->is('ajax')
                    && !str_contains($this->getRequest()->getHeaderLine('Content-Type'), 'application/json');
                if (!$isPopup && $this->wantsJson()) {
                    return $this->jsonResponse(['success' => false, 'errors' => $task->getErrors()], 422);
                }

                $this->Flash->error(__d('tasks', 'The task could not be saved. Please, try again.'));
            }
        }

        /** @var \App\Model\Table\TasksFoldersTable $TasksFolders */
        $TasksFolders = TableRegistry::getTableLocator()->get('TasksFolders');
        $folders = $TasksFolders->listForOwner($this->getCurrentUser()->get('company_id'));
        $defaultFolderId = (string)array_key_first($folders);

        /** @var \App\Model\Table\UsersTable $UsersTable */
        $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
        $users = $UsersTable->fetchForCompany($this->getCurrentUser()->get('company_id'));

        $this->set(compact('task', 'folders', 'users', 'defaultFolderId'));

        return null;
    }

    /**
     * Toggle completed
     *
     * @param string|null $id Task id.
     * @return \Cake\Http\Response|null
     */
    public function toggle(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put', 'patch']);

        $task = $this->Tasks->get($id);
        if (empty($task->completed)) {
            $task->completed = new DateTime();
        } else {
            $task->completed = null;
        }

        $this->Authorization->authorize($task, 'edit');

        $saved = (bool)$this->Tasks->save($task);

        if ($this->wantsJson()) {
            return $this->jsonResponse(
                ['success' => $saved, 'completed' => !empty($task->completed)],
                $saved ? 200 : 422,
            );
        }

        if (!$saved) {
            $this->Flash->error(__d('tasks', 'The task could not be saved. Please, try again.'));
        }

        return $this->redirect($this->getRequest()->referer() ?? ['action' => 'index']);
    }

    /**
     * Delete method
     *
     * @param string|null $id Task id.
     * @return \Cake\Http\Response|null
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);

        $task = $this->Tasks->get($id);

        $this->Authorization->authorize($task);

        $deleted = $this->Tasks->delete($task);

        if ($this->wantsJson()) {
            return $this->jsonResponse(['success' => $deleted], $deleted ? 200 : 422);
        }

        if ($deleted) {
            $this->Flash->success(__d('tasks', 'The task has been deleted.'));
        } else {
            $this->Flash->error(__d('tasks', 'The task could not be deleted. Please, try again.'));
        }

        return $this->redirect(['action' => 'index']);
    }
}
