<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Seniority allowance may be left empty: it is then calculated from the start of the total length
 * of service (completed years x Payroll rate seniority_per_year).
 */
class AutomaticSeniorityAllowance extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('payroll_employees')
            ->changeColumn('seniority_pct', 'decimal', [
                'default' => null, 'precision' => 5, 'scale' => 2, 'null' => true,
                'comment' => 'Seniority allowance (minulo delo) in %; empty: from service_start',
            ])
            ->update();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->execute('UPDATE payroll_employees SET seniority_pct = 0 WHERE seniority_pct IS NULL');
        $this->table('payroll_employees')
            ->changeColumn('seniority_pct', 'decimal', [
                'default' => 0, 'precision' => 5, 'scale' => 2, 'null' => false,
                'comment' => 'Seniority allowance (minulo delo) in %',
            ])
            ->update();
    }
}
