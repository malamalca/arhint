<?php
declare(strict_types=1);

namespace App\Controller;

use App\AppPluginsEnum;
use App\Lib\CalendarUtils;
use Cake\Event\Event;
use Cake\Event\EventInterface;
use Cake\Http\Exception\UnauthorizedException;
use Cake\Http\Response;
use Cake\I18n\Date;

/**
 * Events Controller
 *
 * @property \App\Model\Table\EventsTable $Events
 * @method \Cake\Datasource\ResultSetInterface|\Cake\ORM\ResultSet paginate($object = null, array $settings = [])
 */
class EventsController extends AppController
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

        if ($this->hasCurrentUser() && !$this->getCurrentUser()->hasAccess(AppPluginsEnum::Calendar)) {
            throw new UnauthorizedException(__d('calendar', 'No Access'));
        }
        $request = $this->getRequest();
        if ($request->getParam('legacyCalendar') && $request->is('get')) {
            $this->Authorization->skipAuthorization();
            $event->setResult($this->redirect([
                'controller' => 'Events',
                'action' => $request->getParam('action'),
                ...(array)$request->getParam('pass', []),
                '?' => $request->getQueryParams(),
            ], 301));

            return;
        }
        if ($this->hasCurrentUser()) {
            $this->getEventManager()->dispatch(new Event('Calendar.Events.beforeRead', $this, [
                'userId' => $this->getCurrentUser()->id,
            ]));
        }
    }

    /**
     * Index method
     *
     * @return \Cake\Http\Response|void Renders view
     */
    public function index()
    {
        $filter = $this->getRequest()->getQueryParams();

        $calendarId = $this->getCurrentUser()->get('id');
        if ($this->getRequest()->getQuery('kind') == 'public') {
            $calendarId = $this->getCurrentUser()->get('company_id');
        }

        $params = array_merge_recursive([
            'contain' => [],
            'conditions' => ['calendar_id' => $calendarId],
            'order' => ['Events.dat_start ASC'],
        ], $this->Events->filter($filter));

        $events = $this->Authorization->applyScope($this->Events->find())
            ->select()
            ->where($params['conditions'])
            ->contain($params['contain'])
            ->orderBy($params['order'])
            ->all();

        $this->set(compact('events', 'filter'));
    }

    /**
     * Calendar card of the dashboard; with the query parameter `apply` the filter of the card is changed.
     *
     * @return void
     */
    public function card(): void
    {
        $requestFilter = $this->getRequest()->getQuery('apply') ? $this->getRequest()->getQueryParams() : null;

        $miniMonth = Date::parseDate((string)$this->getRequest()->getQuery('month') . '-01', 'yyyy-MM-dd');

        $this->set(CalendarUtils::cardData($this, $requestFilter, $miniMonth));
    }

    /**
     * Mini month grid of the filter of the calendar card; days with events are marked.
     *
     * @return void
     */
    public function month(): void
    {
        $month = Date::parseDate((string)$this->getRequest()->getQuery('month') . '-01', 'yyyy-MM-dd')
            ?? Date::today();
        $filter = CalendarUtils::cardFilter($this->getRequest()->getQueryParams());

        $this->set(CalendarUtils::monthData($this, $month, CalendarUtils::calendarId($this, $filter)));
        $this->set('filter', $filter);
    }

    /**
     * View method
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response|void Renders view
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function view(?string $id = null)
    {
        $event = $this->Events->get($id);

        $this->Authorization->authorize($event);

        $this->set(compact('event'));
    }

    /**
     * Edit method
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        if ($id) {
            $event = $this->Events->get($id);
        } else {
            $event = $this->Events->newEmptyEntity();
            $event->calendar_id = $this->getCurrentUser()->get('id');
        }

        $this->Authorization->authorize($event);

        $source = $id ? $this->getEventManager()->dispatch(new Event('Calendar.Events.editSource', $this, [
            'eventId' => $event->id,
        ]))->getResult() : null;
        if ($source) {
            return $this->redirect($source);
        }

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            if ($this->getRequest()->getData('delete') == 'delete') {
                if ($this->Events->delete($event)) {
                    $this->Flash->success(__d('calendar', 'The event has been deleted.'));
                } else {
                    $this->Flash->error(__d('calendar', 'The event could not be deleted. Please, try again.'));
                }

                $referer = $this->getRequest()->getData('referer');

                return $this->redirect($referer ?? ['action' => 'index']);
            }

            $this->Events->patchEntity($event, $this->getRequest()->getData(), [
                'accessibleFields' => ['calendar_id' => false, 'created' => false, 'modified' => false],
            ]);
            if ($this->Events->save($event)) {
                $this->Flash->success(__d('calendar', 'The event has been saved.'));

                $referer = $this->getRequest()->getData('referer', ['action' => 'index']);

                return $this->redirect($referer);
            }
            $this->Flash->error(__d('calendar', 'The event could not be saved. Please, try again.'));
        }

        $this->set(compact('event'));

        return null;
    }

    /**
     * Delete method
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        $event = $this->Events->get($id);
        $this->Authorization->authorize($event);

        if ($this->Events->delete($event)) {
            $this->Flash->success(__d('calendar', 'The event has been deleted.'));
        } else {
            $this->Flash->error(__d('calendar', 'The event could not be deleted. Please, try again.'));
        }

        $referer = $this->getRequest()->getData('referer', ['action' => 'index']);

        return $this->redirect($referer);
    }
}
