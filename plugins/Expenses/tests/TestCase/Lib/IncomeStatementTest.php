<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Expenses\Lib\IncomeStatement;
use Expenses\Lib\YearEndClosing;

/**
 * Income statement with AOP items.
 */
class IncomeStatementTest extends TestCase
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
        'plugin.Crm.ContactsAddresses',
    ];

    /**
     * Posts one 2025 order: revenue 1000 (760), other income 5 (789), costs: energy 20 (403),
     * transport 10 (411), rent 30 (413), other services 40 (419), pay 300 (470), pension 27 (4740),
     * other contributions 20 (4741), meals 50 (473), depreciation 15 (432), other expense 1 (750),
     * tax 50 (810); cash on account 2.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        $amounts = [
            '760' => -1000, '789' => -5, '403' => 20, '411' => 10, '413' => 30, '419' => 40,
            '470' => 300, '4740' => 27, '4741' => 20, '473' => 50, '432' => 15, '750' => 1, '810' => 50,
            '599' => 7,
        ];
        $Orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $order = $Orders->saveOrFail($Orders->newEntity([
            'owner_id' => COMPANY_FIRST,
            'opener_id' => USER_ADMIN,
            'title' => '2025',
            'date_created' => '2025-06-30',
            'status' => 'draft',
        ]));
        $Entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
        $no = 0;
        foreach ($amounts as $code => $amount) {
            $account = $Accounts->saveOrFail($Accounts->newEntity(['code' => (string)$code, 'name' => 'Account ' . $code]));
            $Entries->saveOrFail($Entries->newEntity([
                'booking_order_id' => $order->id, 'account_id' => $account->id, 'no' => ++$no,
                'debit' => $amount > 0 ? $amount : 0, 'credit' => $amount < 0 ? -$amount : 0,
            ]));
        }
        $Entries->saveOrFail($Entries->newEntity([
            'booking_order_id' => $order->id, 'account_id' => 2, 'no' => ++$no,
            'debit' => max(0, -array_sum($amounts)), 'credit' => max(0, array_sum($amounts)),
        ]));
        $Orders->updateAll(['status' => 'posted'], ['id' => $order->id]);
    }

    /**
     * @return void
     */
    public function testAopItems(): void
    {
        $statement = (new IncomeStatement(COMPANY_FIRST))->build(Date::create(2025, 1, 1), Date::create(2025, 12, 31));
        $aop = array_map(fn($item) => $item['amount'], $statement['items']);

        $this->assertSame(1000.0, $aop[110]);
        $this->assertSame(1000.0, $aop[112]);
        $this->assertSame(1000.0, $aop[126]);
        $this->assertSame(20.0, $aop[132]);
        $this->assertSame(10.0, $aop[135]);
        $this->assertSame(30.0, $aop[136]);
        $this->assertSame(40.0, $aop[138]);
        $this->assertSame(80.0, $aop[134]);
        $this->assertSame(300.0, $aop[140]);
        $this->assertSame(27.0, $aop[141]);
        $this->assertSame(20.0, $aop[142]);
        $this->assertSame(50.0, $aop[143]);
        $this->assertSame(397.0, $aop[139]);
        $this->assertSame(15.0, $aop[145]);
        $this->assertSame(512.0, $aop[127]);
        $this->assertSame(488.0, $aop[151]);
        $this->assertSame(0.0, $aop[152]);
        $this->assertSame(5.0, $aop[180]);
        $this->assertSame(1.0, $aop[181]);
        $this->assertSame(492.0, $aop[182]);
        $this->assertSame(50.0, $aop[184]);
        $this->assertSame(442.0, $aop[186]);
        $this->assertSame(['599' => 7.0], $statement['unmapped']);
    }

    /**
     * @return void
     */
    public function testSameAfterYearEndClosing(): void
    {
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        foreach (['800', '890', '935', '936', '263'] as $code) {
            $Accounts->saveOrFail($Accounts->newEntity(['code' => $code, 'name' => 'Account ' . $code]));
        }
        $order = (new YearEndClosing(COMPANY_FIRST, USER_ADMIN))->create(2025, 0.0);
        $Orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $Orders->updateAll(['status' => 'posted'], ['id' => $order->id]);

        $statement = (new IncomeStatement(COMPANY_FIRST))->build(Date::create(2025, 1, 1), Date::create(2025, 12, 31));
        $this->assertSame(442.0, $statement['items'][186]['amount']);
    }

    /**
     * @return void
     */
    public function testPage(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(USER_COMMON)]);
        $this->get('/expenses/ledger/income-statement?from=2025-01-01&to=2025-12-31');
        $this->assertResponseOk();
        $this->assertResponseContains('186');
        $this->assertResponseContains('442,00');
    }
}
