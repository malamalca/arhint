<?php
declare(strict_types=1);

namespace App\Controller;

use Cake\Event\EventInterface;
use Cake\Http\Response;

/**
 * TasksFolders Controller
 *
 * @property \App\Model\Table\TasksFoldersTable $TasksFolders
 */
class TasksFoldersController extends AppController
{
    /**
     * beforeFilter callback
     *
     * @param \Cake\Event\EventInterface $event Event object
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        $this->FormProtection->setConfig('unlockedActions', ['edit', 'delete', 'reorder']);
    }

    /**
     * JSON response for the task lists manager on the dashboard.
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
     * @return \Cake\Http\Response|void
     */
    public function index()
    {
        // the folders manager does not show the default folder; clients reading JSON get all folders
        $tasksFolders = $this->TasksFolders->listForOwner(
            (string)$this->getCurrentUser()->get('company_id'),
            $this->getRequest()->is('json'),
        );
        $this->Authorization->skipAuthorization();

        // open and all tasks of each list; deleting a list deletes all of its tasks
        $counts = [];
        if (!$this->getRequest()->is('json')) {
            $Tasks = $this->fetchTable('Tasks');
            $query = $Tasks->find();
            $rows = $query
                ->select([
                    'folder_id',
                    'total' => $query->func()->count('*'),
                    'open' => $query->func()->sum(
                        $query->expr()->case()->when(['Tasks.completed IS' => null])->then(1)->else(0),
                    ),
                ])
                ->where(['Tasks.owner_id' => $this->getCurrentUser()->get('company_id')])
                ->groupBy('Tasks.folder_id')
                ->disableHydration()
                ->all();
            foreach ($rows as $row) {
                $counts[(string)$row['folder_id']] = ['open' => (int)$row['open'], 'total' => (int)$row['total']];
            }
        }

        $this->set(compact('tasksFolders', 'counts'));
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
            $folder = $this->TasksFolders->get($id);
        } else {
            $folder = $this->TasksFolders->newEmptyEntity();
            $folder->owner_id = $this->getCurrentUser()->company_id ?? '';
            $folder->user_created = true;
            $last = $this->TasksFolders->find()
                ->where(['TasksFolders.owner_id' => $folder->owner_id])
                ->orderByDesc('TasksFolders.sort')
                ->first();
            $folder->sort = $last ? (int)$last->sort + 1 : 0;
        }

        $this->Authorization->authorize($folder);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $folder = $this->TasksFolders->patchEntity($folder, $this->getRequest()->getData(), [
                'fields' => ['title'],
            ]);

            $saved = (bool)$this->TasksFolders->save($folder);
            if ($this->getRequest()->is('ajax')) {
                return $this->jsonResponse(
                    ['success' => $saved, 'id' => $folder->id, 'errors' => $folder->getErrors()],
                    $saved ? 200 : 422,
                );
            }

            if ($saved) {
                $this->Flash->success(__d('tasks', 'The folder has been saved.'));

                return $this->redirect([
                    'controller' => 'Tasks',
                    'action' => 'index',
                    '?' => ['folder' => $folder->id],
                ]);
            } else {
                $this->Flash->error(__d('tasks', 'The folder could not be saved. Please, try again.'));
            }
        }

        $this->set(compact('folder'));

        return null;
    }

    /**
     * Stores the order of the lists from the task lists manager (POST `ids[]`).
     *
     * @return \Cake\Http\Response
     */
    public function reorder(): Response
    {
        $this->getRequest()->allowMethod(['post']);
        // only lists of the user's company are changed (see TasksFoldersTable::reorder())
        $this->Authorization->skipAuthorization();

        $this->TasksFolders->reorder(
            (string)$this->getCurrentUser()->get('company_id'),
            (array)$this->getRequest()->getData('ids'),
        );

        return $this->jsonResponse(['success' => true]);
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

        $tasksFolder = $this->TasksFolders->get($id);

        $this->Authorization->authorize($tasksFolder);

        $deleted = $this->TasksFolders->delete($tasksFolder);
        if ($this->getRequest()->is('ajax')) {
            return $this->jsonResponse(['success' => $deleted], $deleted ? 200 : 422);
        }

        if ($deleted) {
            $this->Flash->success(__d('tasks', 'The folder has been deleted.'));
        } else {
            $this->Flash->error(__d('tasks', 'The folder could not be deleted. Please, try again.'));
        }

        return $this->redirect(['controller' => 'Tasks', 'action' => 'index']);
    }
}
