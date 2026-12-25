<?php
declare(strict_types=1);

namespace Documents\Controller;

use Cake\Core\Plugin;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validation;
use Documents\Filter\TravelOrdersFilter;
use Documents\Lib\TravelOrderHistory;
use Documents\Lib\TravelOrdersExport;
use Documents\Lib\TravelSettlement;
use Documents\Model\Entity\TravelOrder;
use LogicException;

/**
 * TravelOrders Controller
 *
 * @property \Documents\Model\Table\TravelOrdersTable $TravelOrders
 * @property \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters
 */
class TravelOrdersController extends BaseDocumentsController
{
    /**
     * @var string $documentsScope
     */
    public string $documentsScope = 'TravelOrders';

    /**
     * Index method
     *
     * @return \Cake\Http\Response|null Renders view
     */
    public function index(): ?Response
    {
        /** @var \Documents\Model\Entity\DocumentsCounter|\Cake\Http\Response $counter */
        $counter = parent::index();

        if ($counter instanceof Response) {
            return $counter;
        }

        $docFilter = new TravelOrdersFilter($this->getRequest()->getQuery('q', ''));

        // build filter params from query state
        $filter['counter'] = $counter->id;
        $filter['order'] = 'TravelOrders.counter DESC';
        if ($docFilter->get('status') !== null) {
            $filter['status'] = (string)$docFilter->get('status');
        }
        if ($docFilter->get('employee') !== null) {
            $filter['employee'] = (string)$docFilter->get('employee');
        }
        if ($docFilter->get('sort') !== null) {
            $filter['sort'] = (string)$docFilter->get('sort');
        }
        $terms = $docFilter->getFields()['terms'] ?? [];
        if (!empty($terms)) {
            $filter['search'] = implode(' ', $terms);
        }

        $params = $this->TravelOrders->filter($filter);

        $visible = $this->Authorization->applyScope($this->TravelOrders->find());
        if (!$visible instanceof SelectQuery) {
            throw new LogicException('Expected a scoped travel order query.');
        }
        $query = (clone $visible)
            ->select([
                'id', 'owner_id', 'entered_by_id', 'signed_at', 'attachments_count', 'no', 'dat_task',
                'title', 'descript', 'was_issued',
                'total', 'departure', 'arrival', 'status', 'Employees.name', 'employee_id',
            ])
            ->contain(['Employees'])
            ->where($params['conditions'])
            ->orderBy($params['order']);

        $data = $this->paginate($query);

        $dateSpan = $this->TravelOrders->maxSpan($filter['counter'], clone $visible);

        // status counts (unfiltered by status/employee for accurate badges)
        $baseFilter = ['counter' => $counter->id];
        $baseParams = $this->TravelOrders->filter($baseFilter);
        $statusCounts = $this->TravelOrders->statusCounts($baseParams['conditions'], clone $visible);
        $openCount = 0;
        $closedCount = 0;
        $closedStatuses = [
            TravelOrder::STATUS_COMPLETED, TravelOrder::STATUS_DECLINED, TravelOrder::STATUS_CANCELLED,
        ];
        foreach ($statusCounts as $s => $c) {
            if (in_array($s, $closedStatuses, true)) {
                $closedCount += $c;
            } else {
                $openCount += $c;
            }
        }

        // employees on this counter for the dropdown (admin only)
        $employees = [];
        if ($this->getCurrentUser()->hasRole('admin')) {
            /** @var \App\Model\Table\UsersTable $UsersTable */
            $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
            $employees = $UsersTable->fetchForCompany($this->getCurrentUser()->get('company_id'));
        }

        $this->set(compact('data', 'dateSpan', 'docFilter', 'statusCounts', 'openCount', 'closedCount', 'employees'));

        return null;
    }

