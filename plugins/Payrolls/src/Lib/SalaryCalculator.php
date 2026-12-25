<?php
declare(strict_types=1);

namespace Payrolls\Lib;

/**
 * Monthly pay of one employee under Slovenian law (employment income, vrsta dohodka 1101).
 *
 *  1. Gross pay: hourly rate (contract gross / monthly fund of hours, increased by the seniority
 *     allowance) times the hours worked, public holidays and annual leave; sick leave paid by the
 *     employer at sick_pct (80 % by default, ZZVZZ art. 31); overtime at 100 % + overtime_pct;
 *     plus a taxable bonus (e.g. job performance).
 *  2. Employee contributions on the gross pay, each rounded to cents, plus the flat compulsory
 *     health contribution (OZP).
 *  3. Employer contributions on the gross pay, but at least on the lowest contribution base
 *     (ZPIZ-2 art. 144, proportional to working time and paid hours). On the difference between
 *     that base and the gross pay the employer also pays the employee contributions.
 *  4. Income tax withheld (akontacija dohodnine, ZDoh-2 art. 127): gross pay minus employee
 *     contributions (OZP included) minus the general allowance (increased for low pay unless the
 *     employee declined it) and allowances for dependents, taxed by 1/12 of the annual scale.
 *  5. Net pay = gross - employee contributions - tax. Payout = net + tax-free reimbursements
 *     for meals and commuting - other deductions (loans, garnishments, union fees).
 *
 * Pure function: no database, rates are passed in (see Rates).
 */
class SalaryCalculator
{
    /**
     * Contribution keys and labels in the order of the REK-1 form.
     *
     * @var array<string, string>
     */
    public const CONTRIBUTIONS = [
        'pension' => 'PIZ',
        'health' => 'ZZ',
        'longterm_care' => 'DO',
        'parental' => 'starševsko varstvo',
        'unemployment' => 'zaposlovanje',
        'injury' => 'poškodbe pri delu',
    ];

