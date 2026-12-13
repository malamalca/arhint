<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Commuting reimbursement per working day may be left empty: it is then calculated from the
 * distance (full km x 2 x Payroll rate commute_per_km).
 */
class CommuteFromDistance extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('payroll_employees')
            ->changeColumn('commute_daily', 'decimal', [
                'default' => null, 'precision' => 8, 'scale' => 2, 'null' => true,
                'comment' => 'Commuting reimbursement per working day; empty: from commute_km',
            ])
            ->update();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->execute('UPDATE payroll_employees SET commute_daily = 0 WHERE commute_daily IS NULL');
        $this->table('payroll_employees')
            ->changeColumn('commute_daily', 'decimal', [
                'default' => 0, 'precision' => 8, 'scale' => 2, 'null' => false,
                'comment' => 'Commuting reimbursement per working day',
            ])
            ->update();
    }
}
