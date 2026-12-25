<?php
declare(strict_types=1);

namespace Payrolls\Lib;

use Cake\Core\Configure;
use Cake\I18n\Date;
use RuntimeException;

/**
 * Statutory rates for Slovenian payroll (employment income, vrsta dohodka 1101), by validity date.
 *
 * Configure new dated blocks under Payrolls.rates. Contribution rates carry forward by key.
 * The income tax scale, allowances and bonus limit belong to their own calendar year.
 *
 * Sources for 2026:
 *  - ZPSV and ZDOsk: contribution rates, long-term care (DO) 1% + 1% from 1 July 2025
 *  - ZZVZZ: compulsory health contribution (OZP) 37.17 EUR, 39.36 EUR from 1 March 2026
 *  - ZPIZ-2, art. 144: lowest contribution base 1,436.95 EUR, 1,521.62 EUR from 1 March 2026
 *  - Pravilnik o dolocitvi usklajenih zneskov olajsav ... za leto 2026 (Ur. l. RS, 104/25):
 *    general allowance 5,551.93 EUR/year, monthly scale = 1/12 of the annual scale
 *  - Zakon o minimalni plači: 1,481.88 EUR from 1 January 2026
 *  - Uredba o višini povračil stroškov v zvezi z delom: meals 7.96 EUR per day; commuting
 *    0.21 EUR per full km of one-way distance and day of attendance, at least 140 EUR a month
 *    (the 0.21 rate is in force since July 2022)
 *
 * The allowance for the fourth and each further child (child_step) is derived from the increase
 * between the second and the third child; verify it against the Pravilnik before relying on it.
 */
class Rates
{
    /**
     * Rate blocks by validity date. A later block overrides only the keys it names.
     *
     * Contribution rates are percent; amounts are EUR per month.
     *
     * @var array<string, array<string, mixed>>
     */
    public const BLOCKS = [
        '2026-01-01' => [
            'employee' => [
                'pension' => 15.50,
                'health' => 6.36,
                'longterm_care' => 1.00,
                'parental' => 0.10,
                'unemployment' => 0.14,
            ],
            'employer' => [
                'pension' => 8.85,
                'health' => 6.56,
                'longterm_care' => 1.00,
                'parental' => 0.10,
                'unemployment' => 0.06,
                'injury' => 0.53,
            ],
            'ozp' => 37.17,
            'min_base' => 1436.95,
            'min_wage' => 1481.88,
            // Monthly scale: [lower bound, rate %, published fixed amount].
            'tax_brackets' => [
                [0.0, 16.0, 0.0],
                [810.12, 26.0, 129.62],
                [2382.70, 33.0, 538.49],
                [4765.41, 39.0, 1324.78],
                [6862.19, 50.0, 2142.53],
            ],
            'general_allowance' => 462.66,
            // Increased general allowance: constant - coefficient * gross income, up to the limit.
            'increased_allowance' => ['constant' => 1736.03, 'coefficient' => 1.17259, 'limit' => 1480.51],
            // Dependent children: first, second, third, ... ; each further child adds `child_step`.
            'children' => [249.65, 271.40, 452.67],
            'child_step' => 181.27,
            'child_special_needs' => 904.69,
            'other_dependent' => 249.65,
            // Seniority allowance per completed year of total service, when not set on the employee
            'seniority_per_year' => 0.5,
            'meal_per_day' => 7.96,
            // Commuting: tax-free per full km of distance, both ways, and day of attendance; a monthly amount
            // up to commute_min_exempt is always tax-free
            'commute_per_km' => 0.21,
            'commute_min_exempt' => 140.0,
            'hours_per_day' => 8,
            // Winter allowance (ZPZR): half of the minimum wage, exempt from contributions and tax
            'winter_allowance' => 740.94,
            // Joint tax-free limit of performance bonus and winter allowance in a year (ZDoh-2 art. 44):
            // 100 % of the average monthly pay in Slovenia. Not known here; set Payrolls.rates.
            'bonus_tax_free_cap' => null,
        ],
        '2026-03-01' => [
            'ozp' => 39.36,
            'min_base' => 1521.62,
        ],
    ];

    /**
     * Employee lists also work before the new annual tax scale has been entered.
     */
    public static function seniorityOn(Date $date): float
    {
        $blocks = (array)Configure::read('Payrolls.rates', []);
        ksort($blocks);
        $rate = self::BLOCKS['2026-01-01']['seniority_per_year'];
        foreach ($blocks as $from => $values) {
            if ($from <= $date->format('Y-m-d') && isset($values['seniority_per_year'])) {
                $rate = (float)$values['seniority_per_year'];
            }
        }

        return $rate;
    }

