<?php
declare(strict_types=1);

namespace Expenses\Model\Table;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Expenses\Lib\Depreciation;

/**
 * FixedAssets Model: fixed assets register.
 *
 * @property \Expenses\Model\Table\AccountsTable&\Cake\ORM\Association\BelongsTo $Accounts
 * @method \Expenses\Model\Entity\FixedAsset newEmptyEntity()
 * @method \Expenses\Model\Entity\FixedAsset get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Expenses\Model\Entity\FixedAsset patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class FixedAssetsTable extends Table
{
    /**
     * Default accounts by asset account code: accumulated depreciation and depreciation expense.
     *
     * @var array<string, array{correction: string, expense: string}>
     */
    public const DEFAULT_ACCOUNTS = [
        '003' => ['correction' => '009', 'expense' => '430'],
        '005' => ['correction' => '009', 'expense' => '430'],
        '021' => ['correction' => '031', 'expense' => '431'],
        '040' => ['correction' => '050', 'expense' => '432'],
        '041' => ['correction' => '051', 'expense' => '433'],
        '042' => ['correction' => '052', 'expense' => '434'],
        '043' => ['correction' => '053', 'expense' => '432'],
    ];

    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('fixed_assets');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Accounts', [
            'className' => 'Expenses.Accounts',
            'foreignKey' => 'account_id',
        ]);
    }

    /**
     * Fills empty accumulated depreciation and expense accounts from DEFAULT_ACCOUNTS
     * and empty opening depreciation with zero.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \ArrayObject<string, mixed> $data Request data.
     * @param \ArrayObject<string, mixed> $options Options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (isset($data['opening_depreciation']) && $data['opening_depreciation'] === '') {
            $data['opening_depreciation'] = 0;
        }
        if (empty($data['account_id'])) {
            return;
        }
        $defaults = $this->defaultAccounts((int)$data['account_id']);
        foreach (['correction_account_id' => 'correction', 'expense_account_id' => 'expense'] as $field => $key) {
            if (empty($data[$field]) && $defaults[$key] !== null) {
                $data[$field] = $defaults[$key];
            }
        }
    }

    /**
     * Default accumulated depreciation and expense account ids for an asset account
     * (looked up by its code or the code of its parent accounts).
     *
     * @param int $accountId Asset account id.
     * @return array{correction: int|null, expense: int|null}
     */
    public function defaultAccounts(int $accountId): array
    {
        $result = ['correction' => null, 'expense' => null];
        $account = $this->Accounts->find()->select(['code'])->where(['id' => $accountId])->first();
        $code = (string)$account?->get('code');
        while ($code !== '' && !isset(self::DEFAULT_ACCOUNTS[$code])) {
            $code = substr($code, 0, -1);
        }
        if ($code === '') {
            return $result;
        }
        $ids = $this->Accounts->find()
            ->select(['id', 'code'])
            ->where(['code IN' => array_values(self::DEFAULT_ACCOUNTS[$code])])
            ->all()
            ->combine('code', 'id')
            ->toArray();
        foreach (self::DEFAULT_ACCOUNTS[$code] as $key => $defaultCode) {
            $result[$key] = isset($ids[$defaultCode]) ? (int)$ids[$defaultCode] : null;
        }

        return $result;
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->scalar('title')
            ->maxLength('title', 255)
            ->requirePresence('title', 'create')
            ->notEmptyString('title');

        $validator
            ->integer('account_id')
            ->requirePresence('account_id', 'create')
            ->notEmptyString('account_id');
        $validator
            ->integer('correction_account_id')
            ->requirePresence('correction_account_id', 'create')
            ->notEmptyString('correction_account_id');
        $validator
            ->integer('expense_account_id')
            ->requirePresence('expense_account_id', 'create')
            ->notEmptyString('expense_account_id');

        $validator
            ->date('date_in_use')
            ->requirePresence('date_in_use', 'create')
            ->notEmptyDate('date_in_use');
        $validator->date('date_acquired')->allowEmptyDate('date_acquired');
        $validator->date('date_disposed')->allowEmptyDate('date_disposed');

        $validator
            ->decimal('cost')
            ->greaterThan('cost', 0)
            ->requirePresence('cost', 'create');
        $validator
            ->decimal('rate')
            ->greaterThanOrEqual('rate', 0)
            ->lessThanOrEqual('rate', 100)
            ->requirePresence('rate', 'create');
        $validator
            ->decimal('opening_depreciation')
            ->greaterThanOrEqual('opening_depreciation', 0)
            ->allowEmptyString('opening_depreciation');

        return $validator;
    }

    /**
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['account_id'], 'Accounts'));
        $rules->add($rules->existsIn(['correction_account_id'], 'Accounts'), 'correctionExists', [
            'errorField' => 'correction_account_id',
        ]);
        $rules->add($rules->existsIn(['expense_account_id'], 'Accounts'), 'expenseExists', [
            'errorField' => 'expense_account_id',
        ]);
        $rules->add(
            fn($entity) => (float)$entity->opening_depreciation <= (float)$entity->cost,
            'openingNotAboveCost',
            ['errorField' => 'opening_depreciation', 'message' => __d('expenses', 'Must not exceed the cost.')],
        );
        $rules->add(
            fn($entity) => empty($entity->date_disposed) || $entity->date_disposed >= $entity->date_in_use,
            'disposedAfterUse',
            ['errorField' => 'date_disposed', 'message' => __d('expenses', 'Must not be before the date in use.')],
        );

        $rules->addDelete(function ($entity) {
            $linked = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries')->exists([
                'model' => Depreciation::MODEL,
                'foreign_id' => $entity->id,
            ]);

            return $linked ? __d('expenses', 'Depreciation of this asset has already been booked.') : true;
        }, 'notBooked', ['errorField' => 'id']);

        return $rules;
    }
}
