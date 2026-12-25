<?php
declare(strict_types=1);

namespace Projects\Controller;

use Cake\Event\EventInterface;
use Cake\Http\Response;
use InvalidArgumentException;
use Projects\Lib\KnowledgeBase\KbCalendar;
use Projects\Lib\KnowledgeBase\KbService;
use Projects\Lib\KnowledgeBase\StaleKnowledgeBaseException;
use Projects\Model\Entity\Project;

class ProjectsKnowledgeController extends AppController
{
    /**
     * @param \Cake\Event\EventInterface $event Event.
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        // The page sends these with the CSRF token of the page in a header.
        $this->FormProtection->setConfig('unlockedActions', ['calendar']);
    }

    /**
     * Add a deadline to the personal calendar of the user, or take it out again with `remove`.
     *
     * @param string|null $projectId Project id.
     * @return \Cake\Http\Response
     */
    public function calendar(?string $projectId = null): Response
    {
        $this->request->allowMethod('post');
        $project = $this->loadProject($projectId, 'knowledgeBaseCalendar');

        $itemId = (string)$this->request->getData('item_id');
        $remove = $this->request->getData('remove') === '1';
        $calendar = new KbCalendar();
        try {
            if ($remove) {
                $calendar->unsubscribe((string)$project->id, $itemId, (string)$this->getCurrentUser()->get('id'));
            } else {
                $calendar->subscribe((string)$project->id, $itemId, $this->getCurrentUser());
            }
        } catch (InvalidArgumentException) {
            return $this->json(['error' => __d('projects', 'The deadline cannot be added to the calendar.')])
                ->withStatus(422);
        }

        return $this->json(['linked' => !$remove]);
    }

    /**
     * Close an open warning, deadline or question. POST only.
     *
     * @param string|null $projectId Project id.
     * @return \Cake\Http\Response|null
     */
    public function resolve(?string $projectId = null): ?Response
    {
        $this->request->allowMethod('post');
        $project = $this->loadProject($projectId);

        try {
            (new KbService())->resolve(
                $project,
                (string)$this->request->getData('item_id'),
                (string)$this->getCurrentUser()->get('id'),
            );
            $this->Flash->success(__d('projects', 'The item has been closed.'));
        } catch (InvalidArgumentException | StaleKnowledgeBaseException) {
            $this->Flash->error(__d('projects', 'The item could not be closed. It may have been changed meanwhile.'));
        }

        return $this->redirect(['controller' => 'Projects', 'action' => 'view', $project->id]);
    }

    /**
     * @param string|null $projectId Project id.
     * @param string $action Policy action the user needs.
     * @return \Projects\Model\Entity\Project
     */
    private function loadProject(?string $projectId, string $action = 'knowledgeBase'): Project
    {
        /** @var \Projects\Model\Entity\Project $project */
        $project = $this->fetchTable('Projects.Projects')->get($projectId);
        $this->Authorization->authorize($project, $action);

        return $project;
    }

    /**
     * @param array<string, mixed> $data Data.
     * @return \Cake\Http\Response
     */
    private function json(array $data): Response
    {
        return $this->response->withType('application/json')->withStringBody((string)json_encode($data));
    }
}
