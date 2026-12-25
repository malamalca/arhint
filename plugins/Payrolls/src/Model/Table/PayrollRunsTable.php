<?php
declare(strict_types=1);

namespace Payrolls\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use Payrolls\Model\Entity\PayrollRun;

/**
 * PayrollRuns Model.
 *
 * @property \Payrolls\Model\Table\PayrollSlipsTable&\Cake\ORM\Association\HasMany $PayrollSlips
 * @method \Payrolls\Model\Entity\PayrollRun newEmptyEntity()
 * @method \Payrolls\Model\Entity\PayrollRun get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Payrolls\Model\Entity\PayrollRun patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class PayrollRunsTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('payroll_runs');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->hasMany('PayrollSlips', [
            'className' => 'Payrolls.PayrollSlips',
            'foreignKey' => 'payroll_run_id',
            'dependent' => true,
            'cascadeCallbacks' => true,
        ]);
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator->scalar('title')->maxLength('title', 200)->notEmptyString('title');
        $validator->date('payment_date')->requirePresence('payment_date', 'create')->notEmptyDate('payment_date');
        $validator->regex('fund_hours', '/^\d+(?:\.\d{1,2})?$/')
            ->greaterThan('fund_hours', 0)->lessThanOrEqual('fund_hours', 744);
        $validator->regex('holiday_hours', '/^\d+(?:\.\d{1,2})?$/')
            ->greaterThanOrEqual('holiday_hours', 0)->lessThanOrEqual('holiday_hours', 744);
        $validator->scalar('payment_reference')->maxLength('payment_reference', 35)
            ->allowEmptyString('payment_reference');

        return $validator;
    }

    /**
     * A booked run cannot be deleted.
     *
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->addDelete(
            fn($entity) => $entity->status === PayrollRun::STATUS_DRAFT,
            'booked',
            [
                'errorField' => 'id',
                'message' => __d('payrolls', 'The payroll is booked; reopen it to change it.'),
            ],
        );

        return $rules;
    }
}