    /**
     * Rates valid on the date.
     *
     * @param \Cake\I18n\Date $date Date.
     * @return array<string, mixed>
     * @throws \RuntimeException When no rates are known for the date.
     */
    public static function on(Date $date): array
    {
        $blocks = self::BLOCKS;
        $maps = ['employee', 'employer', 'increased_allowance'];
        foreach ((array)Configure::read('Payrolls.rates', []) as $from => $values) {
            if (!is_array($values) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string)$from)) {
                throw new RuntimeException(__d('payrolls', 'Invalid payroll rates.'));
            }
            foreach ($maps as $key) {
                if (isset($values[$key]) && is_array($values[$key])) {
                    $values[$key] += $blocks[$from][$key] ?? [];
                }
            }
            $blocks[$from] = array_replace($blocks[$from] ?? [], $values);
        }
        ksort($blocks);

        $day = $date->format('Y-m-d');
        $rates = [];
        $annual = [];
        $year = $date->format('Y-');
        foreach ($blocks as $from => $values) {
            if ($from > $day) {
                break;
            }
            if (str_starts_with((string)$from, $year)) {
                $annual = array_replace_recursive($annual, $values);
            }
            foreach ($maps as $key) {
                if (array_key_exists($key, $values)) {
                    if (!is_array($values[$key])) {
                        throw new RuntimeException(__d('payrolls', 'Invalid payroll rates.'));
                    }
                    $values[$key] += $rates[$key] ?? [];
                }
            }
            $rates = array_replace($rates, $values);
        }
        $required = ['tax_brackets', 'general_allowance', 'increased_allowance', 'children', 'child_step',
            'child_special_needs', 'other_dependent'];
        $increase = (array)($annual['increased_allowance'] ?? []);
        if (
            array_diff($required, array_keys($annual))
            || array_diff(['constant', 'coefficient', 'limit'], array_keys($increase))
        ) {
            throw new RuntimeException(__d('payrolls', 'No payroll rates are known for {0}.', $date->format('d.m.Y')));
        }
        $rates['bonus_tax_free_cap'] = $annual['bonus_tax_free_cap'] ?? null;
        if (
            !is_array($rates['tax_brackets']) || !array_is_list($rates['tax_brackets'])
            || !$rates['tax_brackets'] || !is_array($rates['children']) || !$rates['children']
            || !array_is_list($rates['children'])
        ) {
            throw new RuntimeException(__d('payrolls', 'Invalid payroll rates.'));
        }
        $amounts = ['general_allowance', 'child_step', 'child_special_needs', 'other_dependent',
            'min_base', 'min_wage', 'ozp', 'winter_allowance', 'meal_per_day', 'commute_per_km',
            'commute_min_exempt', 'hours_per_day', 'seniority_per_year'];
        foreach ($amounts as $key) {
            if (!isset($rates[$key]) || !is_numeric($rates[$key]) || $rates[$key] < 0) {
                throw new RuntimeException(__d('payrolls', 'Invalid payroll rates.'));
            }
        }
        foreach (array_merge($rates['children'], [$rates['bonus_tax_free_cap'] ?? 0]) as $value) {
            if (!is_numeric($value) || $value < 0) {
                throw new RuntimeException(__d('payrolls', 'Invalid payroll rates.'));
            }
        }
        $last = -1;
        foreach ($rates['tax_brackets'] as $i => $bracket) {
            if (
                !is_array($bracket) || !array_is_list($bracket) || count($bracket) < 2
                || !is_numeric($bracket[0]) || !is_numeric($bracket[1])
                || ($i === 0 && (float)$bracket[0] !== 0.0) || $bracket[0] <= $last
                || $bracket[1] < 0 || $bracket[1] > 100
                || (isset($bracket[2]) && (!is_numeric($bracket[2]) || $bracket[2] < 0))
            ) {
                throw new RuntimeException(__d('payrolls', 'Invalid payroll rates.'));
            }
            $last = $bracket[0];
        }
        foreach ($maps as $key) {
            $expected = self::BLOCKS['2026-01-01'][$key];
            $actual = $rates[$key] ?? [];
            if (array_diff_key($expected, $actual) || array_diff_key($actual, $expected)) {
                throw new RuntimeException(__d('payrolls', 'Invalid payroll rates.'));
            }
            foreach ($actual as $value) {
                if (!is_numeric($value) || !is_finite((float)$value) || $value < 0) {
                    throw new RuntimeException(__d('payrolls', 'Invalid payroll rates.'));
                }
            }
        }

        return $rates;
    }

    /**
     * Monthly allowance for the n-th dependent child (1-based).
     *
     * @param array<string, mixed> $rates Rates.
     * @param int $n Child number.
     * @return float
     */
    public static function childAllowance(array $rates, int $n): float
    {
        $known = $rates['children'];
        if ($n <= count($known)) {
            return (float)$known[$n - 1];
        }

        return round((float)end($known) + ($n - count($known)) * (float)$rates['child_step'], 2);
    }
}
