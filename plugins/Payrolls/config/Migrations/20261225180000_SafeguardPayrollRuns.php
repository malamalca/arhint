<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class SafeguardPayrollRuns extends BaseMigration
{
    /**
     * Refuse duplicates without deleting or combining existing financial records.
     */
    public function up(): void
    {
        if (
            $this->fetchRow(
                'SELECT 1 FROM payroll_runs GROUP BY owner_id, period, kind HAVING COUNT(*) > 1 LIMIT 1',
            )
        ) {
            throw new RuntimeException('Resolve duplicate payroll runs (owner_id, period, kind) before migrating.');
        }

        $this->table('payroll_runs')
            ->addIndex(['owner_id', 'period', 'kind'], ['unique' => true, 'name' => 'uq_payroll_period_kind'])
            ->addColumn('paid', 'boolean', ['default' => false, 'null' => false])
            ->update();
        $this->table('payroll_employees')
            ->addColumn('full_winter_allowance', 'boolean', ['default' => false, 'null' => false])
            ->update();
        $this->table('payroll_slips')
            ->addColumn('performance_eligible', 'boolean', ['default' => false, 'null' => false])
            ->update();
    }

    /**
     * Remove the new flags and the unique key.
     */
    public function down(): void
    {
        $this->table('payroll_slips')->removeColumn('performance_eligible')->update();
        $this->table('payroll_employees')->removeColumn('full_winter_allowance')->update();
        $this->table('payroll_runs')->removeIndexByName('uq_payroll_period_kind')->removeColumn('paid')->update();
    }
}
