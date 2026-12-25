<?php
declare(strict_types=1);

namespace Payrolls\Test\TestCase\Lib;

use Cake\Core\Configure;
use Cake\I18n\Date;
use Cake\TestSuite\TestCase;
use Payrolls\Lib\PayrollService;
use Payrolls\Lib\Rates;
use Payrolls\Lib\SalaryCalculator;
use Payrolls\Lib\WorkCalendar;
use RuntimeException;

/**
 * Pay calculation. Expected values are computed by hand from the 2026 rates; the first case is the
 * REK-O form of November 2026 used in the Expenses tests (net pay 1,413.90 EUR on the form).
 */
class SalaryCalculatorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function rates(): array
    {
        return Rates::on(new Date('2026-12-15'));
    }

    public function testPublishedFixedTaxAndPartialRates(): void
    {
        $this->assertSame(2211.44, SalaryCalculator::tax(7000.01, $this->rates()['tax_brackets']));
        Configure::write('Payrolls.rates', [
            '2026-01-01' => ['employee' => ['pension' => 14.0]],
            '2026-06-01' => ['employer' => ['pension' => 9.0]],
        ]);
        try {
            $rates = $this->rates();
            $this->assertCount(5, $rates['employee']);
            $this->assertCount(6, $rates['employer']);
            $this->assertSame(14.0, $rates['employee']['pension']);
            $this->assertSame(9.0, $rates['employer']['pension']);
            $this->assertSame(6.36, $rates['employee']['health']);
        } finally {
            Configure::delete('Payrolls.rates');
        }
    }

    public function testMissingAnnualRatesFailClosed(): void
    {
        Configure::write('Payrolls.rates', ['2027-01-01' => ['general_allowance' => 500.0]]);
        try {
            $this->expectException(RuntimeException::class);
            Rates::on(new Date('2027-01-15'));
        } finally {
            Configure::delete('Payrolls.rates');
        }
    }

    public function testJointTaxLimitIsSeparateFromWinterContributions(): void
    {
        $rates = $this->rates();
        $rates['bonus_tax_free_cap'] = 2500.0;
        $result = SalaryCalculator::calculateOther([], [
            'winter_allowance' => 740.94, 'used_tax_free' => 2000, 'tax_rate' => 26,
        ], $rates);
        $this->assertSame(500.0, $result['tax_free']);
        $this->assertSame(240.94, $result['winter_taxable']);
        $this->assertSame(240.94, $result['tax_base']);
        $this->assertSame(62.64, $result['tax']);
        $this->assertSame(0.0, $result['employee_total']);
        $this->assertSame(0.0, $result['employer_total']);
    }

    public function testSecondWinterPaymentOnlyUsesRemainingExemption(): void
    {
        $result = SalaryCalculator::calculateOther([], [
            'winter_allowance' => 740.94,
            'used_winter' => 740.94,
            'used_tax_free' => 740.94,
            'tax_rate' => 26,
        ], $this->rates());
        $this->assertSame(0.0, $result['winter_exempt']);
        $this->assertSame(740.94, $result['performance_total']);
        $this->assertGreaterThan(0, $result['employee_total']);
        $this->assertGreaterThan(0, $result['employer_total']);
    }

    /**
     * Full month, seniority 10 %, one child: matches the REK-O form.
     *
     * @return void
     */
    public function testMatchesRekForm(): void
    {
        $r = SalaryCalculator::calculate(
            ['base_gross' => 1880, 'seniority_pct' => 10, 'children' => 1, 'commute_daily' => 25.20, 'commute_km' => 194],
            ['fund_hours' => 168, 'hours_worked' => 168, 'meal_days' => 21, 'commute_days' => 21],
            $this->rates(),
        );

        $this->assertSame(2068.0, $r['gross']);
        $this->assertSame(188.0, $r['seniority']);
        $this->assertSame(
            ['pension' => 320.54, 'health' => 131.52, 'longterm_care' => 20.68, 'parental' => 2.07,
                'unemployment' => 2.9],
            $r['employee_contributions'],
        );
        $this->assertSame(39.36, $r['ozp']);
        $this->assertSame(517.07, $r['employee_total']);
        $this->assertSame(
            ['pension' => 183.02, 'health' => 135.66, 'longterm_care' => 20.68, 'parental' => 2.07,
                'unemployment' => 1.24, 'injury' => 10.96],
            $r['employer_contributions'],
        );
        $this->assertSame(353.63, $r['employer_total']);
        $this->assertSame(137.03, $r['tax']);
        $this->assertSame(1413.9, $r['net']);
        $this->assertSame(167.16, $r['meal']);
        $this->assertSame(529.2, $r['commute']);
        $this->assertSame(2110.26, $r['payout']);
        $this->assertSame([], $r['warnings']);

        $this->assertSame([
            'gross' => 2068.0, 'compensations' => 0.0, 'benefits' => 0.0, 'reimbursements' => 696.36,
            'employee_contributions' => 477.71, 'income_tax' => 137.03, 'other_deductions' => 39.36,
            'employer_pension' => 183.02, 'employer_contributions' => 170.61,
        ], SalaryCalculator::bookingAmounts([$r]));
    }

    /**
     * Pay below the lowest contribution base: the employer pays contributions on the base and
     * the employee contributions on the difference.
     *
     * @return void
     */
    public function testLowestContributionBase(): void
    {
        $r = SalaryCalculator::calculate(
            ['base_gross' => 1500],
            ['fund_hours' => 160, 'hours_worked' => 152, 'hours_holiday' => 8],
            $this->rates(),
        );

        $this->assertSame(['work' => 1425.0, 'overtime' => 0.0, 'bonus' => 0.0, 'holiday' => 75.0,
            'vacation' => 0.0, 'sick' => 0.0], $r['pay']);
        $this->assertSame(1500.0, $r['gross']);
        $this->assertSame(385.86, $r['employee_total']);
        $this->assertSame(462.66, $r['allowances']['general']);
        $this->assertSame(104.24, $r['tax']);
        $this->assertSame(1009.9, $r['net']);
        $this->assertSame(1521.62, $r['contribution_base']);
        $this->assertSame(
            ['pension' => 134.66, 'health' => 99.82, 'longterm_care' => 15.22, 'parental' => 1.52,
                'unemployment' => 0.91, 'injury' => 8.06],
            $r['employer_contributions'],
        );
        $this->assertSame(5.0, $r['employer_top_up']);
        $this->assertSame(265.19, $r['employer_total']);
    }

    /**
     * Increased general allowance for low pay, and without it when the employee declined it.
     *
     * @return void
     */
    public function testIncreasedGeneralAllowance(): void
    {
        $input = ['fund_hours' => 168, 'hours_worked' => 168];
        $r = SalaryCalculator::calculate(['base_gross' => 1300], $input, $this->rates());
        $this->assertSame(674.32, $r['allowances']['general']);
        $this->assertSame(339.66, $r['employee_total']);
        $this->assertSame(45.76, $r['tax']);
        $this->assertCount(1, $r['warnings']);

        $r = SalaryCalculator::calculate(
            ['base_gross' => 1300, 'increased_allowance' => false],
            $input,
            $this->rates(),
        );
        $this->assertSame(462.66, $r['allowances']['general']);
        $this->assertSame(79.63, $r['tax']);
    }

    /**
     * Sick leave at 80 %, overtime at 130 %, deductions reduce the payout only.
     *
     * @return void
     */
    public function testSickLeaveOvertimeAndDeductions(): void
    {
        $r = SalaryCalculator::calculate(
            ['base_gross' => 1680],
            ['fund_hours' => 168, 'hours_worked' => 152, 'hours_sick' => 16, 'hours_overtime' => 2,
                'deductions' => 50],
            $this->rates(),
        );
        $this->assertSame(1520.0, $r['pay']['work']);
        $this->assertSame(128.0, $r['pay']['sick']);
        $this->assertSame(26.0, $r['pay']['overtime']);
        $this->assertSame(1674.0, $r['gross']);
        $this->assertSame(round($r['net'] - 50, 2), $r['payout']);

        $amounts = SalaryCalculator::bookingAmounts([$r]);
        $this->assertSame(1546.0, $amounts['gross']);
        $this->assertSame(128.0, $amounts['compensations']);
        $this->assertSame(89.36, $amounts['other_deductions']);
    }

    /**
     * Tax scale: fixed parts are derived from the bracket bounds.
     *
     * @return void
     */
    public function testTaxBrackets(): void
    {
        $brackets = $this->rates()['tax_brackets'];
        $this->assertSame(0.0, SalaryCalculator::tax(0.0, $brackets));
        $this->assertSame(129.62, SalaryCalculator::tax(810.12, $brackets));
        $this->assertSame(742.2, SalaryCalculator::tax(3000.0, $brackets));
    }

    /**
     * Rates change on 1 March 2026; earlier dates are unknown; configuration overrides.
     *
     * @return void
     */
    public function testRatesByDate(): void
    {
        $this->assertSame(37.17, Rates::on(new Date('2026-02-28'))['ozp']);
        $this->assertSame(39.36, Rates::on(new Date('2026-03-01'))['ozp']);
        $this->assertSame(1521.62, Rates::on(new Date('2026-03-01'))['min_base']);
        $this->assertSame(462.66, Rates::on(new Date('2026-03-01'))['general_allowance']);
        $this->assertSame(633.94, Rates::childAllowance($this->rates(), 4));

        Configure::write('Payrolls.rates', [
            '2027-01-01' => ['general_allowance' => 500.0]
                + array_diff_key(Rates::BLOCKS['2026-01-01'], ['ozp' => true]),
        ]);
        try {
            $this->assertSame(500.0, Rates::on(new Date('2027-02-01'))['general_allowance']);
            $this->assertSame(39.36, Rates::on(new Date('2027-02-01'))['ozp']);
        } finally {
            Configure::delete('Payrolls.rates');
        }

        $this->expectException(RuntimeException::class);
        Rates::on(new Date('2025-12-31'));
    }

    /**
     * Working days and public holidays.
     *
     * @return void
     */
    public function testWorkCalendar(): void
    {
        $this->assertSame('2026-04-05', WorkCalendar::easter(2026)->format('Y-m-d'));
        $this->assertSame('2027-03-28', WorkCalendar::easter(2027)->format('Y-m-d'));
        $this->assertSame(['weekdays' => 21, 'holidays' => 0, 'working' => 21], WorkCalendar::month(new Date('2026-11-10')));
        $this->assertSame(['weekdays' => 23, 'holidays' => 1, 'working' => 22], WorkCalendar::month(new Date('2026-12-01')));
        $this->assertSame(['weekdays' => 22, 'holidays' => 2, 'working' => 20], WorkCalendar::month(new Date('2026-04-30')));
    }

    /**
     * Winter allowance up to the statutory amount: no contributions, no tax (as on the payslip of
     * December 2026: 740.94 gross, 740.94 net, cost 740.94).
     *
     * @return void
     */
    public function testWinterAllowanceExempt(): void
    {
        $employee = ['base_gross' => 1880, 'seniority_pct' => 10, 'children' => 1];
        $r = SalaryCalculator::calculateOther($employee, ['winter_allowance' => 740.94], $this->rates());

        $this->assertSame(740.94, $r['gross']);
        $this->assertSame(0.0, $r['employee_total']);
        $this->assertSame(0.0, $r['employer_total']);
        $this->assertSame(0.0, $r['tax']);
        $this->assertSame(740.94, $r['net']);
        $this->assertSame(740.94, $r['payout']);
        $this->assertSame(740.94, $r['employer_cost']);
        $this->assertSame(740.94, $r['tax_free']);
        $this->assertSame([], $r['warnings']);
        $this->assertSame(740.94, SalaryCalculator::bookingAmounts([$r])['benefits']);
    }

    /**
     * Performance bonus: all contributions; tax-free within the joint limit, else taxed at the
     * marginal rate of the regular pay (26 % here) after its employee contributions.
     *
     * @return void
     */
    public function testPerformanceBonus(): void
    {
        $employee = ['base_gross' => 1880, 'seniority_pct' => 10, 'children' => 1];
        $input = ['winter_allowance' => 740.94, 'performance_bonus' => 1000, 'fund_hours' => 168];

        $rates = $this->rates();
        $rates['bonus_tax_free_cap'] = 2000.0;
        $r = SalaryCalculator::calculateOther($employee, $input, $rates);
        $this->assertSame(231.0, $r['employee_total']);
        $this->assertSame(171.0, $r['employer_total']);
        $this->assertSame(0.0, $r['tax']);
        $this->assertSame(1509.94, $r['net']);
        $this->assertSame(1740.94, $r['tax_free']);

        // Limit already used by earlier payments in the year: 1259.06 - 1000 = 259.06 left
        $r = SalaryCalculator::calculateOther($employee, $input + ['used_tax_free' => 1000], $rates);
        $this->assertSame(740.94, $r['taxable_income']);
        $this->assertSame(569.78, $r['tax_base']);
        $this->assertSame(148.14, $r['tax']);

        $r = SalaryCalculator::calculateOther($employee, $input, $this->rates());
        $this->assertSame(26.0, $r['tax_rate']);
        $this->assertSame(769.0, $r['tax_base']);
        $this->assertSame(199.94, $r['tax']);
        $this->assertSame(1310.0, $r['net']);
        $this->assertCount(1, $r['warnings']);

        $r = SalaryCalculator::calculateOther($employee, $input + ['tax_rate' => 16], $this->rates());
        $this->assertSame(123.04, $r['tax']);
    }

    /**
     * Winter allowance above the statutory amount: the excess is performance bonus.
     *
     * @return void
     */
    public function testWinterAllowanceExcess(): void
    {
        $r = SalaryCalculator::calculateOther(
            ['base_gross' => 1880],
            ['winter_allowance' => 1000, 'winter_statutory' => 740.94, 'tax_rate' => 26],
            $this->rates(),
        );
        $this->assertSame(740.94, $r['winter_exempt']);
        $this->assertSame(259.06, $r['performance_total']);
        $this->assertSame(59.84, $r['employee_total']);
        $this->assertSame(1000.0, $r['gross']);
    }

    /**
     * Month names on payment orders are Slovenian whatever the application locale.
     *
     * @return void
     */
    public function testMonthName(): void
    {
        $this->assertSame('JANUAR 2026', PayrollService::monthName(new Date('2026-01-31')));
        $this->assertSame('DECEMBER 2026', PayrollService::monthName(new Date('2026-12-01')));
    }

    /**
     * Commuting above max(0.21 EUR x 2 x full km x days, 140 EUR) and meals above 7.96 EUR a day are
     * taxable pay; without a distance the reimbursement stays tax-free with a warning.
     *
     * @return void
     */
    public function testTaxableReimbursements(): void
    {
        $rates = Rates::on(new Date('2026-12-15'));
        $employee = ['base_gross' => 1880, 'seniority_pct' => 10, 'children' => 1, 'commute_daily' => 25.20];
        $input = ['fund_hours' => 168, 'hours_worked' => 168, 'meal_days' => 21, 'commute_days' => 21];

        // 10 km: 0.21 x 2 x 10 x 21 = 88.20 is below 140, so 140 is tax-free and 389.20 taxable
        $r = SalaryCalculator::calculate($employee + ['commute_km' => 10.7], $input, $rates);
        $this->assertSame(389.2, $r['pay']['commute_taxable']);
        $this->assertSame(140.0, $r['commute']);
        $this->assertSame(2457.2, $r['gross']);
        $this->assertSame(round($r['net'] + $r['meal'] + $r['commute'], 2), $r['payout']);
        $this->assertSame(round(2457.2 * 15.5 / 100, 2), $r['employee_contributions']['pension']);
        $this->assertSame(389.2, SalaryCalculator::bookingAmounts([$r])['benefits']);

        // 50 km: 0.21 x 2 x 50 x 21 = 441.00 tax-free, 88.20 taxable
        $r = SalaryCalculator::calculate($employee + ['commute_km' => 50], $input, $rates);
        $this->assertSame(88.2, $r['pay']['commute_taxable']);
        $this->assertSame(441.0, $r['commute']);

        // 60 km: 0.21 x 2 x 60 x 21 = 529.20, everything tax-free (accountant's 11/2026 payslip)
        $r = SalaryCalculator::calculate($employee + ['commute_km' => 60], $input, $rates);
        $this->assertArrayNotHasKey('commute_taxable', $r['pay']);
        $this->assertSame(529.2, $r['commute']);
        $this->assertSame([], $r['warnings']);

        // No amount per day: 2 x 60.9 -> 60 full km x 0.21 = 25.20 a day, 529.20 tax-free
        $noDaily = ['commute_daily' => null, 'commute_km' => 60.9] + $employee;
        $r = SalaryCalculator::calculate($noDaily, $input, $rates);
        $this->assertSame(529.2, $r['commute']);
        $this->assertArrayNotHasKey('commute_taxable', $r['pay']);
        $this->assertSame(2068.0, $r['gross']);
        $this->assertSame(2110.26, $r['payout']);
        $r = SalaryCalculator::calculate(['commute_daily' => ''] + $noDaily, $input, $rates);
        $this->assertSame(529.2, $r['commute']);

        // No amount per day and no distance: no reimbursement
        $r = SalaryCalculator::calculate(['commute_daily' => null] + $employee, $input, $rates);
        $this->assertSame(0.0, $r['commute']);
        $this->assertSame([], $r['warnings']);

        // No distance: tax-free with a warning
        $r = SalaryCalculator::calculate($employee, $input, $rates);
        $this->assertSame(529.2, $r['commute']);
        $this->assertCount(1, $r['warnings']);

        // Meals at 10 EUR a day: 21 x 7.96 = 167.16 tax-free, 42.84 taxable
        $r = SalaryCalculator::calculate($employee + ['commute_km' => 200, 'meal_rate' => 10], $input, $rates);
        $this->assertSame(42.84, $r['pay']['meal_taxable']);
        $this->assertSame(167.16, $r['meal']);
        $this->assertSame(2110.84, $r['gross']);
    }
}
