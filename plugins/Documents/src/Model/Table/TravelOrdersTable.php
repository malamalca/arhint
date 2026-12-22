<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use App\Model\Entity\User;
use ArrayObject;
use Cake\Core\Plugin;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\ServerRequest;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Documents\Lib\TravelOrderHistory;
use Documents\Lib\TravelSettlement;
use Documents\Model\Entity\TravelOrder;

/**
 * TravelOrders Model
 *
 * @property \Documents\Model\Table\OwnersTable&\Cake\ORM\Association\BelongsTo $Owners
 * @property \Documents\Model\Table\PayersTable&\Cake\ORM\Association\BelongsTo $Payers
 * @property \App\Model\Table\UsersTable&\Cake\ORM\Association\BelongsTo $Employees
 * @property \Documents\Model\Table\VehiclesTable&\Cake\ORM\Association\BelongsTo $Vehicles
 * @property \Documents\Model\Table\CountersTable&\Cake\ORM\Association\BelongsTo $Counters
 * @property \Documents\Model\Table\TplHeadersTable&\Cake\ORM\Association\BelongsTo $TplHeaders
 * @property \Documents\Model\Table\TplBodiesTable&\Cake\ORM\Association\BelongsTo $TplBodies
 * @property \Documents\Model\Table\TplFootersTable&\Cake\ORM\Association\BelongsTo $TplFooters
 * @method \Documents\Model\Entity\TravelOrder newEmptyEntity()
 * @method \Documents\Model\Entity\TravelOrder newEntity(array $data, array $options = [])
 * @method \Documents\Model\Entity\TravelOrder[] newEntities(array $data, array $options = [])
 * @method \Documents\Model\Entity\TravelOrder get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Documents\Model\Entity\TravelOrder findOrCreate($search, array<array-key, mixed>|callable|null $callback = null, $options = [])
 * @method \Documents\Model\Entity\TravelOrder patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \Documents\Model\Entity\TravelOrder[] patchEntities(iterable $entities, array $data, array $options = [])
 * @method \Documents\Model\Entity\TravelOrder|false save(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @mixin \Cake\ORM\Behavior\TimestampBehavior
 */
class TravelOrdersTable extends Table
{
    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('travel_orders');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');

        $this->belongsTo('DocumentsCounters', [
            'foreignKey' => 'counter_id',
            'className' => 'Documents\Model\Table\DocumentsCountersTable',
        ]);

        $this->belongsTo('Employees', [
            'className' => 'App\Model\Table\UsersTable',
            'foreignKey' => 'employee_id',
            'dependent' => true,
        ]);

        $this->belongsTo('Payers', [
            'className' => 'Documents\Model\Table\DocumentsClientsTable',
            'foreignKey' => 'payer_id',
            'dependent' => true,
        ]);

        if (Plugin::isLoaded('Projects')) {
            $this->belongsTo('Projects', [
                'foreignKey' => 'project_id',
                'className' => 'Projects\Model\Table\ProjectsTable',
            ]);
        }

        $this->hasMany('TravelOrdersMileages', [
            'foreignKey' => 'travel_order_id',
            'className' => 'Documents\Model\Table\TravelOrdersMileagesTable',
            'dependent' => true,
        ]);

        $this->hasMany('TravelOrdersExpenses', [
            'foreignKey' => 'travel_order_id',
            'className' => 'Documents\Model\Table\TravelOrdersExpensesTable',
            'dependent' => true,
        ]);

        $this->hasMany('App.Attachments', [
            'foreignKey' => 'foreign_id',
            'conditions' => ['Attachments.model' => 'TravelOrder'],
            'dependent' => true,
        ]);
        $this->hasMany('App.Logs', [
            'foreignKey' => 'foreign_id',
            'conditions' => ['Logs.model' => 'TravelOrder'],
            'dependent' => true,
        ]);

        $this->belongsTo('EnteredBy', [
            'className' => 'App\Model\Table\UsersTable',
            'foreignKey' => 'entered_by_id',
        ]);

        $this->belongsTo('ApprovedBy', [
            'className' => 'App\Model\Table\UsersTable',
            'foreignKey' => 'approved_by_id',
        ]);

        $this->belongsTo('ProcessedBy', [
            'className' => 'App\Model\Table\UsersTable',
            'foreignKey' => 'processed_by_id',
        ]);

