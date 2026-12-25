<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Lib;

use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Documents\Lib\TravelSettlement;
use Documents\Model\Entity\TravelOrder;
use Documents\Model\Entity\TravelOrdersExpense;
use Documents\Model\Entity\TravelOrdersMileage;
use PHPUnit\Framework\TestCase;

class TravelSettlementTest extends TestCase
{
    public function testDailyThresholdsAndBreakfast(): void
    {
        $this->assertSame(0.0, TravelSettlement::allowance(21600, 'Slovenija', false));
        $this->assertSame(9.69, TravelSettlement::allowance(28800, 'Slovenija', false));
        $this->assertSame(13.88, TravelSettlement::allowance(43200, 'Slovenija', false));
        $this->assertSame(27.81, TravelSettlement::allowance(43201, 'Slovenija', false));
        $this->assertSame(11.8, TravelSettlement::allowance(43200, 'Slovenija', true));
        $this->assertSame(25.03, TravelSettlement::allowance(43201, 'Slovenija', true));
        $this->assertSame(12.0, TravelSettlement::allowance(28800, 'Hrvaška', false));
        $this->assertSame(49.5, TravelSettlement::allowance(50400, 'Avstrija', false));
        $this->assertSame(66.0, TravelSettlement::allowance(50401, 'Avstrija', false));
        $this->assertNull(TravelSettlement::allowance(86400, 'ZDA', false));
        $this->assertSame(64.8, TravelSettlement::allowance(86400, 'ZDA', false, 0.9));
    }

    public function testMixedCostsAndZeroApproval(): void
    {
        $start = new DateTime('2026-03-10 08:00');
        $end = new DateTime('2026-03-10 20:30');
        $expense = new TravelOrdersExpense([
            'price' => 100, 'quantity' => 1, 'currency' => 'USD', 'category' => 'lodging',
        ]);
        $order = new TravelOrder([
            'transport' => 'private', 'departure' => $start, 'arrival' => $end,
            'travel_orders_expenses' => [$expense],
            'travel_orders_mileages' => [new TravelOrdersMileage([
                'start_time' => $start, 'end_time' => $end, 'road_description' => 'A - B',
                'distance_km' => 100, 'price_per_km' => 0.5,
            ])],
        ]);
        $this->assertNull(TravelSettlement::amount($expense));
        $expense->exchange_rate = '0.91';
        $expense->rate_date = new Date('2026-03-10');
        $expense->rate_source = 'ECB';
        $this->assertNotEmpty(TravelSettlement::review($order)['errors']);
        $expense->evidence = 'Hotel / 123';
        $result = TravelSettlement::review($order);
        $this->assertSame([], $result['errors']);
        $this->assertEquals(141, $result['total']);
        $this->assertEquals(7, $result['taxable']);
        $expense->approved_total = 0;
        $this->assertNotEmpty(TravelSettlement::review($order)['errors']);
        $expense->approved_by_id = 'reviewer';
        $this->assertEquals(50, TravelSettlement::review($order)['total']);
        $order->transport = 'company';
        $this->assertNotEmpty(TravelSettlement::review($order)['errors']);
    }

    public function testRejectDuplicateAllowancePeriod(): void
    {
        $start = new DateTime('2026-02-02 07:00');
        $daily = new TravelOrdersExpense([
            'category' => 'daily', 'currency' => 'EUR', 'destination' => 'Slovenija',
            'start_time' => $start, 'price' => 30, 'quantity' => 1,
        ]);
        $order = new TravelOrder([
            'departure' => $start, 'arrival' => $start->addHours(32), 'travel_orders_expenses' => [$daily],
        ]);
        $this->assertSame(2.19, TravelSettlement::review($order)['taxable']);
        $suggestion = TravelSettlement::nextAllowance($order);
        $this->assertSame('2026-02-03T07:00', $suggestion['start']);
        $this->assertSame('2026-02-03T15:00', $suggestion['end']);
        $this->assertSame(9.69, $suggestion['prices']['Slovenija']['amount']);
        $this->assertSame('USD', $suggestion['prices']['ZDA']['currency']);
        $next = clone $daily;
        $order->travel_orders_expenses = [$daily, $next];
        $this->assertNotEmpty(TravelSettlement::review($order)['errors']);
        $next->start_time = $start->addHours(24);
        $this->assertSame([], TravelSettlement::review($order)['errors']);
        $this->assertNull(TravelSettlement::nextAllowance($order));
        $this->assertSame(22.5, TravelSettlement::review($order)['taxable']);
        $next->end_time = $next->start_time->subHours(1);
        $this->assertNotEmpty(TravelSettlement::review($order)['errors']);
        $next->end_time = $order->arrival;
        $this->assertSame([], TravelSettlement::review($order)['errors']);
    }
}
