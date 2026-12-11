<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Expenses\Lib\Payroll;
use RuntimeException;

/**
 * Payroll booking from REK-1 totals.
 */
class PayrollTest extends TestCase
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
     * Example REK-1 totals.
     *
     * @var array<string, float>
     */
    private const AMOUNTS = [
        'gross' => 2000.0,
        'compensations' => 0.0,
        'benefits' => 0.0,
        'reimbursements' => 150.0,
        'employee_contributions' => 462.0,
        'income_tax' => 180.5,
        'other_deductions' => 37.17,
        'employer_pension' => 177.0,
        'employer_contributions' => 165.0,
    ];

    /**
     * Adds the payroll accounts to the fixture chart.
     *
     * @return void
     */
    private function addAccounts(): void
    {
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        foreach (['470', '471', '472', '473', '4740', '4741', '250', '251', '252', '253', '262', '269'] as $code) {
            $Accounts->saveOrFail($Accounts->newEntity(['code' => $code, 'name' => 'Account ' . $code]));
        }
    }

    /**
     * @return void
     */
    public function testLinesAreBalanced(): void
    {
        $this->assertSame(1320.33, Payroll::net(self::AMOUNTS));

        $lines = Payroll::lines(self::AMOUNTS);
        $this->assertEqualsWithDelta(
            array_sum(array_column($lines, 'debit')),
            array_sum(array_column($lines, 'credit')),
            0.001,
        );
        $this->assertCount(11, $lines, '470, 473, 4740, 4741 debit; 253, 251, 252, 269, 262 twice, 250 credit');
        $this->assertSame(['code' => '250', 'debit' => 0.0, 'credit' => 1320.33], end($lines));
    }

    /**
     * @return void
     */
    public function testCreateAndPrefill(): void
    {
        $this->addAccounts();
        $payroll = new Payroll(COMPANY_FIRST, USER_ADMIN);

        $order = $payroll->create(Date::create(2026, 11, 30), 'Plača 11/2026', self::AMOUNTS);
        $this->assertSame('payroll', $order->kind);
        $this->assertSame('draft', $order->status);

        $BookingOrders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $saved = $BookingOrders->get($order->id);
        $saved->status = 'posted';
        $this->assertNotFalse($BookingOrders->save($saved), 'the payroll order balances and can be posted');

        $this->assertEquals(self::AMOUNTS, $payroll->lastAmounts());
    }

    /**
     * @return void
     */
    public function testInvalidAmounts(): void
    {
        $this->addAccounts();
        $this->expectException(RuntimeException::class);
        (new Payroll(COMPANY_FIRST, USER_ADMIN))->create(
            Date::create(2026, 11, 30),
            'Bad',
            ['gross' => 100.0, 'employee_contributions' => 200.0],
        );
    }

    /**
     * @return void
     */
    public function testMissingAccounts(): void
    {
        $this->expectException(RuntimeException::class);
        (new Payroll(COMPANY_FIRST, USER_ADMIN))->create(Date::create(2026, 11, 30), 'No chart', self::AMOUNTS);
    }

    /**
     * @return void
     */
    public function testPage(): void
    {
        $this->addAccounts();
        $Users = TableRegistry::getTableLocator()->get('Users');

        $this->session(['Auth' => $Users->get(USER_COMMON)]);
        $this->get('/expenses/payroll');
        $this->assertResponseCode(403);

        $this->session(['Auth' => $Users->get(USER_ADMIN)]);
        $this->get('/expenses/payroll');
        $this->assertResponseOk();

        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post('/expenses/payroll', ['title' => 'Plača 11/2026', 'date' => '2026-11-30'] + array_map(
            fn($v) => number_format($v, 2, ',', ''),
            self::AMOUNTS,
        ));
        $this->assertRedirectContains('/expenses/booking-orders/view/');
    }
}
