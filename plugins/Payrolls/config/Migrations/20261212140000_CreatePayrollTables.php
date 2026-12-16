<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Payroll: employees, monthly payroll runs and payslips.
 */
class CreatePayrollTables extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $money = fn(?string $comment = null) => array_filter([
            'default' => 0, 'precision' => 15, 'scale' => 2, 'null' => false, 'comment' => $comment,
        ], fn($v) => $v !== null);

        $this->table('payroll_employees', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('owner_id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('contact_id', 'uuid', ['default' => null, 'null' => true, 'comment' => 'Crm person'])
            ->addColumn('name', 'string', ['default' => null, 'limit' => 200, 'null' => false])
            ->addColumn('tax_no', 'string', ['default' => null, 'limit' => 20, 'null' => true])
            ->addColumn('iban', 'string', ['default' => null, 'limit' => 40, 'null' => true])
            ->addColumn('job_title', 'string', ['default' => null, 'limit' => 200, 'null' => true])
            ->addColumn('date_start', 'date', ['default' => null, 'null' => true])
            ->addColumn('date_end', 'date', ['default' => null, 'null' => true])
            ->addColumn('base_gross', 'decimal', $money('Monthly contract gross pay for a full month'))
            ->addColumn('weekly_hours', 'decimal', [
                'default' => 40, 'precision' => 5, 'scale' => 2, 'null' => false,
            ])
            ->addColumn('seniority_pct', 'decimal', [
                'default' => 0, 'precision' => 5, 'scale' => 2, 'null' => false,
                'comment' => 'Seniority allowance (minulo delo) in %',
            ])
            ->addColumn('increased_allowance', 'boolean', [
                'default' => true, 'null' => false,
                'comment' => 'Increased general allowance in tax withholding (false: employee declined it)',
            ])
            ->addColumn('children', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('children_special', 'integer', [
                'default' => 0, 'null' => false, 'comment' => 'Children with special needs',
            ])
            ->addColumn('other_dependents', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('meal_rate', 'decimal', [
                'default' => null, 'precision' => 8, 'scale' => 2, 'null' => true,
                'comment' => 'Meal allowance per day; empty: statutory amount',
            ])
            ->addColumn('commute_daily', 'decimal', [
                'default' => 0, 'precision' => 8, 'scale' => 2, 'null' => false,
                'comment' => 'Commuting reimbursement per working day',
            ])
            ->addColumn('active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['owner_id', 'active'])
            ->create();

        $this->table('payroll_runs', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('owner_id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('period', 'date', ['default' => null, 'null' => false, 'comment' => 'First day of the month'])
            ->addColumn('payment_date', 'date', ['default' => null, 'null' => false])
            ->addColumn('title', 'string', ['default' => null, 'limit' => 200, 'null' => false])
            ->addColumn('fund_hours', 'decimal', [
                'default' => 0, 'precision' => 6, 'scale' => 2, 'null' => false,
                'comment' => 'Hours of the month for full time (weekdays x 8)',
            ])
            ->addColumn('holiday_hours', 'decimal', [
                'default' => 0, 'precision' => 6, 'scale' => 2, 'null' => false,
                'comment' => 'Public holidays on weekdays, in hours for full time',
            ])
            ->addColumn('status', 'string', ['default' => 'draft', 'limit' => 20, 'null' => false])
            ->addColumn('booking_order_id', 'uuid', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['owner_id', 'period'])
            ->create();

        $hours = ['default' => 0, 'precision' => 6, 'scale' => 2, 'null' => false];
        $this->table('payroll_slips', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('payroll_run_id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('employee_id', 'uuid', ['default' => null, 'null' => false])
            ->addColumn('hours_worked', 'decimal', $hours)
            ->addColumn('hours_holiday', 'decimal', $hours)
            ->addColumn('hours_vacation', 'decimal', $hours)
            ->addColumn('hours_sick', 'decimal', $hours)
            ->addColumn('sick_pct', 'decimal', ['default' => 80, 'precision' => 5, 'scale' => 2, 'null' => false])
            ->addColumn('hours_overtime', 'decimal', $hours)
            ->addColumn('bonus', 'decimal', $money('Taxable bonus, e.g. job performance'))
            ->addColumn('meal_days', 'decimal', $hours)
            ->addColumn('commute_days', 'decimal', $hours)
            ->addColumn('deductions', 'decimal', $money('Deductions from net pay'))
            ->addColumn('deductions_descript', 'string', ['default' => null, 'limit' => 255, 'null' => true])
            ->addColumn('gross', 'decimal', $money())
            ->addColumn('net', 'decimal', $money())
            ->addColumn('payout', 'decimal', $money())
            ->addColumn('employer_cost', 'decimal', $money())
            ->addColumn('result', 'text', [
                'default' => null, 'null' => true,
                'comment' => 'JSON: calculation with the employee data and rates used',
            ])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['payroll_run_id'])
            ->addIndex(['employee_id'])
            ->create();
    }
}