    /**
     * Calculates the pay.
     *
     * @param array<string, mixed> $employee base_gross, weekly_hours, seniority_pct, increased_allowance,
     *   children, children_special, other_dependents, meal_rate, commute_daily (empty: from commute_km),
     *   commute_km (one-way distance).
     * @param array<string, mixed> $input fund_hours, hours_worked, hours_holiday, hours_vacation, hours_sick,
     *   sick_pct, hours_overtime, overtime_pct, bonus, meal_days, commute_days, deductions.
     * @param array<string, mixed> $rates Rates valid on the payment date (Rates::on()).
     * @param float|null $ozp Compulsory health contribution for the month; null: from $rates.
     * @return array<string, mixed>
     */
    public static function calculate(array $employee, array $input, array $rates, ?float $ozp = null): array
    {
        $num = fn(array $a, string $k, float $default = 0.0): float => isset($a[$k]) && $a[$k] !== ''
            ? (float)$a[$k] : $default;
        $warnings = [];

        $weekly = $num($employee, 'weekly_hours', 40.0);
        $fund = $num($input, 'fund_hours');
        $baseGross = $num($employee, 'base_gross');
        $seniority = $num($employee, 'seniority_pct');
        $hourly = $fund > 0 ? $baseGross / $fund : 0.0;
        $hourlyWithSeniority = $hourly * (1 + $seniority / 100);

        $hours = [
            'worked' => $num($input, 'hours_worked'),
            'holiday' => $num($input, 'hours_holiday'),
            'vacation' => $num($input, 'hours_vacation'),
            'sick' => $num($input, 'hours_sick'),
            'overtime' => $num($input, 'hours_overtime'),
        ];
        $sickPct = $num($input, 'sick_pct', 80.0);
        $overtimePct = $num($input, 'overtime_pct', 30.0);

        $pay = [
            'work' => round($hourlyWithSeniority * $hours['worked'], 2),
            'overtime' => round($hourlyWithSeniority * $hours['overtime'] * (1 + $overtimePct / 100), 2),
            'bonus' => round($num($input, 'bonus'), 2),
            'holiday' => round($hourlyWithSeniority * $hours['holiday'], 2),
            'vacation' => round($hourlyWithSeniority * $hours['vacation'], 2),
            'sick' => round($hourlyWithSeniority * $hours['sick'] * $sickPct / 100, 2),
        ];

        // Reimbursements: the part above the tax-free amounts of the Uredba is taxable pay
        $statutoryMeal = (float)($rates['meal_per_day'] ?? 0);
        $mealRate = $num($employee, 'meal_rate', $statutoryMeal);
        $mealDays = $num($input, 'meal_days');
        $meal = round($mealDays * $mealRate, 2);
        if ($statutoryMeal > 0 && $mealRate > $statutoryMeal + 0.005) {
            $warnings[] = __d(
                'payrolls',
                'The meal allowance exceeds the tax-free amount of {0} EUR per day; the excess is taxable.',
                number_format($statutoryMeal, 2, ',', '.'),
            );
            $pay['meal_taxable'] = round($meal - $mealDays * $statutoryMeal, 2);
            $meal = round($meal - $pay['meal_taxable'], 2);
        }
        $commuteDays = $num($input, 'commute_days');
        $commuteKm = $employee['commute_km'] ?? null;
        $commuteDaily = $employee['commute_daily'] ?? null;
        if (($commuteDaily === null || $commuteDaily === '') && $commuteKm !== null && $commuteKm !== '') {
            // No amount per day: the statutory rate for the way to work and back
            $commuteDaily = floor((float)$commuteKm) * 2 * (float)($rates['commute_per_km'] ?? 0);
        }
        $commute = round($commuteDays * (float)$commuteDaily, 2);
        if ($commute > 0 && ($commuteKm === null || $commuteKm === '')) {
            $warnings[] = __d(
                'payrolls',
                'The distance to work is not entered; the commuting reimbursement is treated as tax-free.',
            );
        } elseif ($commute > 0) {
            // commute_km is the one-way distance; the Uredba counts the way to work and back
            $exempt = max(
                round(floor((float)$commuteKm) * 2 * (float)($rates['commute_per_km'] ?? 0) * $commuteDays, 2),
                (float)($rates['commute_min_exempt'] ?? 0),
            );
            if ($commute > $exempt) {
                $pay['commute_taxable'] = round($commute - $exempt, 2);
                $commute = $exempt;
            }
        }

        $gross = round(array_sum($pay), 2);
        $seniorityPay = round(
            $hourly * $seniority / 100 * ($hours['worked'] + $hours['holiday'] + $hours['vacation']),
            2,
        );

        $minWage = (float)($rates['min_wage'] ?? 0);
        if ($minWage > 0 && $weekly > 0 && $baseGross * 40 / $weekly < $minWage - 0.005) {
            $warnings[] = __d(
                'payrolls',
                'The contract gross pay is below the minimum wage ({0} EUR for full time).',
                number_format($minWage, 2, ',', '.'),
            );
        }

        // Employee contributions
        $employeeContributions = [];
        foreach ($rates['employee'] as $key => $rate) {
            $employeeContributions[$key] = round($gross * (float)$rate / 100, 2);
        }
        $ozp = $gross > 0 ? ($ozp ?? (float)$rates['ozp']) : 0.0;
        $employeeTotal = round(array_sum($employeeContributions) + $ozp, 2);

        // Lowest contribution base, proportional to working time and paid hours
        $paidHours = $hours['worked'] + $hours['holiday'] + $hours['vacation'] + $hours['sick'];
        $share = $fund > 0 ? min(1.0, $paidHours / $fund) : 0.0;
        $minBase = round((float)$rates['min_base'] * min(1.0, $weekly / 40) * $share, 2);
        $contributionBase = max($gross, $minBase);

        $employerContributions = [];
        foreach ($rates['employer'] as $key => $rate) {
            $employerContributions[$key] = round($contributionBase * (float)$rate / 100, 2);
        }
        $topUpByType = [];
        $topUp = 0.0;
        if ($contributionBase > $gross) {
            foreach ($rates['employee'] as $key => $rate) {
                $topUpByType[$key] = round(($contributionBase - $gross) * (float)$rate / 100, 2);
            }
            $topUp = round(array_sum($topUpByType), 2);
        }
        $employerTotal = round(array_sum($employerContributions) + $topUp, 2);

        // Income tax
        $allowances = ['general' => (float)$rates['general_allowance']];
        $increased = $rates['increased_allowance'];
        if (($employee['increased_allowance'] ?? true) && $gross <= (float)$increased['limit']) {
            $allowances['general'] += max(
                0.0,
                round((float)$increased['constant'] - (float)$increased['coefficient'] * $gross, 2),
            );
        }
        $children = (int)$num($employee, 'children');
        $dependents = 0.0;
        for ($n = 1; $n <= $children; $n++) {
            $dependents += Rates::childAllowance($rates, $n);
        }
        $dependents += (int)$num($employee, 'children_special') * (float)$rates['child_special_needs'];
        $dependents += (int)$num($employee, 'other_dependents') * (float)$rates['other_dependent'];
        $allowances['dependents'] = round($dependents, 2);

        $taxableIncome = round($gross - $employeeTotal, 2);
        $taxBase = round(max(0.0, $taxableIncome - $allowances['general'] - $allowances['dependents']), 2);
        $tax = self::tax($taxBase, $rates['tax_brackets']);

        $net = round($gross - $employeeTotal - $tax, 2);

        // Deductions
        $deductions = round($num($input, 'deductions'), 2);
        $payout = round($net + $meal + $commute - $deductions, 2);
        if ($payout < 0) {
            $warnings[] = __d('payrolls', 'The deductions exceed the pay.');
        }

        return [
            'hourly' => round($hourly, 4),
            'hours' => $hours,
            'pay' => $pay,
            'seniority' => $seniorityPay,
            'gross' => $gross,
            'employee_contributions' => $employeeContributions,
            'ozp' => $ozp,
            'employee_total' => $employeeTotal,
            'contribution_base' => $contributionBase,
            'employer_contributions' => $employerContributions,
            'employer_top_up' => $topUp,
            'top_up_by_type' => $topUpByType,
            'employer_total' => $employerTotal,
            'taxable_income' => $taxableIncome,
            'allowances' => $allowances,
            'tax_base' => $taxBase,
            'tax' => $tax,
            'net' => $net,
            'meal' => $meal,
            'commute' => $commute,
            'deductions' => $deductions,
            'payout' => $payout,
            'employer_cost' => round($gross + $employerTotal + $meal + $commute, 2),
            'warnings' => $warnings,
        ];
    }

