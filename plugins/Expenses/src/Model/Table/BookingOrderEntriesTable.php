<?php
declare(strict_types=1);

namespace Expenses\Model\Table;

use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Datasource\ResultSetInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Exception;
use Expenses\Model\Entity\BookingOrder;

/**
 * BookingOrderEntries Model
 *
 * @property \Expenses\Model\Table\BookingOrdersTable $BookingOrders
 * @property \Expenses\Model\Table\AccountsTable $Accounts
 * @property \Expenses\Model\Table\PartnersTable $Partners
 * @method \Expenses\Model\Entity\BookingOrderEntry get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Expenses\Model\Entity\BookingOrderEntry newEmptyEntity()
 * @method \Expenses\Model\Entity\BookingOrderEntry patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class BookingOrderEntriesTable extends Table
{
    /**
     * Linked document models (entity names stored in `model`) and their tables.
     *
     * @var array<string, string>
     */
    public const MODEL_TABLES = [
        'Invoice' => 'Documents.Invoices',
        'Document' => 'Documents.Documents',
        'TravelOrder' => 'Documents.TravelOrders',
        'BankStatementEntry' => 'Expenses.BankStatementEntries',
        'BankStatement' => 'Expenses.BankStatements',
        'FixedAsset' => 'Expenses.FixedAssets',
    ];

    /**
     * Account groups that need a partner: trade receivables (12) and payables (22).
     *
     * @var array<string>
     */
    public const PARTNER_ACCOUNTS = ['12', '22'];

    /**
     * Models that can be picked in the entry form.
     *
     * @return array<string, string>
     */
    public static function selectableModels(): array
    {
        return [
            'Invoice' => __d('expenses', 'Invoices'),
            'Document' => __d('expenses', 'Documents'),
            'TravelOrder' => __d('expenses', 'Travel Orders'),
            'BankStatementEntry' => __d('expenses', 'Bank Statements'),
        ];
    }

    /**
     * Returns a display title of a linked document, or null when it does not exist.
     *
     * @param string $model Entity model name.
     * @param string $foreignId Document id.
     * @return string|null
     */
    public static function linkedTitle(string $model, string $foreignId): ?string
    {
        if (!isset(self::MODEL_TABLES[$model])) {
            return null;
        }
        $doc = TableRegistry::getTableLocator()->get(self::MODEL_TABLES[$model])
            ->find()
            ->where(['id' => $foreignId])
            ->first();
        if ($doc === null) {
            return null;
        }

        return self::documentTitle($model, $doc);
    }

    /**
     * Display title of a document entity.
     *
     * @param string $model Entity model name.
     * @param \Cake\Datasource\EntityInterface $doc Document.
     * @return string
     */
    public static function documentTitle(string $model, EntityInterface $doc): string
    {
        $parts = match ($model) {
            'BankStatementEntry' => [
                $doc->get('dat_issue') ? $doc->get('dat_issue')->i18nFormat('dd.MM.yyyy') : null,
                $doc->get('client'),
                $doc->get('descript'),
                number_format((float)$doc->get('debit') - (float)$doc->get('credit'), 2, ',', '.'),
            ],
            'BankStatement' => [$doc->get('no'), $doc->get('iban')],
            default => [$doc->get('no'), $doc->get('title')],
        };

        return implode(' – ', array_filter(array_map('strval', $parts), fn($p) => $p !== ''));
    }

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('booking_order_entries');
        $this->setDisplayField('descript');
        $this->setPrimaryKey('id');

        $this->belongsTo('BookingOrders', [
            'foreignKey' => 'booking_order_id',
            'className' => 'Expenses.BookingOrders',
        ]);

        $this->belongsTo('Accounts', [
            'foreignKey' => 'account_id',
            'className' => 'Expenses.Accounts',
        ]);

        $this->belongsTo('Partners', [
            'foreignKey' => 'partner_id',
            'className' => 'Expenses.Partners',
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
            ->uuid('booking_order_id')
            ->notEmptyString('booking_order_id');

        $validator
            ->integer('account_id')
            ->notEmptyString('account_id');

        $validator
            ->uuid('partner_id')
            ->allowEmptyString('partner_id');

        $validator
            ->integer('no')
            ->notEmptyString('no');

        $validator
            ->allowEmptyString('model')
            ->maxLength('model', 50);

        $validator
            ->allowEmptyString('foreign_id', null, function ($context) {
                return empty($context['data']['model']);
            })
            ->uuid('foreign_id');

        $validator
            ->allowEmptyString('descript')
            ->maxLength('descript', 255);

        $validator
            ->allowEmptyString('doc_no')
            ->maxLength('doc_no', 100);

        $validator
            ->allowEmptyDate('date_due')
            ->date('date_due');

        $validator
            ->decimal('debit')
            ->greaterThanOrEqual('debit', 0)
            ->allowEmptyString('debit')
            ->add('debit', 'debitOrCredit', [
                'rule' => function ($value, $context) {
                    $credit = isset($context['data']['credit']) ? (float)$context['data']['credit'] : 0.0;

                    return !((float)$value > 0 && $credit > 0);
                },
                'message' => __d('expenses', 'Only one of debit or credit can be non-zero.'),
            ]);

        $validator
            ->decimal('credit')
            ->greaterThanOrEqual('credit', 0)
            ->allowEmptyString('credit')
            ->add('credit', 'debitOrCredit', [
                'rule' => function ($value, $context) {
                    $debit = isset($context['data']['debit']) ? (float)$context['data']['debit'] : 0.0;

                    return !((float)$value > 0 && $debit > 0);
                },
                'message' => __d('expenses', 'Only one of debit or credit can be non-zero.'),
            ]);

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
        $rules->add($rules->existsIn('booking_order_id', 'BookingOrders'));
        $rules->add($rules->existsIn('account_id', 'Accounts'));
        $rules->add($rules->existsIn('partner_id', 'Partners'));

        $tableMap = self::MODEL_TABLES;
        $rules->add(function ($entity, $options) use ($tableMap) {
            if (empty($entity->get('model'))) {
                return true;
            }
            if (!isset($tableMap[$entity->get('model')])) {
                return false;
            }
            try {
                $table = TableRegistry::getTableLocator()->get($tableMap[$entity->get('model')]);
                /** @var string $pk */
                $pk = $table->getPrimaryKey();

                return $table->exists([$pk => $entity->get('foreign_id')]);
            } catch (Exception $e) {
                return false;
            }
        }, 'foreignIdExists', [
            'errorField' => 'foreign_id',
            'message' => __('The foreign record does not exist.'),
        ]);

        // The patched entity, not only the submitted fields, may have one side only.
        $rules->add(
            fn($entity) => !((float)$entity->get('debit') > 0 && (float)$entity->get('credit') > 0),
            'oneSide',
            [
                'errorField' => 'debit',
                'message' => __d('expenses', 'Only one of debit or credit can be non-zero.'),
            ],
        );

        // Only analytic accounts (without sub-accounts) can be booked.
        $rules->add(function ($entity) {
            $accountId = $entity->get('account_id');

            return $accountId === null || !$this->Accounts->exists(['parent_id' => $accountId]);
        }, 'analyticAccount', [
            'errorField' => 'account_id',
            'message' => __d('expenses', 'Book to an analytic account, not to a group of accounts.'),
        ]);

        // Receivables and payables (12x, 22x) are kept per partner (saldakonti, open items).
        $rules->add(function ($entity) {
            if (!empty($entity->get('partner_id')) || $entity->get('account_id') === null) {
                return true;
            }
            $account = $this->Accounts->find()
                ->select(['code'])
                ->where(['id' => $entity->get('account_id')])
                ->disableHydration()
                ->first();

            return !in_array(substr((string)($account['code'] ?? ''), 0, 2), self::PARTNER_ACCOUNTS, true);
        }, 'partnerRequired', [
            'errorField' => 'partner_id',
            'message' => __d('expenses', 'A partner is required for receivables and payables.'),
        ]);

        $orderIsDraft = function ($entity) {
            $orderIds = array_unique(array_filter([
                $entity->get('booking_order_id'),
                $entity->getOriginal('booking_order_id'),
            ]));
            foreach ($orderIds as $orderId) {
                $order = $this->BookingOrders->find()
                    ->select(['status'])
                    ->where(['id' => $orderId])
                    ->disableHydration()
                    ->first();
                if ($order !== null && $order['status'] !== BookingOrder::STATUS_DRAFT) {
                    return false;
                }
            }

            return true;
        };
        $orderIsDraftOptions = [
            'errorField' => 'booking_order_id',
            'message' => __d('expenses', 'Entries of a posted booking order cannot be changed.'),
        ];
        $rules->add($orderIsDraft, 'orderIsDraft', $orderIsDraftOptions);
        $rules->addDelete($orderIsDraft, 'orderIsDraft', $orderIsDraftOptions);

        return $rules;
    }

    /**
     * Returns existing BookingOrderEntries for the given source entity,
     * joined with Accounts, Partners, Contacts, and BookingOrders.
     *
     * @param string $model     Entity model name (e.g. 'BankStatementEntry').
     * @param string $foreignId Source entity primary key.
     * @return \Cake\Datasource\ResultSetInterface<array-key, \Cake\Datasource\EntityInterface>
     */
    public function entriesForEntity(string $model, string $foreignId): ResultSetInterface
    {
        return $this->find()
            ->where([
                'BookingOrderEntries.model' => $model,
                'BookingOrderEntries.foreign_id' => $foreignId,
            ])
            ->contain(['Accounts', 'Partners' => ['Contacts'], 'BookingOrders'])
            ->orderBy(['BookingOrders.no' => 'ASC', 'BookingOrderEntries.no' => 'ASC'])
            ->all();
    }

    /**
     * Returns the next available `no` for the given booking order (max + 1).
     *
     * @param string $bookingOrderId Booking order ID.
     * @return int
     */
    public function nextNumber(string $bookingOrderId): int
    {
        return $this->maxNoForOrder($bookingOrderId) + 1;
    }

    /**
     * Returns the highest `no` currently in use for the given booking order, or 0 if none.
     *
     * @param string $bookingOrderId Booking order ID.
     * @return int
     */
    public function maxNoForOrder(string $bookingOrderId): int
    {
        $result = $this->find()
            ->where(['booking_order_id' => $bookingOrderId])
            ->select(['max_no' => $this->find()->func()->max('no')])
            ->disableHydration()
            ->first();

        return (int)($result['max_no'] ?? 0);
    }

    /**
     * Shifts the `no` field of existing saved entries upward to make room for new rows
     * that are about to be inserted at positions >= $minNo in the same booking order.
     * Entries whose IDs are in $excludeIds (the already-kept rows of the current entity)
     * are not shifted.
     *
     * @param string $bookingOrderId Booking order ID.
     * @param int $minNo First position that must be vacated.
     * @param int $shiftBy How many steps to shift up.
     * @param array<string> $excludeIds Entry IDs that must not be shifted.
     * @return void
     */
    public function shiftPositions(
        string $bookingOrderId,
        int $minNo,
        int $shiftBy,
        array $excludeIds = [],
    ): void {
        $conditions = [
            'booking_order_id' => $bookingOrderId,
            'no >=' => $minNo,
        ];
        if (!empty($excludeIds)) {
            $conditions['id NOT IN'] = $excludeIds;
        }
        $this->updateAll(
            ['no' => new QueryExpression('no + ' . $shiftBy)],
            $conditions,
        );
    }

    /**
     * Renumbers positions of all entries in a booking order to a dense 1-based sequence.
     *
     * @param string $bookingOrderId Booking order ID to which the entries belong.
     * @return void
     */
    public function renumberPositions(string $bookingOrderId): void
    {
        $entries = $this->find()
            ->where(['booking_order_id' => $bookingOrderId])
            ->orderBy(['no' => 'ASC'])
            ->all();

        $position = 1;
        $entriesToSave = [];
        foreach ($entries as $entry) {
            if ((int)$entry->no !== $position) {
                $entry->no = $position;
                $entriesToSave[] = $entry;
            }
            $position++;
        }

        if (!empty($entriesToSave)) {
            $this->saveMany($entriesToSave);
        }
    }
}