    /**
     * Apply the requested action only if the entire selection is still eligible.
     */
    public function bulk(): ?Response
    {
        $request = $this->getRequest();
        $request->allowMethod(['post']);
        $redirect = ['action' => 'index', '?' => $request->getQuery()];
        $action = $request->getData('action');
        $ids = $request->getData('ids');
        // The protected version fields already identify every order on the review form.
        $versions = $request->getData('versions');
        if ($request->getData('reviewed') && is_array($versions) && $ids === null) {
            $ids = array_keys($versions);
        }
        $counterId = $request->getQuery('counter');
        $error = __d('documents', 'This action is unavailable for the selected travel orders.');

        $actions = ['print', 'delete', ...array_keys(TravelOrder::WORKFLOW_STATUSES)];
        if (
            !in_array($action, $actions, true)
            || !is_string($counterId) || !Validation::uuid($counterId)
            || !is_array($ids) || !$ids || !array_is_list($ids)
            || !array_all($ids, fn($id) => is_string($id) && Validation::uuid($id))
        ) {
            $this->Authorization->skipAuthorization();
            $this->Flash->error($error);

            return $this->redirect($redirect);
        }

        $counter = $this->fetchTable('Documents.DocumentsCounters')->get($counterId);
        $this->Authorization->authorize($counter, 'view');
        $permission = $action === 'print' ? 'view' : $action;
        $exporter = $action === 'print' ? new TravelOrdersExport() : null;
        $query = $exporter ? $exporter->find([]) : $this->TravelOrders->find();
        if (in_array($action, ['approve', 'process', 'cancel'], true)) {
            $query->contain(['Employees', 'TravelOrdersMileages', 'TravelOrdersExpenses', 'Attachments']);
        }
        /** @var array<\Documents\Model\Entity\TravelOrder> $orders */
        $orders = $this->Authorization->applyScope($query, 'index')
            ->where(['TravelOrders.counter_id' => $counterId, 'TravelOrders.id IN' => $ids])
            ->toArray();
        if (
            count($orders) !== count($ids)
            || (!$counter->active && $action !== 'print')
            || !array_all($orders, fn($order) => $this->Authorization->can($order, $permission))
        ) {
            $this->Flash->error($error);

            return $this->redirect($redirect);
        }

        if ($exporter) {
            $pdf = $exporter->export('pdf', $orders);
            if ($pdf) {
                return $exporter->response('pdf', $pdf);
            }
            $this->Flash->error(__d('documents', 'Error exporting to specified format.'));

            return $this->redirect($redirect);
        }

        return $this->applySelection($orders, $action, $redirect);
    }

    /**
     * @param array<\Documents\Model\Entity\TravelOrder> $orders
     */
    private function applySelection(array $orders, string $action, array $redirect): ?Response
    {
        $request = $this->getRequest();
        $review = in_array($action, ['approve', 'process', 'cancel'], true);
        if ($review && (!$request->is('post') || !$request->getData('reviewed'))) {
            $this->set(compact('orders', 'action'));
            $this->viewBuilder()->setTemplate('review');

            return null;
        }
        // Older open sign dialogs submit CakePHP's implicit PUT for an existing entity.
        $request->allowMethod($action === 'sign' ? ['post', 'put'] : ['post']);
        $user = $this->getCurrentUser();
        $error = null;
        $result = $this->TravelOrders->getConnection()->transactional(function () use (
            $orders,
            $action,
            $user,
            $request,
            $review,
            &$error,
        ) {
            if ($action === 'delete') {
                return $this->TravelOrders->deleteMany($orders, ['actor' => $user->id]) !== false;
            }
            foreach ($orders as $order) {
                $revision = $review ? $request->getData('versions.' . $order->id) : $request->getData('revision');
                if (
                    ($review || ($action === 'sign' && $revision !== null))
                    && (string)$revision !== (string)$order->revision
                ) {
                    $error = __d('documents', 'The order has changed. Reload and review it again.');

                    return false;
                }
                $error = $this->TravelOrders->transition($order, $action, $user, $request->getData());
                if ($error) {
                    $error = h($order->no) . ' — ' . $error;

                    return false;
                }
            }

            return true;
        });
        if (!$result) {
            $this->Flash->error(
                $error ?: __d('documents', 'Could not update the selected travel orders. Please, try again.'),
            );
        } else {
            $this->Flash->success(__d('documents', 'The action was applied to all selected travel orders.'));
        }

        return $this->redirect($redirect);
    }

