<?php
declare(strict_types=1);

namespace Payrolls\Model\Table;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use Payrolls\Model\Entity\PayrollSlip;

/**
 * PayrollSlips Model.
 *
 * @property \Payrolls\Model\Table\PayrollEmployeesTable&\Cake\ORM\Association\BelongsTo $Employees
 * @property \Payrolls\Model\Table\PayrollRunsTable&\Cake\ORM\Association\BelongsTo $PayrollRuns
 * @method \Payrolls\Model\Entity\PayrollSlip newEmptyEntity()
 * @method \Payrolls\Model\Entity\PayrollSlip get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Payrolls\Model\Entity\PayrollSlip patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class PayrollSlipsTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('payroll_slips');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('PayrollRuns', [
            'className' => 'Payrolls.PayrollRuns',
            'foreignKey' => 'payroll_run_id',
        ]);
        $this->belongsTo('Employees', [
            'className' => 'Payrolls.PayrollEmployees',
            'foreignKey' => 'employee_id',
            'propertyName' => 'employee',
        ]);
    }

    /**
     * Empty inputs become zero (80 for sick_pct); decimal commas become points.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \ArrayObject<string, mixed> $data Request data.
     * @param \ArrayObject<string, mixed> $options Options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        foreach (array_unique(array_merge(PayrollSlip::INPUTS, PayrollSlip::OTHER_INPUTS)) as $field) {
            if ($field === 'deductions_descript' || !isset($data[$field]) || !is_string($data[$field])) {
                continue;
            }
            $value = str_replace(',', '.', trim($data[$field]));
            $empty = ['sick_pct' => 80, 'tax_rate' => null];
            $data[$field] = $value === '' ? (array_key_exists($field, $empty) ? $empty[$field] : 0) : $value;
        }
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        foreach (PayrollSlip::INPUTS as $field) {
            if ($field === 'deductions_descript') {
                continue;
            }
            $validator->decimal($field)->greaterThanOrEqual($field, 0);
        }
        $validator->lessThanOrEqual('sick_pct', 100);
        $validator->boolean('performance_eligible');
        foreach (['meal_days', 'commute_days'] as $field) {
            $validator->lessThanOrEqual($field, 31);
        }
        $validator->lessThanOrEqual('hours_overtime', 744);
        $validator->decimal('winter_allowance')->greaterThanOrEqual('winter_allowance', 0);
        $validator->decimal('performance_bonus')->greaterThanOrEqual('performance_bonus', 0);
        $validator->allowEmptyString('tax_rate')->decimal('tax_rate')->greaterThanOrEqual('tax_rate', 0)
            ->lessThanOrEqual('tax_rate', 50);
        $validator->allowEmptyString('deductions_descript')->maxLength('deductions_descript', 255);

        return $validator;
    }
}
