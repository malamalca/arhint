<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Distance between the residence and the place of work: the commuting reimbursement above the
 * tax-free amount (Uredba, per full kilometre and day of attendance) is taxable pay.
 */
class AddCommuteDistance extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('payroll_employees')
            ->addColumn('commute_km', 'decimal', [
                'default' => null, 'precision' => 6, 'scale' => 1, 'null' => true, 'after' => 'commute_daily',
                'comment' => 'Distance residence - place of work in km; empty: reimbursement treated as tax-free',
            ])
            ->update();
    }
}
