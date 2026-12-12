<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Expenses\Lib\FiscalYear;
use Expenses\Lib\Ledger;
use RuntimeException;

/**
 * Ledger lock and opening booking orders.
 *
 * Fixtures: BOOKING_ORDER_1 is a draft on 2026-01-15 (100/100 on account 1),
 * BOOKING_ORDER_2 is posted on 2026-02-01 without entries.
 */
class FiscalYearTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.Accounts',
        'plugin.Expenses.Partners',
        'plugin.Expenses.BookingRules',
        'plugin.Expenses.BookingRuleAccountEntries',
        'plugin.Crm.Contacts',
    ];

    /**
     * @var \Expenses\Model\Table\BookingOrdersTable
     */
    protected $BookingOrders;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        /** @var \Expenses\Model\Table\BookingOrdersTable $orders */
        $orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $this->BookingOrders = $orders;
    }

    /**
     * @return \Expenses\Lib\FiscalYear
     */
    private function fiscalYear(): FiscalYear
    {
        return new FiscalYear(COMPANY_FIRST, USER_ADMIN);
    }

    /**
     * @return void
     */
    public function testLockRefusedWithDrafts(): void
    {
        $this->expectException(RuntimeException::class);
        $this->fiscalYear()->lock(Date::create(2026, 3, 31));
    }

    /**
     * @return void
     */
    public function testLockAndUnlock(): void
    {
        $this->BookingOrders->updateAll(['status' => 'posted'], ['id' => BOOKING_ORDER_1]);
        $this->fiscalYear()->lock(Date::create(2026, 1, 31));

        $this->assertSame('locked', $this->BookingOrders->get(BOOKING_ORDER_1)->status);
        $this->assertSame('posted', $this->BookingOrders->get(BOOKING_ORDER_2)->status, 'after the lock date');

        $inLocked = $this->BookingOrders->newEntity([
            'owner_id' => COMPANY_FIRST,
            'opener_id' => USER_ADMIN,
            'title' => 'Too late',
            'date_created' => '2026-01-20',
            'status' => 'draft',
        ]);
        $this->assertFalse($this->BookingOrders->save($inLocked));
        $this->assertArrayHasKey('periodOpen', $inLocked->getError('date_created'));

        $order2 = $this->BookingOrders->get(BOOKING_ORDER_2);
        $order2->status = 'draft';
        $this->assertNotFalse($this->BookingOrders->save($order2), 'open period stays editable');
        $order2 = $this->BookingOrders->get(BOOKING_ORDER_2);
        $order2->date_created = Date::create(2026, 1, 10);
        $this->assertFalse($this->BookingOrders->save($order2), 'cannot move an order into the locked period');

        $this->fiscalYear()->lock(null);
        $this->assertSame('posted', $this->BookingOrders->get(BOOKING_ORDER_1)->status);
    }

    /**
     * @return void
     */
    public function testOpeningCarriesBalancesAndResult(): void
    {
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        $revenue = $Accounts->saveOrFail($Accounts->newEntity(['code' => '760', 'name' => 'Revenue']));
        $profit = $Accounts->saveOrFail($Accounts->newEntity(['code' => '930', 'name' => 'Profit']));

        $order = $this->BookingOrders->saveOrFail($this->BookingOrders->newEntity([
            'owner_id' => COMPANY_FIRST,
            'opener_id' => USER_ADMIN,
            'title' => 'Sale 2025',
            'date_created' => '2025-06-01',
            'status' => 'draft',
        ]));
        $Entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
        $Entries->saveManyOrFail([
            $Entries->newEntity([
                'booking_order_id' => $order->id, 'account_id' => 2, 'partner_id' => PARTNER_1,
                'no' => 1, 'debit' => '50.00', 'credit' => '0.00',
            ]),
            $Entries->newEntity([
                'booking_order_id' => $order->id, 'account_id' => $revenue->id,
                'no' => 2, 'debit' => '0.00', 'credit' => '50.00',
            ]),
        ]);
        $this->BookingOrders->updateAll(['status' => 'posted'], ['id' => $order->id]);

        $opening = $this->fiscalYear()->createOpening(2026);
        $this->assertSame('draft', $opening->status);
        $this->assertSame('opening', $opening->kind);
        $this->assertSame('2026-01-01', $opening->date_created->format('Y-m-d'));

        $lines = $Entries->find()->where(['booking_order_id' => $opening->id])->orderBy(['no'])->all()->toList();
        $this->assertCount(2, $lines);
        $this->assertSame(2, $lines[0]->account_id);
        $this->assertSame(PARTNER_1, $lines[0]->partner_id);
        $this->assertEquals(50, $lines[0]->debit);
        $this->assertSame($profit->id, $lines[1]->account_id);
        $this->assertEquals(50, $lines[1]->credit);

        // Running again replaces the draft's entries instead of creating another order.
        $again = $this->fiscalYear()->createOpening(2026);
        $this->assertSame($opening->id, $again->id);
        $this->assertSame(2, $Entries->find()->where(['booking_order_id' => $opening->id])->count());

        // A posted opening order is not touched.
        $this->BookingOrders->updateAll(['status' => 'posted'], ['id' => $opening->id]);
        $this->expectException(RuntimeException::class);
        $this->fiscalYear()->createOpening(2026);
    }

    /**
     * Open invoices carry over by document; after the opening they are counted once and the payment
     * of a last year's invoice closes it.
     *
     * @return void
     */
    public function testOpenItemsCarryOverByDocument(): void
    {
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        $revenue = $Accounts->saveOrFail($Accounts->newEntity(['code' => '760', 'name' => 'Revenue']));
        $Accounts->saveOrFail($Accounts->newEntity(['code' => '930', 'name' => 'Profit']));
        $bank = $Accounts->saveOrFail($Accounts->newEntity(['code' => '110', 'name' => 'Bank']));
        $Entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
        $post = function (string $date, array $lines) use ($Entries): string {
            $order = $this->BookingOrders->saveOrFail($this->BookingOrders->newEntity([
                'owner_id' => COMPANY_FIRST, 'opener_id' => USER_ADMIN, 'title' => 'T ' . $date,
                'date_created' => $date, 'status' => 'draft',
            ]));
            foreach ($lines as $i => $line) {
                $Entries->saveOrFail($Entries->newEntity($line + ['booking_order_id' => $order->id, 'no' => $i + 1]));
            }
            $this->BookingOrders->updateAll(['status' => 'posted'], ['id' => $order->id]);

            return (string)$order->id;
        };
        $invoice = fn(string $no, string $amount, string $due) => [
            'account_id' => 2, 'partner_id' => PARTNER_1, 'doc_no' => $no, 'date_due' => $due,
            'debit' => $amount, 'credit' => '0.00',
        ];
        $post('2025-11-10', [
            $invoice('IR-1', '100.00', '2025-11-30'),
            $invoice('IR-2', '40.00', '2025-12-31'),
            ['account_id' => $revenue->id, 'debit' => '0.00', 'credit' => '140.00'],
        ]);

        $opening = $this->fiscalYear()->createOpening(2026);
        $lines = $Entries->find()->where(['booking_order_id' => $opening->id, 'partner_id IS NOT' => null])
            ->orderBy(['no'])->all()->toList();
        $this->assertSame(['IR-1', 'IR-2'], array_map(fn($e) => $e->doc_no, $lines));
        $this->assertSame('2025-12-31', $lines[1]->date_due->format('Y-m-d'));
        $this->BookingOrders->updateAll(['status' => 'posted'], ['id' => $opening->id]);

        $post('2026-01-15', [
            ['account_id' => $bank->id, 'debit' => '100.00', 'credit' => '0.00'],
            ['account_id' => 2, 'partner_id' => PARTNER_1, 'doc_no' => 'IR-1', 'debit' => '0.00', 'credit' => '100.00'],
        ]);

        $groups = (new Ledger(COMPANY_FIRST))->openItems(2, Date::create(2026, 2, 1));
        $this->assertCount(1, $groups);
        $this->assertSame(['IR-2'], array_column($groups[0]['items'], 'doc_no'));
        $this->assertEquals(40.0, $groups[0]['open'], 'counted once, not with last year\'s entries again');

        // Before the opening is posted, last year's entries are counted directly.
        $before = (new Ledger(COMPANY_FIRST))->openItems(2, Date::create(2025, 12, 31));
        $this->assertEquals(140.0, $before[0]['open']);

        // Reports over both years count the receivable once: the opening restates last year.
        $ledger = new Ledger(COMPANY_FIRST);
        $from = Date::create(2025, 1, 1);
        $to = Date::create(2026, 12, 31);
        $card = $ledger->card(2, null, $from, $to);
        $this->assertEqualsWithDelta(
            40.0,
            array_sum(array_map(fn($e) => (float)$e->debit - (float)$e->credit, $card['lines'])),
            0.001,
        );
        $trial = array_column(array_map(fn($r) => [$r['account']->id, $r['debit'] - $r['credit']], $ledger->trialBalance($from, $to)), 1, 0);
        $this->assertEqualsWithDelta(40.0, $trial[2], 0.001);
        $partners = $ledger->partnerBalances(2, $from, $to);
        $this->assertEqualsWithDelta(40.0, $partners[0]['debit'] - $partners[0]['credit'], 0.001);

        // A report of the new year alone starts with the opening.
        $card = $ledger->card(2, null, Date::create(2026, 1, 1), $to);
        $this->assertEqualsWithDelta(
            40.0,
            array_sum(array_map(fn($e) => (float)$e->debit - (float)$e->credit, $card['lines'])),
            0.001,
        );
    }

    /**
     * @return void
     */
    public function testOpeningWithoutEntries(): void
    {
        $this->expectException(RuntimeException::class);
        $this->fiscalYear()->createOpening(2020);
    }

    /**
     * @return void
     */
    public function testPageIsForAdminsOnly(): void
    {
        $Users = TableRegistry::getTableLocator()->get('Users');

        $this->session(['Auth' => $Users->get(USER_COMMON)]);
        $this->get('/expenses/fiscal-year');
        $this->assertResponseCode(403);

        $this->session(['Auth' => $Users->get(USER_ADMIN)]);
        $this->get('/expenses/fiscal-year');
        $this->assertResponseOk();
    }

    /**
     * @return void
     */
    public function testLockActionShowsDraftError(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN)]);
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post('/expenses/fiscal-year/lock', ['locked_until' => '2026-03-31']);
        $this->assertRedirectContains('/expenses/fiscal-year');
        $this->assertFlashMessage(__d(
            'expenses',
            'There are {0} draft booking orders until {1}. Post or delete them first.',
            1,
            '31.03.2026',
        ));
    }
}
