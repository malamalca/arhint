<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Expenses\Lib\FiscalYear;
use Expenses\Lib\YearEndClosing;
use RuntimeException;

/**
 * Year-end closing booking order.
 */
class YearEndClosingTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Expenses.Accounts',
        'plugin.Expenses.Partners',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.BookingRules',
        'plugin.Expenses.BookingRuleAccountEntries',
        'plugin.Crm.Contacts',
    ];

    /**
     * Account ids by code.
     *
     * @var array<string, int>
     */
    private array $ids = [];

    /**
     * Chart and a posted 2025 order: revenue 1000, costs 300 (result before tax 700).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        foreach (['410', '760', '800', '810', '263', '890', '935', '936', '930', '931'] as $code) {
            $this->ids[$code] = $Accounts->saveOrFail($Accounts->newEntity(['code' => $code, 'name' => 'Account ' . $code]))->id;
        }

        $Orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $order = $Orders->saveOrFail($Orders->newEntity([
            'owner_id' => COMPANY_FIRST,
            'opener_id' => USER_ADMIN,
            'title' => '2025',
            'date_created' => '2025-06-30',
            'status' => 'draft',
        ]));
        $Entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
        $lines = [
            [2, '1000.00', '0.00'],
            [$this->ids['760'], '0.00', '1000.00'],
            [$this->ids['410'], '300.00', '0.00'],
            [2, '0.00', '300.00'],
        ];
        foreach ($lines as $i => [$account, $debit, $credit]) {
            $Entries->saveOrFail($Entries->newEntity([
                'booking_order_id' => $order->id, 'account_id' => $account, 'no' => $i + 1,
                'debit' => $debit, 'credit' => $credit,
            ]));
        }
        $Orders->updateAll(['status' => 'posted'], ['id' => $order->id]);
    }

    /**
     * Debit minus credit per account code in a booking order.
     *
     * @param string $orderId Order id.
     * @return array<string, float>
     */
    private function saldos(string $orderId): array
    {
        $codes = array_flip($this->ids) + [2 => '100'];
        $result = [];
        $entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries')
            ->find()->where(['booking_order_id' => $orderId])->all();
        foreach ($entries as $entry) {
            $code = $codes[$entry->account_id];
            $result[$code] = round(($result[$code] ?? 0) + (float)$entry->debit - (float)$entry->credit, 2);
        }

        return $result;
    }

    /**
     * @return void
     */
    public function testClosingWithProfit(): void
    {
        $closing = new YearEndClosing(COMPANY_FIRST, USER_ADMIN);
        $this->assertSame(['expenses' => 300.0, 'revenues' => 1000.0, 'result' => 700.0], $closing->preview(2025));

        $order = $closing->create(2025, 133.0);
        $this->assertSame('closing', $order->kind);
        $this->assertSame('2025-12-31', $order->date_created->format('Y-m-d'));

        $saldos = $this->saldos($order->id);
        $this->assertSame(1000.0, $saldos['760']);
        $this->assertSame(-300.0, $saldos['410']);
        $this->assertSame(0.0, $saldos['800']);
        $this->assertSame(0.0, $saldos['810']);
        $this->assertSame(0.0, $saldos['890']);
        $this->assertSame(-133.0, $saldos['263']);
        $this->assertSame(-567.0, $saldos['935']);

        // Posting succeeds, so the order balances; the preview then ignores the closing order.
        $Orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $saved = $Orders->get($order->id);
        $saved->status = 'posted';
        $this->assertNotFalse($Orders->save($saved));
        $this->assertSame(700.0, $closing->preview(2025)['result']);

        // The opening of the next year carries the net profit on 935 without a 930/931 line.
        $lines = (new FiscalYear(COMPANY_FIRST, USER_ADMIN))->openingLines(2026);
        $accounts = array_column($lines, 'account_id');
        $this->assertContains($this->ids['935'], $accounts);
        $this->assertContains($this->ids['263'], $accounts);
        $this->assertNotContains($this->ids['930'], $accounts);
        $this->assertNotContains($this->ids['931'], $accounts);

        $this->expectException(RuntimeException::class);
        $closing->create(2025, 133.0);
    }

    /**
     * @return void
     */
    public function testClosingWithLossAndRecreate(): void
    {
        $closing = new YearEndClosing(COMPANY_FIRST, USER_ADMIN);
        $first = $closing->create(2025, 800.0);
        $this->assertSame(100.0, $this->saldos($first->id)['936'], 'tax above the result gives a net loss');

        $second = $closing->create(2025, 0.0);
        $this->assertSame($first->id, $second->id);
        $saldos = $this->saldos($second->id);
        $this->assertSame(-700.0, $saldos['935']);
        $this->assertArrayNotHasKey('263', $saldos);
    }

    /**
     * @return void
     */
    public function testDraftsBlockClosing(): void
    {
        $this->expectException(RuntimeException::class);
        (new YearEndClosing(COMPANY_FIRST, USER_ADMIN))->create(2026, 0.0);
    }

    /**
     * @return void
     */
    public function testPage(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN)]);
        $this->get('/expenses/fiscal-year?closing_year=2025');
        $this->assertResponseOk();
        $this->assertResponseContains('700');

        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post('/expenses/fiscal-year/closing', ['year' => 2025, 'tax' => '133,00']);
        $this->assertRedirectContains('/expenses/booking-orders/view/');
    }
}