    /**
     * Other employment income paid separately (REK-O 1151): winter allowance and performance bonus.
     *
     *  - Winter allowance up to the statutory amount (half of the minimum wage, proportional to working
     *    time and duration of employment) is exempt from contributions. The income tax exemption
     *    is subject to the joint annual limit.
     *  - The rest of the winter allowance counts as performance bonus. Performance bonus bears all
     *    contributions (no OZP, no lowest base) and is exempt from tax up to the joint yearly limit
     *    (bonus_tax_free_cap) less the winter allowance and bonuses already paid in the year.
     *  - Tax on the taxable part (less its employee contributions) is withheld at tax_rate, by default
     *    the marginal rate of the employee's regular monthly pay; no allowances are applied.
     *
     * @param array<string, mixed> $employee As in calculate().
     * @param array<string, mixed> $input winter_allowance, performance_bonus, tax_rate, deductions,
     *   winter_statutory (annual entitlement), used_winter (previously exempt from contributions
     *   for that entitlement year), used_tax_free (amount exempt from income tax already
     *   paid in the year, winter allowance included), fund_hours.
     * @param array<string, mixed> $rates Rates valid on the payment date.
     * @return array<string, mixed>
     */
    public static function calculateOther(array $employee, array $input, array $rates): array
    {
        $num = fn(array $a, string $k, float $default = 0.0): float => isset($a[$k]) && $a[$k] !== ''
            ? (float)$a[$k] : $default;
        $warnings = [];

        $winter = round($num($input, 'winter_allowance'), 2);
        $statutory = round($num($input, 'winter_statutory', (float)$rates['winter_allowance']), 2);
        $remaining = max(0.0, round($statutory - $num($input, 'used_winter'), 2));
        $winterExempt = min($winter, $remaining);
        $performance = round($num($input, 'performance_bonus') + $winter - $winterExempt, 2);
        $gross = round($winter + $num($input, 'performance_bonus'), 2);

        $cap = $rates['bonus_tax_free_cap'] ?? null;
        if ($cap === null && $performance > 0) {
            $warnings[] = __d(
                'payrolls',
                'The tax-free limit of performance bonuses is not set (Payrolls.rates.YYYY-MM-DD.bonus_tax_free_cap); '
                . 'the whole bonus is taxed.',
            );
        }
        // A prior performance bonus can exhaust the income tax cap without using the
        // contribution exemption for winter allowance. Never charge contributions twice.
        $capLeft = $cap === null ? $winterExempt : max(0.0, (float)$cap - $num($input, 'used_tax_free'));
        $winterTaxFree = round(min($winterExempt, $capLeft), 2);
        $winterTaxable = round($winterExempt - $winterTaxFree, 2);
        $taxFree = round(min($performance, max(0.0, $capLeft - $winterTaxFree)), 2);
        $performanceTaxable = round($performance - $taxFree, 2);
        $taxable = round($winterTaxable + $performanceTaxable, 2);

        $employeeContributions = [];
        $employerContributions = [];
        $employeeRate = 0.0;
        foreach ($rates['employee'] as $key => $rate) {
            $employeeContributions[$key] = round($performance * (float)$rate / 100, 2);
            $employeeRate += (float)$rate;
        }
        foreach ($rates['employer'] as $key => $rate) {
            $employerContributions[$key] = round($performance * (float)$rate / 100, 2);
        }
        $employeeTotal = round(array_sum($employeeContributions), 2);
        $employerTotal = round(array_sum($employerContributions), 2);

        $taxRate = $input['tax_rate'] ?? null;
        if ($taxRate === null || $taxRate === '') {
            $taxRate = self::marginalRate($employee, $input, $rates);
        }
        $taxBase = round(max(0.0, $taxable - $performanceTaxable * $employeeRate / 100), 2);
        $tax = round($taxBase * (float)$taxRate / 100, 2);

        $net = round($gross - $employeeTotal - $tax, 2);
        $deductions = round($num($input, 'deductions'), 2);
        $payout = round($net - $deductions, 2);
        if ($payout < 0) {
            $warnings[] = __d('payrolls', 'The deductions exceed the pay.');
        }

        return [
            'kind' => 'other',
            'pay' => ['winter' => $winterExempt, 'performance' => $performance],
            'winter_exempt' => $winterExempt,
            'winter_statutory' => $remaining,
            'performance_total' => $performance,
            'winter_taxable' => $winterTaxable,
            'performance_taxable' => $performanceTaxable,
            'tax_free' => round($winterTaxFree + $taxFree, 2),
            'gross' => $gross,
            'employee_contributions' => $employeeContributions,
            'ozp' => 0.0,
            'employee_total' => $employeeTotal,
            'employer_contributions' => $employerContributions,
            'employer_top_up' => 0.0,
            'employer_total' => $employerTotal,
            'taxable_income' => $taxable,
            'allowances' => ['general' => 0.0, 'dependents' => 0.0],
            'tax_base' => $taxBase,
            'tax_rate' => (float)$taxRate,
            'tax' => $tax,
            'net' => $net,
            'meal' => 0.0,
            'commute' => 0.0,
            'deductions' => $deductions,
            'payout' => $payout,
            'employer_cost' => round($gross + $employerTotal, 2),
            'warnings' => $warnings,
        ];
    }

