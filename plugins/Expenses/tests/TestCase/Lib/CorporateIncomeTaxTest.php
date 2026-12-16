<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\TestSuite\TestCase;
use Expenses\Lib\CorporateIncomeTax;

/**
 * Corporate income tax (DDPO) estimate.
 */
class CorporateIncomeTaxTest extends TestCase
{
    /**
     * Profit with adjustments, reliefs and advances.
     *
     * @return void
     */
    public function testProfit(): void
    {
        $t = CorporateIncomeTax::calculate(50000.0, [
            'non_deductible' => 2000.0,
            'reliefs' => 4000.0,
            'advances' => 6000.0,
        ], 2026);

        $this->assertSame(52000.0, $t['base']);
        $this->assertSame(4000.0, $t['reliefs_used']);
        $this->assertSame(48000.0, $t['taxable']);
        $this->assertSame(22.0, $t['rate']);
        $this->assertSame(10560.0, $t['tax']);
        $this->assertSame(4560.0, $t['balance']);
    }

    /**
     * Past losses are limited by the loss cap, reliefs by the rest of the base.
     *
     * @return void
     */
    public function testLossCapAndReliefLimit(): void
    {
        $t = CorporateIncomeTax::calculate(10000.0, [
            'non_deductible' => 1000.0,
            'non_taxable' => 500.0,
            'losses' => 8000.0,
            'reliefs' => 5000.0,
        ], 2026);

        $this->assertSame(10500.0, $t['base']);
        $this->assertSame(6615.0, $t['loss_used']);
        $this->assertSame(3885.0, $t['reliefs_used']);
        $this->assertSame(0.0, $t['taxable']);
        $this->assertSame(0.0, $t['tax']);
        $this->assertSame(1385.0, $t['loss_remaining']);
    }

    /**
     * A negative tax base gives no tax and adds to the losses carried forward.
     *
     * @return void
     */
    public function testLoss(): void
    {
        $t = CorporateIncomeTax::calculate(-3000.0, [
            'non_deductible' => 1000.0,
            'losses' => 500.0,
            'advances' => 300.0,
        ], 2026);

        $this->assertSame(-2000.0, $t['base']);
        $this->assertSame(0.0, $t['loss_used']);
        $this->assertSame(0.0, $t['tax']);
        $this->assertSame(2500.0, $t['loss_remaining']);
        $this->assertSame(-300.0, $t['balance']);
    }

    /**
     * Default rate by year; an entered rate and loss cap win.
     *
     * @return void
     */
    public function testRates(): void
    {
        $this->assertSame(19.0, CorporateIncomeTax::defaultRate(2023));
        $this->assertSame(22.0, CorporateIncomeTax::defaultRate(2028));
        $this->assertSame(19.0, CorporateIncomeTax::defaultRate(2029));

        $this->assertSame(1900.0, CorporateIncomeTax::calculate(10000.0, [], 2023)['tax']);

        $t = CorporateIncomeTax::calculate(10000.0, ['rate' => 20.0, 'losses' => 9000.0, 'loss_cap' => 50.0], 2026);
        $this->assertSame(5000.0, $t['loss_used']);
        $this->assertSame(1000.0, $t['tax']);
    }
}
