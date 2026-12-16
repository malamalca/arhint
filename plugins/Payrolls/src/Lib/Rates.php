<?php
declare(strict_types=1);

namespace Payrolls\Lib;

use Cake\Core\Configure;
use Cake\I18n\Date;
use RuntimeException;

/**
 * Statutory rates for Slovenian payroll (employment income, vrsta dohodka 1101), by validity date.
 *
 * Every block applies from its date until the next one. Values change by law, so a new block is
 * added here (or in the application configuration under `Payroll.rates`, which is merged over
 * these) instead of changing an old one; past payrolls must keep their rates.
 *
 * Sources for 2026:
 *  - ZPSV and ZDOsk: contribution rates, long-term care (DO) 1% + 1% from 1 July 2025
 *  - ZZVZZ: compulsory health contribution (OZP) 37.17 EUR, 39.36 EUR from 1 March 2026
 *  - ZPIZ-2, art. 145: lowest contribution base 1,436.95 EUR, 1,521.62 EUR from 1 March 2026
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
            // Monthly scale: [lower bound, rate %]; the fixed part is derived.
            'tax_brackets' => [
                [0.0, 16.0],
                [810.12, 26.0],
                [2382.70, 33.0],
                [4765.41, 39.0],
                [6862.19, 50.0],
            ],
            'general_allowance' => 462.66,
            // Increased general allowance: constant - coefficient * gross income, up to the limit.
            'increased_allowance' => ['constant' => 1736.03, 'coefficient' => 1.17259, 'limit' => 1480.52],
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
            // 100 % of the average monthly pay in Slovenia. Not known here; set Payroll.rates.
            'bonus_tax_free_cap' => null,
        ],
        '2026-03-01' => [
            'ozp' => 39.36,
            'min_base' => 1521.62,
        ],
    ];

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
        $override = Configure::read('Payrolls.rates');
        if (is_array($override)) {
            foreach ($override as $from => $values) {
                $blocks[$from] = array_replace($blocks[$from] ?? [], $values);
            }
        }
        ksort($blocks);

        $day = $date->format('Y-m-d');
        $rates = null;
        foreach ($blocks as $from => $values) {
            if ($from > $day) {
                break;
            }
            $rates = array_replace($rates ?? [], $values);
        }
        if ($rates === null) {
            throw new RuntimeException(__d('payrolls', 'No payroll rates are known for {0}.', $date->format('d.m.Y')));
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