    /**
     * Rate of the tax bracket of the employee's regular monthly pay (full month, no extras).
     *
     * @param array<string, mixed> $employee Employee data.
     * @param array<string, mixed> $input Input with fund_hours.
     * @param array<string, mixed> $rates Rates.
     * @return float
     */
    public static function marginalRate(array $employee, array $input, array $rates): float
    {
        $fund = (float)($input['fund_hours'] ?? 0) ?: 168.0;
        $regular = self::calculate($employee, ['fund_hours' => $fund, 'hours_worked' => $fund], $rates);
        $rate = (float)$rates['tax_brackets'][0][1];
        foreach ($rates['tax_brackets'] as [$lower, $bracketRate]) {
            if ($regular['tax_base'] > (float)$lower) {
                $rate = (float)$bracketRate;
            }
        }

        return $rate;
    }

    /**
     * Income tax withheld for the monthly tax base.
     *
     * @param float $base Tax base.
     * @param array<array{0: float, 1: float, 2?: float}> $brackets [lower bound, rate %, fixed amount], ascending.
     * @return float
     */
    public static function tax(float $base, array $brackets): float
    {
        $fixed = 0.0;
        $tax = 0.0;
        foreach ($brackets as $i => [$lower, $rate]) {
            if (isset($brackets[$i][2])) {
                $fixed = (float)$brackets[$i][2];
            } elseif ($i > 0) {
                [$prevLower, $prevRate] = $brackets[$i - 1];
                $fixed = round($fixed + ((float)$lower - (float)$prevLower) * (float)$prevRate / 100, 2);
            }
            if ($base > (float)$lower) {
                $tax = $fixed + ($base - (float)$lower) * (float)$rate / 100;
            }
        }

        return round($tax, 2);
    }

