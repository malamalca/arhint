<?php
declare(strict_types=1);

namespace Expenses\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\I18n\Date;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Expenses\Model\Entity\BookingOrder;

/**
 * BookingOrders Model
 *
 * @property \App\Model\Table\UsersTable $Owners
 * @property \App\Model\Table\UsersTable $Openers
 * @property \Expenses\Model\Table\BookingOrderEntriesTable $BookingOrderEntries
 * @method \Expenses\Model\Entity\BookingOrder get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Expenses\Model\Entity\BookingOrder newEmptyEntity()
 * @method \Expenses\Model\Entity\BookingOrder patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class BookingOrdersTable extends Table
{
    /** @var array<string> Allowed status values */
    public const STATUSES = ['draft', 'posted', 'locked'];

    /**
     * Allowed status transitions (from => [to, ...]).
     *
     * @var array<string, array<string>>
     */
    public const TRANSITIONS = [
        BookingOrder::STATUS_DRAFT => [BookingOrder::STATUS_DRAFT, BookingOrder::STATUS_POSTED],
        BookingOrder::STATUS_POSTED => [
            BookingOrder::STATUS_POSTED,
            BookingOrder::STATUS_DRAFT,
            BookingOrder::STATUS_LOCKED,
        ],
        BookingOrder::STATUS_LOCKED => [BookingOrder::STATUS_LOCKED],
    ];

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('booking_orders');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');

        $this->belongsTo('Owners', [
            'foreignKey' => 'owner_id',
            'className' => 'App\Model\Table\UsersTable',
        ]);

        $this->belongsTo('Openers', [
            'foreignKey' => 'opener_id',
            'className' => 'App\Model\Table\UsersTable',
        ]);

        $this->hasMany('BookingOrderEntries', [
            'className' => 'Expenses.BookingOrderEntries',
            'foreignKey' => 'booking_order_id',
            'dependent' => true,
            'sort' => ['BookingOrderEntries.no' => 'ASC'],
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
            ->uuid('owner_id')
            ->notEmptyString('owner_id');

        $validator
            ->uuid('opener_id')
            ->notEmptyString('opener_id');

        $validator
            ->allowEmptyString('no')
            ->maxLength('no', 50);

        $validator
            ->notEmptyString('title')
            ->maxLength('title', 255);

        $validator
            ->date('date_created')
            ->notEmptyDate('date_created');

        $validator
            ->notEmptyString('status')
            ->inList('status', self::STATUSES);

        $validator
            ->allowEmptyString('model')
            ->maxLength('model', 50);

        $validator
            ->allowEmptyString('foreign_id', null, function ($context) {
                return empty($context['data']['model']);
            })
            ->uuid('foreign_id');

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
        $rules->add($rules->existsIn('opener_id', 'Openers'));
        $rules->add($rules->isUnique(
            ['owner_id', 'no'],
            __d('expenses', 'A booking order with this number already exists.'),
        ));

        $rules->add(function (BookingOrder $entity) {
            if ($entity->isNew()) {
                return $entity->status === BookingOrder::STATUS_DRAFT;
            }
            $from = (string)$entity->getOriginal('status');

            return in_array($entity->status, self::TRANSITIONS[$from] ?? [], true);
        }, 'statusTransition', [
            'errorField' => 'status',
            'message' => __d('expenses', 'This status change is not allowed.'),
        ]);

        $rules->add(function (BookingOrder $entity) {
            if ($entity->isNew() || $entity->getOriginal('status') === BookingOrder::STATUS_DRAFT) {
                return true;
            }
            $changed = array_diff($entity->getDirty(), ['status', 'modified']);

            return $changed === [];
        }, 'postedIsImmutable', [
            'errorField' => 'status',
            'message' => __d('expenses', 'A posted booking order cannot be changed. Return it to draft first.'),
        ]);

        $rules->add(function (BookingOrder $entity) {
            if (
                $entity->isNew()
                || $entity->status !== BookingOrder::STATUS_POSTED
                || $entity->getOriginal('status') !== BookingOrder::STATUS_DRAFT
            ) {
                return true;
            }

            return $this->balanceError((string)$entity->id) ?? true;
        }, 'balanced', [
            'errorField' => 'status',
        ]);

        $rules->add(function (BookingOrder $entity) {
            // Locking posted orders is always allowed; it is how a period gets closed.
            $onlyStatus = array_diff($entity->getDirty(), ['status', 'modified']) === [];
            if (!$entity->isNew() && $onlyStatus && $entity->status === BookingOrder::STATUS_LOCKED) {
                return true;
            }
            $dates = [$entity->date_created];
            if (!$entity->isNew()) {
                $dates[] = $entity->getOriginal('date_created');
            }

            return $this->periodError((string)$entity->owner_id, $dates) ?? true;
        }, 'periodOpen', [
            'errorField' => 'date_created',
        ]);

        $rules->addDelete(function (BookingOrder $entity) {
            return $this->periodError((string)$entity->owner_id, [$entity->date_created]) ?? true;
        }, 'periodOpen', [
            'errorField' => 'date_created',
        ]);

        $rules->addDelete(function (BookingOrder $entity) {
            return $entity->status === BookingOrder::STATUS_DRAFT;
        }, 'deleteOnlyDraft', [
            'errorField' => 'status',
            'message' => __d('expenses', 'Only draft booking orders can be deleted.'),
        ]);

        // A number, once given at posting, stays: the order is corrected, not deleted, to keep numbers continuous.
        $rules->addDelete(fn(BookingOrder $entity) => empty($entity->no), 'deleteUnnumbered', [
            'errorField' => 'no',
            'message' => __d('expenses', 'A numbered booking order cannot be deleted; correct it instead.'),
        ]);

        // The number carries the year; a numbered order stays in that year.
        $rules->add(function (BookingOrder $entity) {
            if (empty($entity->no) || !preg_match('/^(\d{4})-\d+$/', (string)$entity->no, $m)) {
                return true;
            }
            $date = $entity->date_created;

            return !$date instanceof Date || $date->format('Y') === $m[1];
        }, 'numberYear', [
            'errorField' => 'date_created',
            'message' => __d('expenses', 'The date must stay in the year of the booking order number.'),
        ]);

        return $rules;
    }

    /**
     * Returns an error message when any of the dates is in the company's locked period.
     *
     * @param string $ownerId Company id.
     * @param array<mixed> $dates Dates to check.
     * @return string|null
     */
    public function periodError(string $ownerId, array $dates): ?string
    {
        /** @var \Expenses\Model\Table\BookingLocksTable $locks */
        $locks = TableRegistry::getTableLocator()->get('Expenses.BookingLocks');
        foreach ($dates as $date) {
            if ($locks->isLocked($ownerId, $date)) {
                return __d(
                    'expenses',
                    'The period until {0} is locked.',
                    $locks->lockedUntil($ownerId)?->format('d.m.Y'),
                );
            }
        }

        return null;
    }

    /**
     * An empty number is stored as null, so that drafts without numbers are not duplicates.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event Event.
     * @param \ArrayObject<string, mixed> $data Request data.
     * @param \ArrayObject<string, mixed> $options Options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (isset($data['no']) && trim((string)$data['no']) === '') {
            $data['no'] = null;
        }
    }

    /**
     * Assigns the next number to a posted booking order without one.
     * Drafts have no number; the number is given when the order is posted, so that numbers
     * are continuous and carry the year of the booking date.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event Event.
     * @param \Cake\Datasource\EntityInterface $entity Entity.
     * @param \ArrayObject<string, mixed> $options Options.
     * @param string $operation Operation.
     * @return void
     */
    public function beforeRules(
        EventInterface $event,
        EntityInterface $entity,
        ArrayObject $options,
        string $operation,
    ): void {
        if ($entity->get('status') !== BookingOrder::STATUS_DRAFT && empty($entity->get('no'))) {
            $date = $entity->get('date_created');
            $year = $date instanceof Date ? (int)$date->format('Y') : (int)date('Y');
            $entity->set('no', $this->nextNo((string)$entity->get('owner_id'), $year));
        }
    }

    /**
     * Returns the next booking order number for the company and year, e.g. "2026-0007".
     *
     * @param string $ownerId Company id.
     * @param int $year Year.
     * @return string
     */
    public function nextNo(string $ownerId, int $year): string
    {
        $prefix = $year . '-';
        $numbers = $this->find()
            ->select(['no'])
            ->where(['owner_id' => $ownerId, 'no LIKE' => $prefix . '%'])
            ->all()
            ->extract('no')
            ->toList();

        $max = 0;
        foreach ($numbers as $no) {
            if (preg_match('/^' . $year . '-(\d+)$/', (string)$no, $m)) {
                $max = max($max, (int)$m[1]);
            }
        }

        return sprintf('%s%04d', $prefix, $max + 1);
    }

    /**
     * Checks that the booking order has at least two entries and that debit equals credit.
     *
     * @param string $bookingOrderId Booking order id.
     * @return string|null Error message, or null when balanced.
     */
    public function balanceError(string $bookingOrderId): ?string
    {
        $query = $this->BookingOrderEntries->find();
        $row = $query
            ->select([
                'cnt' => $query->func()->count('*'),
                'debit' => $query->func()->sum('debit'),
                'credit' => $query->func()->sum('credit'),
            ])
            ->where(['booking_order_id' => $bookingOrderId])
            ->disableHydration()
            ->first();

        $count = (int)($row['cnt'] ?? 0);
        $debit = (int)round((float)($row['debit'] ?? 0) * 100);
        $credit = (int)round((float)($row['credit'] ?? 0) * 100);

        if ($count < 2 || $debit === 0) {
            return __d('expenses', 'A booking order needs at least two entries with amounts.');
        }
        if ($debit !== $credit) {
            return __d(
                'expenses',
                'The booking order is not balanced: debit {0}, credit {1}.',
                number_format($debit / 100, 2, ',', '.'),
                number_format($credit / 100, 2, ',', '.'),
            );
        }

        return null;
    }

    /**
     * Returns a key/value list of statuses suitable for a select box.
     *
     * @return array<string, string>
     */
    public function statusList(): array
    {
        return BookingOrder::statusLabels();
    }

    /**
     * Returns count of booking orders per status for the given base conditions.
     *
     * @param array<string, mixed> $baseConditions ORM where conditions.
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
     * Filters booking orders by query string.
     *
     * @param array<string, mixed> $filter    Filter parameters.
     * @param string               $ownerId   Owner (company) id.
     * @return array<string, mixed>
     */
    public function filter(array &$filter, string $ownerId): array
    {
        $conditions = ['BookingOrders.owner_id' => $ownerId];
        $contain = [];

        if (!empty($filter['search'])) {
            $search = '%' . trim($filter['search']) . '%';
            $conditions['OR'] = [
                'BookingOrders.no LIKE' => $search,
                'BookingOrders.title LIKE' => $search,
            ];
        }

        if (!empty($filter['status'])) {
            $closedStatuses = [BookingOrder::STATUS_LOCKED];
            if ($filter['status'] === 'open') {
                $conditions['BookingOrders.status NOT IN'] = $closedStatuses;
            } elseif ($filter['status'] === 'closed') {
                $conditions['BookingOrders.status IN'] = $closedStatuses;
            } else {
                $conditions['BookingOrders.status'] = $filter['status'];
            }
        }

        if (!empty($filter['opener'])) {
            $UsersTable = TableRegistry::getTableLocator()->get('App.Users');
            $matchingUsers = $UsersTable->find()
                ->select(['id'])
                ->where(['name LIKE' => '%' . $filter['opener'] . '%']);
            $conditions['BookingOrders.opener_id IN'] = $matchingUsers;
        }

        if (!empty($filter['span'])) {
            $today = Date::now();
            switch ($filter['span']) {
                case 'this-month':
                    $start = $today->startOfMonth();
                    $end = $today->endOfMonth();
                    break;
                case 'prev-month':
                    $start = $today->subMonths(1)->startOfMonth();
                    $end = $today->subMonths(1)->endOfMonth();
                    break;
                case 'last-3-months':
                    $start = $today->subMonths(3)->startOfMonth();
                    $end = $today->endOfMonth();
                    break;
                case 'this-year':
                    $start = $today->startOfYear();
                    $end = $today->endOfYear();
                    break;
                default:
                    $start = null;
                    $end = null;
            }
            if (!empty($start) && !empty($end)) {
                $conditions['BookingOrders.date_created >='] = $start;
                $conditions['BookingOrders.date_created <='] = $end;
            }
        }

        $order = ['BookingOrders.date_created' => 'DESC', 'BookingOrders.no' => 'DESC'];
        if (!empty($filter['sort'])) {
            $order = match ($filter['sort']) {
                'oldest' => ['BookingOrders.date_created' => 'ASC', 'BookingOrders.no' => 'ASC'],
                'date-desc' => ['BookingOrders.date_created' => 'DESC'],
                'date-asc' => ['BookingOrders.date_created' => 'ASC'],
                'opener' => ['Openers.name' => 'ASC'],
                default => ['BookingOrders.date_created' => 'DESC', 'BookingOrders.no' => 'DESC'],
            };
        }

        return compact('conditions', 'contain', 'order');
    }
}
