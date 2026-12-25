<?php
declare(strict_types=1);

namespace Payrolls\Model\Table;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * PayrollEmployees Model.
 *
 * @property \Payrolls\Model\Table\PayrollSlipsTable&\Cake\ORM\Association\HasMany $PayrollSlips
 * @method \Payrolls\Model\Entity\PayrollEmployee newEmptyEntity()
 * @method \Payrolls\Model\Entity\PayrollEmployee get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Payrolls\Model\Entity\PayrollEmployee patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class PayrollEmployeesTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('payroll_employees');
        $this->setDisplayField('name');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->hasMany('PayrollSlips', [
            'className' => 'Payrolls.PayrollSlips',
            'foreignKey' => 'employee_id',
        ]);
    }

    /**
     * Empty optional numbers become their defaults; decimal commas become points.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \ArrayObject<string, mixed> $data Request data.
     * @param \ArrayObject<string, mixed> $options Options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        $defaults = [
            'weekly_hours' => 40, 'seniority_pct' => null, 'children' => 0, 'children_special' => 0,
            'other_dependents' => 0, 'commute_daily' => null, 'commute_km' => null, 'meal_rate' => null,
        ];
        $decimals = ['base_gross', 'weekly_hours', 'seniority_pct', 'commute_daily', 'commute_km', 'meal_rate'];
        foreach ($decimals as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = str_replace(',', '.', trim($data[$field]));
            }
        }
        foreach ($defaults as $field => $default) {
            if (isset($data[$field]) && $data[$field] === '') {
                $data[$field] = $default;
            }
        }
        if (isset($data['tax_no']) && is_string($data['tax_no'])) {
            $data['tax_no'] = preg_replace('/\D/', '', $data['tax_no']);
        }
        if (isset($data['bic']) && is_string($data['bic'])) {
            $data['bic'] = strtoupper(trim($data['bic']));
        }
        if (isset($data['iban']) && is_string($data['iban'])) {
            $data['iban'] = strtoupper((string)preg_replace('/\s+/', '', $data['iban']));
        }
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->scalar('name')
            ->maxLength('name', 200)
            ->requirePresence('name', 'create')
            ->notEmptyString('name');

        $validator
            ->allowEmptyString('tax_no')
            ->regex('tax_no', '/^\d{8}$/', __d('payrolls', 'The tax number has 8 digits.'));

        $validator
            ->decimal('base_gross')
            ->requirePresence('base_gross', 'create')
            ->greaterThan('base_gross', 0);

        $validator
            ->decimal('weekly_hours')
            ->greaterThan('weekly_hours', 0)
            ->lessThanOrEqual('weekly_hours', 40);

        $validator
            ->allowEmptyString('seniority_pct')
            ->decimal('seniority_pct')
            ->greaterThanOrEqual('seniority_pct', 0)
            ->lessThanOrEqual('seniority_pct', 100);

        foreach (['children', 'children_special', 'other_dependents'] as $field) {
            $validator->integer($field)->greaterThanOrEqual($field, 0)->lessThanOrEqual($field, 20);
        }

        $validator->allowEmptyString('meal_rate')->decimal('meal_rate')->greaterThanOrEqual('meal_rate', 0);
        $validator->allowEmptyString('commute_daily')->decimal('commute_daily')->greaterThanOrEqual('commute_daily', 0);
        $validator->allowEmptyString('commute_km')->decimal('commute_km')->greaterThanOrEqual('commute_km', 0);
        $validator->boolean('full_winter_allowance');
        $validator->allowEmptyDate('date_start')->date('date_start');
        $validator->allowEmptyDate('date_end')->date('date_end');
        $validator->allowEmptyDate('service_start')->date('service_start');
        $validator
            ->allowEmptyString('emso')
            ->regex('emso', '/^\d{13}$/', __d('payrolls', 'EMSO has 13 digits.'));
        $validator
            ->allowEmptyString('iban')
            ->regex('iban', '/^[A-Z]{2}\d{2}[A-Z0-9]{8,30}$/', __d('payrolls', 'Enter a valid IBAN.'));
        $validator
            ->allowEmptyString('bic')
            ->regex('bic', '/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', __d('payrolls', 'Enter a valid BIC.'));

        return $validator;
    }

    /**
     * An employee with payslips cannot be deleted; deactivate them instead.
     *
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add(
            fn($employee) => !$employee->date_start || !$employee->date_end
                || $employee->date_start <= $employee->date_end,
            'employmentDates',
            [
                'errorField' => 'date_end',
                'message' => __d('payrolls', 'Employment cannot end before it starts.'),
            ],
        );
        $rules->addDelete(
            fn($entity) => !$this->PayrollSlips->exists(['employee_id' => $entity->id]),
            'hasSlips',
            [
                'errorField' => 'id',
                'message' => __d('payrolls', 'The employee has payslips; deactivate them instead.'),
            ],
        );

        return $rules;
    }
}