    /**
     * Amounts of the results in the input fields of the payroll booking (Expenses\Lib\Payroll).
     *
     * @param iterable<array<string, mixed>> $results Results of calculate().
     * @return array<string, float>
     */
    public static function bookingAmounts(iterable $results): array
    {
        $amounts = [
            'gross' => 0.0, 'compensations' => 0.0, 'benefits' => 0.0, 'reimbursements' => 0.0,
            'employee_contributions' => 0.0, 'income_tax' => 0.0, 'other_deductions' => 0.0,
            'employer_pension' => 0.0, 'employer_contributions' => 0.0,
        ];
        foreach ($results as $r) {
            $p = $r['pay'] + array_fill_keys(
                ['work', 'overtime', 'bonus', 'holiday', 'vacation', 'sick', 'winter', 'performance',
                    'meal_taxable', 'commute_taxable'],
                0.0,
            );
            $amounts['gross'] += $p['work'] + $p['overtime'] + $p['bonus'];
            $amounts['compensations'] += $p['holiday'] + $p['vacation'] + $p['sick'];
            $amounts['benefits'] += $p['winter'] + $p['performance'] + $p['meal_taxable'] + $p['commute_taxable'];
            $amounts['reimbursements'] += $r['meal'] + $r['commute'];
            $amounts['employee_contributions'] += $r['employee_total'] - $r['ozp'];
            $amounts['income_tax'] += $r['tax'];
            $amounts['other_deductions'] += $r['ozp'] + $r['deductions'];
            $amounts['employer_pension'] += $r['employer_contributions']['pension'] ?? 0.0;
            $amounts['employer_contributions'] += $r['employer_total']
                - ($r['employer_contributions']['pension'] ?? 0.0);
        }

        return array_map(fn(float $a): float => round($a, 2), $amounts);
    }
}