    /**
     * View method
     *
     * @param string|null $id Travel Order id.
     * @return \Cake\Http\Response|void Renders view
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function view(?string $id = null)
    {
        $containTables = [
            'DocumentsCounters', 'TravelOrdersMileages', 'TravelOrdersExpenses',
            'EnteredBy', 'ApprovedBy', 'ProcessedBy', 'Attachments',
            'Logs' => ['Users'],
            'TplHeaders', 'TplBodies', 'TplFooters',
        ];
        if (Plugin::isLoaded('Projects')) {
            $containTables[] = 'Projects';
        }

        parent::view($id, $containTables);
    }

    /**
     * Edit method
     *
     * @param string|null $id Travel Order id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        $containTables = [];

        $request = $this->getRequest();
        $document = $this->TravelOrders->parseRequest($request, $id);
        if ($request->is(['post', 'put', 'patch'])) {
            if (!$document->isNew() && (string)$request->getData('revision') !== (string)$document->revision) {
                $this->Authorization->authorize($document, 'edit');
                $this->Flash->error(__d('documents', 'This order has changed. Reload it and review your changes.'));

                return $this->redirect(['action' => 'edit', $id]);
            }
            $data = array_intersect_key($request->getData(), array_flip([
                'location', 'title', 'descript', 'dat_issue', 'dat_task', 'departure', 'arrival',
                'vehicle_title', 'vehicle_registration', 'vehicle_owner', 'advance', 'dat_advance',
                'project_id', 'employee_id', 'referer', 'transport', 'taskee',
            ]));
            $data['transport'] = implode(',', array_intersect(
                array_keys(TravelSettlement::transports()),
                (array)($data['transport'] ?? []),
            ));
            if (!$this->getCurrentUser()->hasRole('admin')) {
                $data['employee_id'] = $this->getCurrentUser()->id;
            }
            $this->setRequest($request->withParsedBody($data));
        }

        // for sidebar
        $this->set('currentCounter', $document->documents_counter->id);

        $projects = [];
        if (Plugin::isLoaded('Projects')) {
            /** @var \Projects\Model\Table\ProjectsTable $ProjectsTable */
            $ProjectsTable = TableRegistry::getTableLocator()->get('Projects.Projects');
            $projectsQuery = $this->Authorization->applyScope($ProjectsTable->find(), 'index');
            $projects = $ProjectsTable->findForOwner($this->getCurrentUser()->company_id, $projectsQuery);
        }

        /** @var \App\Model\Table\UsersTable $UsersTable */
        $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
        $users = $UsersTable->fetchForCompany($this->getCurrentUser()->get('company_id'));

        $this->set(compact('projects', 'users'));

        if ($document->isNew()) {
            $document->entered_by_id = $this->getCurrentUser()->get('id');
            $document->entered_at = new DateTime();
        }

        return parent::edit($document, $containTables);
    }

    /**
     * Download the audit trail scoped to the current company.
     */
    public function history(string $id): Response
    {
        $order = $this->TravelOrders->get($id);
        $this->Authorization->authorize($order, 'view');
        $history = new TravelOrderHistory($this->TravelOrders->getConnection());

        return $this->getResponse()->withType('json')->withDownload('travel-order-' . $id . '.json')
            ->withStringBody(json_encode(
                $history->entries($id, $this->getCurrentUser()->get('company_id')),
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
            ));
    }

    /**
     * Review and approve the selected journey.
     */
    public function approve(string $id): ?Response
    {
        return $this->workflow($id, 'approve');
    }

    /**
     * Review the settlement and confirm the payment basis.
     */
    public function process(string $id): ?Response
    {
        return $this->workflow($id, 'process');
    }

    /**
     * Retain the order with a cancellation reason.
     */
    public function cancel(string $id): ?Response
    {
        return $this->workflow($id, 'cancel');
    }

    /**
     * Return an order to the author.
     */
    public function decline(string $id): ?Response
    {
        return $this->workflow($id, 'decline');
    }

    /**
     * Submit costs for final review.
     */
    public function submit(string $id): ?Response
    {
        return $this->workflow($id, 'submit');
    }

    /**
     * Record the signature of the person submitting the order.
     */
    public function sign(string $id): ?Response
    {
        return $this->workflow($id, 'sign');
    }

    /**
     * Apply the same checks for a single order as for a bulk request.
     */
    private function workflow(string $id, string $action): ?Response
    {
        $document = $this->TravelOrders->get($id, contain: [
            'DocumentsCounters', 'Employees', 'TravelOrdersMileages', 'TravelOrdersExpenses', 'Attachments',
        ]);
        $this->Authorization->authorize($document, $action);
        if ($action === 'sign' && $this->getRequest()->is('get')) {
            $this->set(compact('document'));

            return null;
        }

        return $this->applySelection([$document], $action, ['action' => 'view', $id]);
    }
}
