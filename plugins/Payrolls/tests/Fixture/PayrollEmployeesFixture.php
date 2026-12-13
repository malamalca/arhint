<?php
declare(strict_types=1);

namespace Payrolls\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

/**
 * PayrollEmployeesFixture: two employees of the first company (one joins mid-month), one inactive.
 */
class PayrollEmployeesFixture extends TestFixture
{
    /**
     * @return void
     */
    public function init(): void
    {
        $base = [
            'owner_id' => COMPANY_FIRST, 'contact_id' => null, 'iban' => null, 'bic' => null, 'job_title' => null,
            'emso' => null, 'street' => null, 'zip' => null, 'city' => null, 'service_start' => null,
            'date_start' => null, 'date_end' => null, 'weekly_hours' => 40, 'seniority_pct' => 0,
            'increased_allowance' => true, 'children' => 0, 'children_special' => 0, 'other_dependents' => 0,
            'meal_rate' => null, 'commute_daily' => 0, 'commute_km' => null, 'active' => true,
            'created' => '2026-01-01 08:00:00', 'modified' => '2026-01-01 08:00:00',
        ];
        $this->records = [
            [
                'id' => PAYROLL_EMPLOYEE_1, 'name' => 'Janez Novak', 'tax_no' => '87654321',
                'iban' => 'SI56340001014541406', 'bic' => 'KSPKSI22', 'emso' => '0101980500123',
                'street' => 'Testna ulica 1', 'zip' => '1230', 'city' => 'Domžale', 'service_start' => '2006-05-06',
                'base_gross' => 1880, 'seniority_pct' => null, 'children' => 1,
                'commute_daily' => 25.20, 'commute_km' => 194,
            ] + $base,
            [
                'id' => PAYROLL_EMPLOYEE_2, 'name' => 'Ana Kranjc', 'tax_no' => '12345670',
                'base_gross' => 1600, 'weekly_hours' => 20, 'date_start' => '2026-11-16',
            ] + $base,
            [
                'id' => PAYROLL_EMPLOYEE_3, 'name' => 'Bivši Delavec', 'tax_no' => null,
                'base_gross' => 1500, 'active' => false,
            ] + $base,
        ];
        parent::init();
    }
}
