<?php
declare(strict_types=1);

namespace Expenses\Lib;

/**
 * Corporate income tax (DDPO) estimate from the result before tax and the tax return adjustments:
 *
 *   tax base        = result before tax + non-deductible expenses - non-taxable revenues
 *   loss coverage   = min(available tax losses, tax base * loss cap)
 *   reliefs used    = min(reliefs, tax base - loss coverage)
 *   taxable amount  = tax base - loss coverage - reliefs used
 *   tax             = taxable amount * rate
 *   to pay / refund = tax - advances paid
 *
 * The adjustments come from the tax return (DDPO); the rate and the loss cap are parameters
 * because they change with the law. The result is an estimate to check against the return.
 */
class CorporateIncomeTax
{
    /**
     * Default share of the tax base that may be covered by past losses, in percent.
     */
    public const DEFAULT_LOSS_CAP = 63.0;

    /**
     * Input fields.
     *
     * @var array<string>
     */
    public const INPUTS = [
        'non_deductible',
        'non_taxable',
        'losses',
        'reliefs',
        'advances',
        'rate',
        'loss_cap',
    ];

    /**
     * Default tax rate of a year, in percent (22 % for 2024-2028, 19 % otherwise).
     *
     * @param int $year Year.
     * @return float
     */
    public static function defaultRate(int $year): float
    {
        return $year >= 2024 && $year <= 2028 ? 22.0 : 19.0;
    }

    /**
     * Calculates the tax.
     *
     * @param float $result Result before tax (profit positive, loss negative).
     * @param array<string, float|null> $inputs Adjustments; missing ones are 0, rate and loss cap default.
     * @param int $year Year, for the default rate.
     * @return array<string, float>
     */
    public static function calculate(float $result, array $inputs, int $year): array
    {
        $value = fn(string $key, float $default = 0.0): float => isset($inputs[$key])
            ? max(0.0, round((float)$inputs[$key], 2))
            : $default;

        $nonDeductible = $value('non_deductible');
        $nonTaxable = $value('non_taxable');
        $losses = $value('losses');
        $reliefs = $value('reliefs');
        $advances = $value('advances');
        $rate = min(100.0, $value('rate', self::defaultRate($year)));
        $lossCap = min(100.0, $value('loss_cap', self::DEFAULT_LOSS_CAP));

        $base = round($result + $nonDeductible - $nonTaxable, 2);
        $positiveBase = max(0.0, $base);
        $lossUsed = round(min($losses, $positiveBase * $lossCap / 100), 2);
        $reliefsUsed = round(min($reliefs, $positiveBase - $lossUsed), 2);
        $taxable = round($positiveBase - $lossUsed - $reliefsUsed, 2);
        $tax = round($taxable * $rate / 100, 2);

        return [
            'result' => round($result, 2),
            'non_deductible' => $nonDeductible,
            'non_taxable' => $nonTaxable,
            'base' => $base,
            'losses' => $losses,
            'loss_used' => $lossUsed,
            'loss_remaining' => round($losses - $lossUsed + max(0.0, -$base), 2),
            'reliefs' => $reliefs,
            'reliefs_used' => $reliefsUsed,
            'taxable' => $taxable,
            'rate' => $rate,
            'loss_cap' => $lossCap,
            'tax' => $tax,
            'advances' => $advances,
            'balance' => round($tax - $advances, 2),
        ];
    }
}
