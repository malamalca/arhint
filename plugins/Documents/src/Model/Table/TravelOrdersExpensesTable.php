<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * TravelOrdersExpenses Model
 *
 * @property \Documents\Model\Table\TravelOrdersTable&\Cake\ORM\Association\BelongsTo $TravelOrders
 * @method \Documents\Model\Entity\TravelOrdersExpense newEmptyEntity()
 * @method \Documents\Model\Entity\TravelOrdersExpense newEntity(array $data, array $options = [])
 * @method \Documents\Model\Entity\TravelOrdersExpense[] newEntities(array $data, array $options = [])
 * @method \Documents\Model\Entity\TravelOrdersExpense get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Documents\Model\Entity\TravelOrdersExpense patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \Documents\Model\Entity\TravelOrdersExpense[] patchEntities(iterable $entities, array $data, array $options = [])
 * @method \Documents\Model\Entity\TravelOrdersExpense|false save(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @mixin \Cake\ORM\Behavior\TimestampBehavior
 */
class TravelOrdersExpensesTable extends Table
{
    use TravelCostTrait;

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('travel_orders_expenses');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');

        $this->belongsTo('TravelOrders', [
            'foreignKey' => 'travel_order_id',
            'className' => 'Documents\Model\Table\TravelOrdersTable',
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
            ->uuid('travel_order_id')
            ->notEmptyString('travel_order_id');

        $validator
            ->dateTime('start_time')
            ->allowEmptyDateTime('start_time');

        $validator
            ->dateTime('end_time')
            ->allowEmptyDateTime('end_time');

        $validator
            ->scalar('type')
            ->maxLength('type', 100)
            ->notEmptyString('type');

        $validator
            ->scalar('description')
            ->allowEmptyString('description');

        $validator
            ->decimal('quantity')
            ->greaterThan('quantity', 0)
            ->notEmptyString('quantity');

        $validator
            ->decimal('price')
            ->greaterThanOrEqual('price', 0)
            ->notEmptyString('price');

        $validator
            ->scalar('currency')
            ->maxLength('currency', 10)
            ->notEmptyString('currency');

        $validator
            ->decimal('total')
            ->allowEmptyString('total');

        $validator
            ->decimal('approved_total')
            ->allowEmptyString('approved_total');

        $validator->decimal('exchange_rate')->allowEmptyString('exchange_rate')
            ->date('rate_date')->allowEmptyDate('rate_date')
            ->maxLength('rate_source', 255)->allowEmptyString('rate_source')
            ->maxLength('evidence', 255)->allowEmptyString('evidence')
            ->maxLength('destination', 255)->allowEmptyString('destination')
            ->maxLength('category', 255)->allowEmptyString('category');

        return $validator;
    }
}
