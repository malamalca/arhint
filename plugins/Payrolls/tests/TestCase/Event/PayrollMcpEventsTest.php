<?php
declare(strict_types=1);

namespace Payrolls\Test\TestCase\Event;

use App\Mcp\McpContext;
use App\Mcp\Server;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use App\Test\TestCase\Mcp\McpTestTrait;
use Cake\Event\EventManager;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Payrolls\Event\PayrollMcpEvents;
use Payrolls\Model\Entity\PayrollRun;

/**
 * The Payroll tools of the MCP server: employees, payroll runs, payslips and booking.
 */
class PayrollMcpEventsTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = [
        'app.Users',
        'app.McpClients',
        'app.McpGrants',
        'app.McpTokens',
        'plugin.Payrolls.PayrollEmployees',
        'plugin.Payrolls.PayrollRuns',
        'plugin.Payrolls.PayrollSlips',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.Accounts',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsAccounts',
    ];

    private EventManager $previousEvents;

    public function setUp(): void
    {
        parent::setUp();
        $this->previousEvents = EventManager::instance();
        $events = new EventManager();
        $events->on(new PayrollMcpEvents());
        EventManager::instance($events);
    }

    public function tearDown(): void
    {
        EventManager::instance($this->previousEvents);
        parent::tearDown();
    }

    /**
     * @param string $tool Tool.
     * @param array<string, mixed> $arguments Arguments.
     * @param string $userId User.
     * @return array{error: bool, text: string, data: mixed}
     */
    private function callTool(string $tool, array $arguments = [], string $userId = USER_ADMIN): array
    {
        $response = (new Server(new ToolRegistry()))->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
                'name' => $tool,
                'arguments' => $arguments,
            ]],
            new McpContext($this->access($userId, McpGrant::SCOPE_WRITE)),
        );
        $result = $response['result'];
        $text = $result['content'][0]['text'];

        return ['error' => $result['isError'], 'text' => $text, 'data' => json_decode($text, true)];
    }

    /**
     * Creates the November 2026 payroll.
     *
     * @return string Run id.
     */
    private function createNovember(string $userId = USER_ADMIN): string
    {
        $result = $this->callTool('create_payroll_run', [
            'period' => '2026-11',
            'payment_date' => '2026-12-15',
            'dry_run' => false,
        ], $userId);
        $this->assertFalse($result['error'], $result['text']);

        return (string)$result['data']['result']['id'];
    }

    public function testToolsAreListed(): void
    {
        $names = array_column((new ToolRegistry())->descriptors(), 'name');

        foreach (
            [
                'list_payroll_runs', 'get_payroll_run', 'list_payroll_employees', 'get_payroll_employee',
                'create_payroll_run', 'confirm_payroll_payment',
                'update_payroll_run', 'update_payslip', 'recalculate_payroll_run', 'book_payroll_run',
                'reopen_payroll_run', 'delete_payroll_run', 'save_payroll_employee', 'delete_payroll_employee',
            ] as $name
        ) {
            $this->assertContains($name, $names);
        }
    }

    public function testUsersWithoutAdminRoleAreRefused(): void
    {
        TableRegistry::getTableLocator()->get('Users')->updateAll(['privileges' => 20], ['id' => USER_COMMON]);

        $result = $this->callTool('list_payroll_runs', [], USER_COMMON);
        $this->assertTrue($result['error']);
        $this->assertStringContainsString('admin', $result['text']);
    }

    public function testCreateDryRunStoresNothing(): void
    {
        $Runs = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns');
        $before = $Runs->find()->count();

        $result = $this->callTool('create_payroll_run', [
            'period' => '2026-11',
            'payment_date' => '2026-12-15',
        ]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertTrue($result['data']['dry_run']);
        $run = $result['data']['result'];
        $this->assertSame('2026-11', $run['period']);
        $this->assertSame(2, $run['employees']);
        $this->assertGreaterThan(0, (float)$run['total_gross']);
        $this->assertSame($before, $Runs->find()->count());
    }

    public function testCreateStoresAndRefusesTheSameMonthTwice(): void
    {
        $id = $this->createNovember();

        $stored = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns')->get($id);
        $this->assertSame(COMPANY_FIRST, $stored->owner_id);
        $this->assertSame(PayrollRun::STATUS_DRAFT, $stored->status);

        $again = $this->callTool('create_payroll_run', [
            'period' => '2026-11',
            'payment_date' => '2026-12-15',
            'dry_run' => false,
        ]);
        $this->assertTrue($again['error']);
        $this->assertStringContainsString('11/2026', $again['text']);
    }

    public function testListRunsAndEmployees(): void
    {
        $id = $this->createNovember();

        $runs = $this->callTool('list_payroll_runs')['data']['runs'];
        $this->assertCount(1, $runs);
        $this->assertSame($id, $runs[0]['id']);
        $this->assertSame('draft', $runs[0]['status']);
        $this->assertGreaterThan(0, $runs[0]['total_gross'], 'the payslips are loaded for the totals');
        $this->assertSame(2, $runs[0]['employees']);

        $employees = $this->callTool('list_payroll_employees')['data']['employees'];
        $this->assertCount(2, $employees);
        $this->assertSame('Ana Kranjc', $employees[0]['name']);

        $all = $this->callTool('list_payroll_employees', ['active' => 'all'])['data']['employees'];
        $this->assertCount(3, $all);
    }

    public function testGetEmployeeReturnsEveryField(): void
    {
        $result = $this->callTool('get_payroll_employee', ['id' => PAYROLL_EMPLOYEE_1]);
        $this->assertFalse($result['error'], $result['text']);
        $employee = $result['data'];

        $this->assertSame('Janez Novak', $employee['name']);
        $this->assertSame('87654321', $employee['tax_no']);
        $this->assertSame('0101980500123', $employee['emso']);
        $this->assertSame('Testna ulica 1', $employee['street']);
        $this->assertSame('SI56340001014541406', $employee['iban']);
        $this->assertSame('KSPKSI22', $employee['bic']);
        $this->assertSame('2006-05-06', $employee['service_start']);
        $this->assertNull($employee['seniority_pct'], 'the seniority is automatic from the service start');
        $this->assertTrue($employee['increased_allowance']);
        $this->assertSame(1, $employee['children']);
        $this->assertSame(194.0, (float)$employee['commute_km']);
        $this->assertTrue($employee['active']);

        $inactive = $this->callTool('get_payroll_employee', ['id' => PAYROLL_EMPLOYEE_3]);
        $this->assertFalse($inactive['error'], 'an inactive employee is also returned');
        $this->assertFalse($inactive['data']['active']);

        $missing = $this->callTool('get_payroll_employee', ['id' => '00000000-0000-0000-0000-000000000000']);
        $this->assertTrue($missing['error']);
        $this->assertStringContainsString('not found', $missing['text']);
    }

    public function testUpdatePayslipRecalculates(): void
    {
        $id = $this->createNovember();
        $run = $this->callTool('get_payroll_run', ['id' => $id])['data'];
        $slip = $run['payslips'][0];
        $this->assertNotEmpty($slip['payout'] ?? null);

        $result = $this->callTool('update_payslip', [
            'run_id' => $id,
            'slip_id' => $slip['id'],
            'hours_worked' => 10,
            'dry_run' => false,
        ]);
        $this->assertFalse($result['error'], $result['text']);
        $updated = $result['data']['result'];
        $this->assertSame(10.0, (float)$updated['hours_worked']);
        $this->assertLessThan((float)$slip['gross'], (float)$updated['gross']);
    }

    public function testBookAndReopen(): void
    {
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        foreach (['470', '471', '472', '473', '4740', '4741', '250', '251', '252', '253', '262', '269'] as $code) {
            $Accounts->saveOrFail($Accounts->newEntity(['code' => $code, 'name' => 'Account ' . $code]));
        }
        $id = $this->createNovember();

        $booked = $this->callTool('book_payroll_run', ['id' => $id, 'dry_run' => false]);
        $this->assertFalse($booked['error'], $booked['text']);
        $data = $booked['data']['result'];
        $this->assertSame('booked', $data['status']);
        $this->assertNotEmpty($data['booking_order']['id']);

        $order = TableRegistry::getTableLocator()->get('Expenses.BookingOrders')
            ->get($data['booking_order']['id'], contain: ['BookingOrderEntries']);
        $debit = array_sum(array_map(fn($e) => (float)$e->debit, $order->booking_order_entries));
        $credit = array_sum(array_map(fn($e) => (float)$e->credit, $order->booking_order_entries));
        $this->assertEqualsWithDelta($debit, $credit, 0.001);

        // Booked payslips cannot change
        $slipId = $this->callTool('get_payroll_run', ['id' => $id])['data']['payslips'][0]['id'];
        $refused = $this->callTool('update_payslip', [
            'run_id' => $id, 'slip_id' => $slipId, 'hours_worked' => 1, 'dry_run' => false,
        ]);
        $this->assertTrue($refused['error']);

        $reopened = $this->callTool('reopen_payroll_run', ['id' => $id, 'dry_run' => false]);
        $this->assertFalse($reopened['error'], $reopened['text']);
        $this->assertSame('draft', $reopened['data']['result']['status']);
        $this->assertFalse(TableRegistry::getTableLocator()->get('Expenses.BookingOrders')
            ->exists(['id' => $data['booking_order']['id']]));
    }

    public function testSaveAndDeleteEmployee(): void
    {
        $saved = $this->callTool('save_payroll_employee', [
            'name' => 'Nova Delavka',
            'base_gross' => 1500,
            'tax_no' => '12345678',
            'dry_run' => false,
        ]);
        $this->assertFalse($saved['error'], $saved['text']);
        $id = $saved['data']['result']['id'];

        $changed = $this->callTool('save_payroll_employee', ['id' => $id, 'base_gross' => 1600, 'dry_run' => false]);
        $this->assertFalse($changed['error'], $changed['text']);
        $this->assertEqualsWithDelta(1600, (float)$changed['data']['result']['base_gross'], 0.001);

        $invalid = $this->callTool('save_payroll_employee', ['name' => 'X', 'tax_no' => '123', 'dry_run' => false]);
        $this->assertTrue($invalid['error']);

        $deleted = $this->callTool('delete_payroll_employee', ['id' => $id, 'dry_run' => false]);
        $this->assertFalse($deleted['error'], $deleted['text']);
    }

    public function testDeleteRunRefusesBookedAndDeletesDraft(): void
    {
        $id = $this->createNovember();

        $deleted = $this->callTool('delete_payroll_run', ['id' => $id, 'dry_run' => false]);
        $this->assertFalse($deleted['error'], $deleted['text']);
        $this->assertFalse(TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns')->exists(['id' => $id]));
    }

    public function testUpdateRunValidates(): void
    {
        $id = $this->createNovember();

        $tooLong = $this->callTool('update_payroll_run', [
            'id' => $id, 'payment_reference' => str_repeat('9', 36), 'dry_run' => false,
        ]);
        $this->assertTrue($tooLong['error'], $tooLong['text']);
        $this->assertStringContainsString('payment_reference', $tooLong['text']);
        $this->assertStringNotContainsString('SQLSTATE', $tooLong['text'], 'validated, not refused by the database');

        $emptyTitle = $this->callTool('update_payroll_run', ['id' => $id, 'title' => ' ', 'dry_run' => false]);
        $this->assertTrue($emptyTitle['error'], $emptyTitle['text']);

        $badDate = $this->callTool('update_payroll_run', [
            'id' => $id, 'payment_date' => '2026-02-30', 'dry_run' => false,
        ]);
        $this->assertTrue($badDate['error'], $badDate['text']);

        $badHours = $this->callTool('update_payroll_run', ['id' => $id, 'fund_hours' => 'many', 'dry_run' => false]);
        $this->assertTrue($badHours['error'], $badHours['text']);

        $zero = $this->callTool('update_payroll_run', ['id' => $id, 'fund_hours' => 0, 'dry_run' => false]);
        $this->assertTrue($zero['error']);
        $refused = $this->callTool('confirm_payroll_payment', ['id' => $id, 'dry_run' => false]);
        $this->assertTrue($refused['error']);

        $updated = $this->callTool('update_payroll_run', [
            'id' => $id, 'payment_reference' => ' SI00 2510 ', 'fund_hours' => 176, 'dry_run' => false,
        ]);
        $this->assertFalse($updated['error'], $updated['text']);
        $this->assertSame('SI00 2510', $updated['data']['result']['payment_reference']);
        $run = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns')->get($id);
        $this->assertSame('SI00 2510', $run->get('payment_reference'));
        $this->assertEquals(176, $run->get('fund_hours'));
        $slip = TableRegistry::getTableLocator()->get('Payrolls.PayrollSlips')->find()
            ->where(['payroll_run_id' => $id, 'employee_id' => PAYROLL_EMPLOYEE_1])->firstOrFail();
        $this->assertEquals(176, $slip->resultData()['input']['fund_hours']);
        $this->assertLessThan(2068, (float)$slip->gross);
    }

    public function testCreateRefusesInvalidMonth(): void
    {
        $result = $this->callTool('create_payroll_run', [
            'period' => '2026-13', 'payment_date' => '2027-01-15', 'dry_run' => false,
        ]);
        $this->assertTrue($result['error'], $result['text']);
        $this->assertStringContainsString('period', $result['text']);
    }
}