        $this->belongsTo('TplHeaders', [
            'foreignKey' => 'tpl_header_id',
            'className' => 'Documents\Model\Table\DocumentsTemplatesTable',
        ]);

        $this->belongsTo('TplBodies', [
            'foreignKey' => 'tpl_body_id',
            'className' => 'Documents\Model\Table\DocumentsTemplatesTable',
        ]);

        $this->belongsTo('TplFooters', [
            'foreignKey' => 'tpl_footer_id',
            'className' => 'Documents\Model\Table\DocumentsTemplatesTable',
        ]);
    }

    /**
     * Default validation rules.
     *
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->uuid('id')
            ->allowEmptyString('id', null, 'create');

        $validator
            ->scalar('doc_type')
            ->maxLength('doc_type', 5)
            ->allowEmptyString('doc_type');

        $validator
            ->integer('attachments_count')
            ->notEmptyString('attachments_count');

        $validator
            ->scalar('no')
            ->maxLength('no', 50)
            ->allowEmptyString('no');

        $validator
            ->date('dat_issue')
            ->allowEmptyDate('dat_issue');

        $validator
            ->scalar('location')
            ->maxLength('location', 200)
            ->allowEmptyString('location');

        $validator
            ->scalar('descript')
            ->allowEmptyString('descript');

        $validator
            ->scalar('title')
            ->maxLength('title', 200)
            ->notEmptyString('title');

        $validator
            ->scalar('taskee')
            ->maxLength('taskee', 200)
            ->allowEmptyString('taskee');

        $validator
            ->date('dat_task')
            ->notEmptyDate('dat_task');

        $validator
            ->dateTime('departure')
            ->allowEmptyDateTime('departure');

        $validator
            ->dateTime('arrival')
            ->allowEmptyDateTime('arrival');

        $validator
            ->scalar('vehicle_registration')
            ->maxLength('vehicle_registration', 200)
            ->allowEmptyString('vehicle_registration');

        $validator
            ->scalar('vehicle_owner')
            ->maxLength('vehicle_owner', 200)
            ->allowEmptyString('vehicle_owner');

        $validator
            ->decimal('advance')
            ->allowEmptyString('advance');

        $validator
            ->date('dat_advance')
            ->allowEmptyDate('dat_advance');

        $validator
            ->decimal('total')
            ->allowEmptyString('total');

        $validator
            ->scalar('status')
            ->maxLength('status', 30)
            ->notEmptyString('status');

        return $validator;
    }

    /**
     * Returns a rules checker object that will be used for validating
     * application integrity.
     *
     * @param \Cake\ORM\RulesChecker $rules The rules object to be modified.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        /*$rules->add($rules->existsIn('owner_id', 'Owners'), ['errorField' => 'owner_id']);
        $rules->add($rules->existsIn('payer_id', 'Payers'), ['errorField' => 'payer_id']);
        $rules->add($rules->existsIn('employee_id', 'Employees'), ['errorField' => 'employee_id']);
        $rules->add($rules->existsIn('vehicle_id', 'Vehicles'), ['errorField' => 'vehicle_id']);
        $rules->add($rules->existsIn('counter_id', 'Counters'), ['errorField' => 'counter_id']);
        $rules->add($rules->existsIn('tpl_header_id', 'TplHeaders'), ['errorField' => 'tpl_header_id']);
        $rules->add($rules->existsIn('tpl_body_id', 'TplBodies'), ['errorField' => 'tpl_body_id']);
        $rules->add($rules->existsIn('tpl_footer_id', 'TplFooters'), ['errorField' => 'tpl_footer_id']);*/

        return $rules;
    }

    /**
     * New travel orders inherit the counter's default print templates
     * unless templates were already set (e.g. when duplicating).
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \Cake\Datasource\EntityInterface $entity Travel order.
     * @param \ArrayObject<string, mixed> $options Save options.
     * @return void
     */
    public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $history = new TravelOrderHistory($this->getConnection());
        if (!$entity->isNew()) {
            $old = $history->lock($entity->id);
            if (
                !$old || (int)$old['revision'] !== (int)$entity->revision
                || $old['owner_id'] !== $entity->owner_id || $old['counter_id'] !== $entity->counter_id
                || ($entity->isDirty('status') && empty($options['transition']))
            ) {
                $entity->setError('status', __d('documents', 'The order has changed. Reload and review it again.'));
                $event->stopPropagation();
                $event->setResult(false);

                return;
            }
            $history->record($entity->id, 'before', $options['actor'] ?? null);
            $entity->revision = (int)$old['revision'] + 1;
            $changed = array_diff($entity->getDirty(), [
                'revision', 'modified', 'tpl_header_id', 'tpl_body_id', 'tpl_footer_id', 'attachments_count',
            ]);
            if ($changed && empty($options['transition']) && empty($options['recalculate'])) {
                if (in_array($old['status'], [TravelOrder::STATUS_COMPLETED, TravelOrder::STATUS_CANCELLED], true)) {
                    $event->stopPropagation();
                    $event->setResult(false);

                    return;
                }
                if ($old['status'] !== TravelOrder::STATUS_DRAFT) {
                    $entity->was_issued = true;
                }
                $entity->signed_at = $entity->signed_by_id = null;
                $entity->status = TravelOrder::STATUS_DRAFT;
                $entity->approved_at = $entity->approved_by_id = null;
                $entity->taxable_total = null;
            }

            return;
        }

        $entity->status = TravelOrder::STATUS_DRAFT;
        $entity->revision = 1;
        $fields = ['tpl_header_id', 'tpl_body_id', 'tpl_footer_id'];
        if (!$entity->isNew() || empty($entity->get('counter_id'))) {
            return;
        }
        foreach ($fields as $field) {
            if (!empty($entity->get($field))) {
                return;
            }
        }

        $counter = $this->DocumentsCounters->find()
            ->select($fields)
            ->where(['id' => $entity->get('counter_id')])
            ->first();
        if ($counter) {
            foreach ($fields as $field) {
                $entity->set($field, $counter->get($field));
            }
        }
    }

    /**
     * Record the revised settlement after saving.
     */
    public function afterSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        (new TravelOrderHistory($this->getConnection()))->record(
            $entity->id,
            $options['transition'] ?? ($options['recalculate'] ?? ($entity->isNew() ? 'create' : 'edit')),
            $options['actor'] ?? null,
        );
    }

    /**
     * Protect issued records and preserve the previous values.
     */
    public function beforeDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $history = new TravelOrderHistory($this->getConnection());
        $row = $history->lock($entity->id);
        if (
            !$row || $row['status'] !== TravelOrder::STATUS_DRAFT || $row['was_issued']
            || $row['signed_at'] || $row['approved_at']
            || $this->Attachments->exists(['foreign_id' => $entity->id, 'model' => 'TravelOrder'])
            || $this->Logs->exists(['foreign_id' => $entity->id, 'model' => 'TravelOrder'])
            || $this->TravelOrdersExpenses->exists(['travel_order_id' => $entity->id])
            || $this->TravelOrdersMileages->exists(['travel_order_id' => $entity->id])
        ) {
            $event->stopPropagation();
            $event->setResult(false);

            return;
        }
        $history->record($entity->id, 'delete-draft', $options['actor'] ?? null);
    }

    /**
     * Return a user-facing error, or null on success. A bulk caller wraps all transitions in one transaction.
     */
    public function transition(TravelOrder $order, string $action, User $user, array $confirmation = []): ?string
    {
        $history = new TravelOrderHistory($this->getConnection());

        return $this->getConnection()->transactional(function () use ($order, $action, $user, $confirmation, $history) {
            $locked = $history->lock($order->id);
            if (
                !$locked || (int)$locked['revision'] !== (int)$order->revision || $locked['status'] !== $order->status
                || !isset(TravelOrder::WORKFLOW_STATUSES[$action]) || !$user->can($action, $order)
            ) {
                return __d('documents', 'The order has changed. Reload and review it again.');
            }
            if ($action === 'cancel') {
                $reason = trim((string)($confirmation['reason'] ?? ''));
                if ($reason === '') {
                    return __d('documents', 'Provide a cancellation reason.');
                }
                $order->cancellation_reason = $reason;
            } elseif ($action !== 'decline') {
                $error = TravelSettlement::headerError($order);
                if ($error) {
                    return $error;
                }
                if (!$this->Employees->exists(['id' => $order->employee_id, 'company_id' => $user->company_id])) {
                    return __d('documents', 'Check the traveller.');
                }
                if (
                    in_array($action, ['approve', 'process'], true)
                    && !in_array($confirmation['authorized'] ?? null, [1, '1', true], true)
                ) {
                    return __d('documents', 'Confirm your authority to approve this order.');
                }
            }
            if (in_array($action, ['submit', 'process'], true)) {
                if (!$order->approved_by_id || !$order->approved_at) {
                    return __d('documents', 'The order must be approved again.');
                }
                $this->loadInto($order, ['TravelOrdersMileages', 'TravelOrdersExpenses']);
                $review = TravelSettlement::review($order);
                if ($review['errors']) {
                    return implode(' ', $review['errors']);
                }
                $order->total = $review['total'];
                $order->taxable_total = $review['taxable'];
                if ($action === 'process') {
                    $basis = trim((string)($confirmation['basis'] ?? ''));
                    if (!$basis || mb_strlen($basis) > 255) {
                        return __d('documents', 'Specify the reimbursement agreement or internal rules.');
                    }
                    $order->settlement_basis = $basis;
                }
            }
            $order->applyWorkflowAction($action, $user->id);
            if (!$this->save($order, ['associated' => [], 'actor' => $user->id, 'transition' => $action])) {
                return __d('documents', 'Could not update the selected travel orders. Please, try again.');
            }

            return null;
        });
    }

    /**
     * Checks if entity belongs to user.
     *
     * @param string $entityId Entity Id.
     * @param string $ownerId User Id.
     * @return bool
     */
    public function isOwnedBy(string $entityId, string $ownerId): bool
    {
        return $this->exists(['id' => $entityId, 'owner_id' => $ownerId]);
    }

    /**
     * filter method
     *
     * @param array<string, mixed> $filter Filter data.
     * @return array<string, mixed>
     */
    public function filter(array &$filter): array
    {
        $ret = ['conditions' => [], 'contain' => []];

        if (isset($filter['counter'])) {
            $ret['conditions']['TravelOrders.counter_id'] = $filter['counter'];
        }

        // from-to date
        if (isset($filter['start'])) {
            $filter['start'] = DateTime::parseDate($filter['start'], 'yyyy-MM-dd');
            if (!empty($filter['start'])) {
                $ret['conditions']['TravelOrders.dat_task >='] = $filter['start'];
            }
        }

        if (isset($filter['end'])) {
            $filter['end'] = DateTime::parseDate($filter['end'], 'yyyy-MM-dd');
            if (!empty($filter['end'])) {
                $ret['conditions']['TravelOrders.dat_task <='] = $filter['end'];
            }
        }

        if (isset($filter['month'])) {
            $start = DateTime::parseDate($filter['month'] . '-01', 'yyyy-MM-dd');
            if (!empty($start)) {
                $ret['conditions']['TravelOrders.dat_task >='] = $start;
                $ret['conditions']['TravelOrders.dat_task <'] = $start->addMonths(1);
                $filter['start'] = $start;
                $filter['end'] = $start->addMonths(1)->subDays(1);
            }
        }

        // override all conditions if Document.id is set
        if (!empty($filter['id'])) {
            $ret['conditions'] = ['TravelOrders.id' => $filter['id']];
        }

        // manual search
        if (!empty($filter['search']) && ($filter['search'] != '[[search]]')) {
            if (substr($filter['search'], 0, 1) == '#') {
                $ret['conditions'][] = ['TravelOrders.counter' => substr($filter['search'], 1)];
            } else {
                $ret['conditions'][] = ['OR' => [
                    'TravelOrders.no LIKE' => '%' . $filter['search'] . '%',
                    'TravelOrders.location LIKE' => '%' . $filter['search'] . '%',
                    'TravelOrders.title LIKE' => '%' . $filter['search'] . '%',
                    'TravelOrders.descript LIKE' => '%' . $filter['search'] . '%',
                    'TravelOrders.taskee LIKE' => '%' . $filter['search'] . '%',
                ]];
            }
        }

        // status filter – supports individual statuses or virtual 'open'/'closed'
        if (!empty($filter['status'])) {
            $closedStatuses = [
                TravelOrder::STATUS_COMPLETED, TravelOrder::STATUS_DECLINED, TravelOrder::STATUS_CANCELLED,
            ];
            if ($filter['status'] === 'open') {
                $ret['conditions']['TravelOrders.status NOT IN'] = $closedStatuses;
            } elseif ($filter['status'] === 'closed') {
                $ret['conditions']['TravelOrders.status IN'] = $closedStatuses;
            } else {
                $ret['conditions']['TravelOrders.status'] = $filter['status'];
            }
        }

        // employee filter (name LIKE)
        if (!empty($filter['employee'])) {
            $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
            $matchingUsers = $UsersTable->find()
                ->select(['id'])
                ->where(['name LIKE' => '%' . $filter['employee'] . '%']);
            $ret['conditions']['TravelOrders.employee_id IN'] = $matchingUsers;
        }

        $ret['contain'] = [];

        if (!empty($filter['sort'])) {
            $ret['order'] = match ($filter['sort']) {
                'oldest' => ['TravelOrders.counter ASC'],
                'date-desc' => ['TravelOrders.dat_task DESC'],
                'date-asc' => ['TravelOrders.dat_task ASC'],
                'employee' => ['Employees.name ASC'],
                default => ['TravelOrders.counter DESC'],
            };
        } else {
            $ret['order'] = $filter['order'] ?? [];
        }

        return $ret;
    }

    /**
     * Returns count of travel orders per status for the given base conditions.
     *
     * @param array<string, mixed> $baseConditions ORM where conditions (counter + date range).
     * @return array<string, int>
     */
    public function statusCounts(array $baseConditions): array
    {
        $rows = $this->find()
            ->select(['status', 'cnt' => $this->find()->func()->count('*')])
            ->where($baseConditions)
            ->groupBy('status')
            ->disableHydration()
            ->all()
            ->toArray();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['status']] = (int)$row['cnt'];
        }

        return $counts;
    }

    /**
     * maxSpan method
     *
     * Method returns array
     *
     * @param string $counterId Counter id
     * @return array<string, \Cake\I18n\Date>
     */
    public function maxSpan(string $counterId): array
    {
        $ret = [];

        $query = $this->find();
        $query
            ->select([
                'start' => $query->func()->min('TravelOrders.dat_task', ['string']),
                'end' => $query->func()->max('TravelOrders.dat_task', ['string']),
            ])
            ->where(['TravelOrders.counter_id' => $counterId]);
        $ret = $query->firstOrFail()->toArray();

        if (empty($ret['start'])) {
            $ret['start'] = new Date();
        } else {
            $ret['start'] = Date::parseDate($ret['start'], 'yyyy-MM-dd');
        }
        if (empty($ret['end'])) {
            $ret['end'] = new Date();
        } else {
            $ret['end'] = Date::parseDate($ret['end'], 'yyyy-MM-dd');
        }

        return $ret;
    }

    /**
     * Creates entity by parsing request
     *
     * @param \Cake\Http\ServerRequest $request Request object
     * @param string|null $id Document id.
     * @return \Documents\Model\Entity\TravelOrder
     */
    public function parseRequest(ServerRequest $request, ?string $id = null): TravelOrder
    {
        if (!empty($id)) {
            $document = $this->get($id, contain: ['DocumentsCounters']);
        } else {
            /** @var \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters */
            $DocumentsCounters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');

            $sourceId = $request->getQuery('duplicate');
            if (!empty($sourceId)) {
                $source = $this->get($sourceId);
                if (!$request->getAttribute('identity')->can('view', $source)) {
                    throw new ForbiddenException();
                }
                $document = $this->newEmptyEntity();
                $document->set($source->extract([
                    'owner_id', 'employee_id', 'title', 'descript', 'location', 'vehicle_title',
                    'vehicle_registration', 'vehicle_owner', 'transport', 'doc_type', 'project_id',
                ]));
                $document->status = TravelOrder::STATUS_DRAFT;
                $counterId = $request->getQuery('counter', $source->counter_id);
            } else {
                // new entity
                $document = $this->newEmptyEntity();

                $document->owner_id = $request->getAttribute('identity')->get('company_id');
                //$document->payer = $DocumentsClients->newEntity(['kind' => 'IV']);
                $document->status = TravelOrder::STATUS_DRAFT;

                $counterId = $request->getQuery('counter');
            }

            $document->documents_counter = $DocumentsCounters->get($counterId);
            if (
                $document->documents_counter->owner_id !== $document->owner_id
                || !$document->documents_counter->active
            ) {
                throw new ForbiddenException();
            }
            $document->counter_id = $document->documents_counter->id;
            $document->no = (string)$DocumentsCounters->generateNo($document->counter_id);
        }

        return $document;
    }
}
