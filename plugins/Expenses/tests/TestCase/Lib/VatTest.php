<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Expenses\Lib\Vat;
use RuntimeException;

/**
 * VAT summary and settlement.
 */
class VatTest extends TestCase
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
        'plugin.Documents.Invoices',
        'plugin.Documents.InvoicesTaxes',
        'plugin.Documents.InvoicesItems',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.DocumentsClients',
    ];

    /**
     * Account ids by code.
     *
     * @var array<string, int>
     */
    private array $ids = [];

    /**
     * Adds VAT accounts and a posted booking order on 2026-11-15 with output VAT 220 and input VAT 50.
     *
     * @return void
     */
    private function bookVat(): void
    {
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        foreach (['2600', '1600', '261', '161', '760', '400'] as $code) {
            $this->ids[$code] = $Accounts->saveOrFail($Accounts->newEntity(['code' => $code, 'name' => 'Account ' . $code]))->id;
        }

        $Orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $order = $Orders->saveOrFail($Orders->newEntity([
            'owner_id' => COMPANY_FIRST,
            'opener_id' => USER_ADMIN,
            'title' => 'November',
            'date_created' => '2026-11-15',
            'status' => 'draft',
        ]));
        $Entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
        $lines = [
            [2, '1220.00', '0.00'],
            [$this->ids['760'], '0.00', '1000.00'],
            [$this->ids['2600'], '0.00', '220.00'],
            [$this->ids['400'], '250.00', '0.00'],
            [$this->ids['1600'], '50.00', '0.00'],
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
     * @return void
     */
    public function testPeriod(): void
    {
        $q = Vat::period(2026, 'Q4');
        $this->assertSame('2026-10-01', $q['from']->format('Y-m-d'));
        $this->assertSame('2026-12-31', $q['to']->format('Y-m-d'));

        $m = Vat::period(2026, '2');
        $this->assertSame('2026-02-28', $m['to']->format('Y-m-d'));

        $this->expectException(RuntimeException::class);
        Vat::period(2026, 'Q5');
    }

    /**
     * @return void
     */
    public function testInvoiceSummary(): void
    {
        // The issued invoice ISU-01 (total 353.80) has its 22 % VAT on the line item only.
        TableRegistry::getTableLocator()->get('Documents.InvoicesItems')
            ->updateAll(['vat_percent' => 22], ['invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6']);

        $summary = (new Vat(COMPANY_FIRST))->invoiceSummary(Date::create(2015, 1, 1), Date::create(2015, 3, 31));
        $this->assertEquals(100, $summary['received']['SI']['22']['base']);
        $this->assertEquals(22, $summary['received']['SI']['22']['vat']);
        $this->assertEquals(290, $summary['issued']['SI']['22']['base']);
        $this->assertEquals(63.8, $summary['issued']['SI']['22']['vat']);
        $this->assertArrayNotHasKey('0', $summary['issued']['SI']);
    }

    /**
     * @return void
     */
    public function testLedgerSummaryAndSettlement(): void
    {
        $this->bookVat();
        $vat = new Vat(COMPANY_FIRST, USER_ADMIN);

        $summary = $vat->ledgerSummary(Date::create(2026, 10, 1), Date::create(2026, 12, 31));
        $this->assertSame(220.0, $summary['output_total']);
        $this->assertSame(50.0, $summary['input_total']);
        $this->assertSame(170.0, $summary['balance']);

        $order = $vat->createSettlement(2026, 'Q4');
        $this->assertSame('vat', $order->kind);
        $this->assertSame('2026-12-31', $order->date_created->format('Y-m-d'));

        $Entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
        $lines = $Entries->find()->where(['booking_order_id' => $order->id])->orderBy(['no'])->all()->toList();
        $this->assertCount(3, $lines);
        $this->assertSame($this->ids['2600'], $lines[0]->account_id);
        $this->assertEquals(220, $lines[0]->debit);
        $this->assertSame($this->ids['1600'], $lines[1]->account_id);
        $this->assertEquals(50, $lines[1]->credit);
        $this->assertSame($this->ids['261'], $lines[2]->account_id);
        $this->assertEquals(170, $lines[2]->credit);

        // The settlement balances and, once posted, does not change the summary.
        $Orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $saved = $Orders->get($order->id);
        $saved->status = 'posted';
        $this->assertNotFalse($Orders->save($saved));
        $this->assertSame(170.0, $vat->ledgerSummary(Date::create(2026, 10, 1), Date::create(2026, 12, 31))['balance']);

        $this->expectException(RuntimeException::class);
        $vat->createSettlement(2026, 'Q4');
    }

    /**
     * @return void
     */
    public function testRecreateDraftAndEmptyPeriod(): void
    {
        $this->bookVat();
        $vat = new Vat(COMPANY_FIRST, USER_ADMIN);
        $first = $vat->createSettlement(2026, '11');
        $second = $vat->createSettlement(2026, '11');
        $this->assertSame($first->id, $second->id);

        $this->expectException(RuntimeException::class);
        $vat->createSettlement(2026, '10');
    }

    /**
     * @return void
     */
    public function testPage(): void
    {
        $this->bookVat();
        $Users = TableRegistry::getTableLocator()->get('Users');

        $this->session(['Auth' => $Users->get(USER_ADMIN)]);
        $this->get('/expenses/vat?year=2026&period=Q4');
        $this->assertResponseOk();
        $this->assertResponseContains('170');

        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->session(['Auth' => $Users->get(USER_COMMON)]);
        $this->post('/expenses/vat/settle', ['year' => 2026, 'period' => 'Q4']);
        $this->assertResponseCode(403);

        $this->session(['Auth' => $Users->get(USER_ADMIN)]);
        $this->post('/expenses/vat/settle', ['year' => 2026, 'period' => 'Q4']);
        $this->assertRedirectContains('/expenses/booking-orders/view/');
    }
}
