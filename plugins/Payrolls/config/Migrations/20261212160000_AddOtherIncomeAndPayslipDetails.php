<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Other employment income (winter allowance, performance bonus; REK-O 1151) and the data printed
 * on payslips and payment orders.
 */
class AddOtherIncomeAndPayslipDetails extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('payroll_runs')
            ->addColumn('kind', 'string', [
                'default' => 'salary', 'limit' => 20, 'null' => false, 'after' => 'owner_id',
                'comment' => 'salary: monthly pay (1101); other: other income (1151)',
            ])
            ->update();

        $money = ['default' => 0, 'precision' => 15, 'scale' => 2, 'null' => false];
        $this->table('payroll_slips')
            ->addColumn('winter_allowance', 'decimal', $money + ['after' => 'bonus'])
            ->addColumn('performance_bonus', 'decimal', $money + ['after' => 'winter_allowance'])
            ->addColumn('tax_rate', 'decimal', [
                'default' => null, 'precision' => 5, 'scale' => 2, 'null' => true, 'after' => 'performance_bonus',
                'comment' => 'Withholding rate for taxable other income; empty: marginal rate of the regular pay',
            ])
            ->update();

        $this->table('payroll_employees')
            ->addColumn('emso', 'string', ['default' => null, 'limit' => 13, 'null' => true, 'after' => 'tax_no'])
            ->addColumn('street', 'string', ['default' => null, 'limit' => 200, 'null' => true, 'after' => 'emso'])
            ->addColumn('zip', 'string', ['default' => null, 'limit' => 20, 'null' => true, 'after' => 'street'])
            ->addColumn('city', 'string', ['default' => null, 'limit' => 100, 'null' => true, 'after' => 'zip'])
            ->addColumn('bic', 'string', ['default' => null, 'limit' => 11, 'null' => true, 'after' => 'iban'])
            ->addColumn('service_start', 'date', [
                'default' => null, 'null' => true, 'after' => 'date_end',
                'comment' => 'Start of the total length of service (delovna doba), counted to the payment date',
            ])
            ->update();
    }
}
