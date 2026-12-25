<?php
declare(strict_types=1);

namespace Payrolls\Model\Entity;

use Cake\ORM\Entity;

/**
 * PayrollSlip Entity: pay of one employee in a payroll run.
 *
 * @property bool $performance_eligible
 * @property string $id
 * @property string $payroll_run_id
 * @property string $employee_id
 * @property string|float $hours_worked
 * @property string|float $hours_holiday
 * @property string|float $hours_vacation
 * @property string|float $hours_sick
 * @property string|float $sick_pct
 * @property string|float $hours_overtime
 * @property string|float $bonus
 * @property string|float $meal_days
 * @property string|float $commute_days
 * @property string|float $deductions
 * @property string|float $winter_allowance
 * @property string|float $performance_bonus
 * @property string|float|null $tax_rate
 * @property string|null $deductions_descript
 * @property string|float $gross
 * @property string|float $net
 * @property string|float $payout
 * @property string|float $employer_cost
 * @property string|null $result
 * @property \Payrolls\Model\Entity\PayrollEmployee|null $employee
 * @property \Payrolls\Model\Entity\PayrollRun|null $payroll_run
 */
class PayrollSlip extends Entity
{
    /**
     * Input fields editable by the user.
     *
     * @var array<string>
     */
    public const INPUTS = [
        'hours_worked', 'hours_holiday', 'hours_vacation', 'hours_sick', 'sick_pct', 'hours_overtime',
        'bonus', 'meal_days', 'commute_days', 'deductions', 'deductions_descript',
    ];

    /**
     * Input fields of other income (winter allowance, performance bonus).
     *
     * @var array<string>
     */
    public const OTHER_INPUTS = [
        'winter_allowance', 'performance_bonus', 'performance_eligible', 'tax_rate', 'deductions',
        'deductions_descript',
    ];

    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'hours_worked' => true,
        'hours_holiday' => true,
        'hours_vacation' => true,
        'hours_sick' => true,
        'sick_pct' => true,
        'hours_overtime' => true,
        'bonus' => true,
        'meal_days' => true,
        'commute_days' => true,
        'deductions' => true,
        'deductions_descript' => true,
        'winter_allowance' => true,
        'performance_bonus' => true,
        'performance_eligible' => true,
        'tax_rate' => true,
    ];

    /**
     * Stored calculation.
     *
     * @return array<string, mixed>
     */
    public function resultData(): array
    {
        $data = $this->result ? json_decode($this->result, true) : null;

        return is_array($data) ? $data : [];
    }
}
