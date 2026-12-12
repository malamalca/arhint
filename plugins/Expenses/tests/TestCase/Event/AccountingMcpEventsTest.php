<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Event;

use App\Mcp\McpContext;
use App\Mcp\Server;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use App\Test\TestCase\Mcp\McpTestTrait;
use Cake\Event\EventManager;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Expenses\Event\AccountingMcpEvents;

/**
 * The bookkeeping tools of the MCP server.
 */
class AccountingMcpEventsTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = [
        'app.Users',
        'app.McpClients',
        'app.McpGrants',
        'app.McpTokens',
        'plugin.Expenses.Accounts',
        'plugin.Expenses.Partners',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.BankStatements',
        'plugin.Expenses.BankStatementEntries',
        'plugin.Expenses.BookingRules',
        'plugin.Expenses.BookingRuleAccountEntries',
        'plugin.Expenses.FixedAssets',
        'plugin.Crm.Contacts',
        'plugin.Documents.Invoices',
        'plugin.Documents.InvoicesTaxes',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.DocumentsClients',
    ];

    private EventManager $previousEvents;

    public function setUp(): void
    {
        parent::setUp();
        $this->previousEvents = EventManager::instance();
        $events = new EventManager();
        $events->on(new AccountingMcpEvents());
        EventManager::instance($events);

        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        foreach (['110', '120', '220', '760', '410', '470', '4740', '4741', '473', '250', '251', '252', '253', '262', '269'] as $code) {
            $Accounts->saveOrFail($Accounts->newEntity(['code' => $code, 'name' => 'Account ' . $code]));
        }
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

        $data = json_decode($text, true);
        // Writing tools wrap their output in "result"; errors are plain text.
        if (is_array($data) && array_key_exists('result', $data) && array_key_exists('dry_run', $data)) {
            $data = $data['result'];
        }

        return ['error' => $result['isError'], 'text' => $text, 'data' => $data];
    }

    /**
     * @return void
     */
    public function testChartAndBookingOrderFlow(): void
    {
        $chart = $this->callTool('list_accounts', ['search' => '47']);
        $this->assertFalse($chart['error'], $chart['text']);
        $this->assertSame(['470', '4740', '4741', '473'], array_column($chart['data']['accounts'], 'code'));

        $args = [
            'title' => 'Prodaja',
            'date' => '2025-03-10',
            'entries' => [
                ['account' => '100', 'debit' => 500],
                ['account' => '760', 'credit' => 500, 'description' => 'Storitev'],
            ],
        ];
        $dry = $this->callTool('create_booking_order', $args);
        $this->assertFalse($dry['error'], $dry['text']);
        $Orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $this->assertSame(0, $Orders->find()->where(['title' => 'Prodaja'])->count(), 'dry run is rolled back');

        $created = $this->callTool('create_booking_order', $args + ['dry_run' => false]);
        $this->assertFalse($created['error'], $created['text']);
        $this->assertSame('draft', $created['data']['status']);
        $this->assertTrue($created['data']['balanced']);
        $this->assertNull($created['data']['no'], 'drafts get a number when posted');

        $posted = $this->callTool('post_booking_order', ['id' => $created['data']['id'], 'dry_run' => false]);
        $this->assertFalse($posted['error'], $posted['text']);
        $this->assertSame('posted', $posted['data']['status']);
        $this->assertSame('2025-0001', $posted['data']['no']);

        $deleted = $this->callTool('delete_booking_order', ['id' => $created['data']['id'], 'dry_run' => false]);
        $this->assertTrue($deleted['error'], 'posted orders cannot be deleted');

        $card = $this->callTool('get_account_card', ['account' => '760', 'from' => '2025-01-01', 'to' => '2025-12-31']);
        $this->assertSame(-500, (int)$card['data']['closing_balance']);

        $trial = $this->callTool('get_trial_balance', ['from' => '2025-01-01', 'to' => '2025-12-31', 'max_level' => 0]);
        $this->assertEquals(500, $trial['data']['total_debit']);
        $this->assertEquals(500, $trial['data']['total_credit']);

        $statement = $this->callTool('get_income_statement', ['from' => '2025-01-01', 'to' => '2025-12-31']);
        $items = array_column($statement['data']['items'], 'amount', 'aop');
        $this->assertEquals(500, $items[112]);
        $this->assertEquals(500, $items[186]);
    }

    /**
     * @return void
     */
    public function testUnbalancedAndUnknownAccount(): void
    {
        $unknown = $this->callTool('create_booking_order', [
            'title' => 'X', 'date' => '2025-03-10', 'dry_run' => false,
            'entries' => [['account' => '999', 'debit' => 1], ['account' => '760', 'credit' => 1]],
        ]);
        $this->assertTrue($unknown['error']);
        $this->assertStringContainsString('999', $unknown['text']);

        $created = $this->callTool('create_booking_order', [
            'title' => 'Neuravnotežena', 'date' => '2025-03-10', 'dry_run' => false,
            'entries' => [['account' => '100', 'debit' => 10], ['account' => '760', 'credit' => 9]],
        ]);
        $this->assertFalse($created['data']['balanced']);
        $posted = $this->callTool('post_booking_order', ['id' => $created['data']['id'], 'dry_run' => false]);
        $this->assertTrue($posted['error']);
    }

    /**
     * @return void
     */
    public function testPayrollAndAdminOnly(): void
    {
        $payroll = [
            'title' => 'Plača 11/2026', 'date' => '2026-11-30', 'dry_run' => false,
            'gross' => 2068, 'reimbursements' => 696.36, 'employee_contributions' => 517.07,
            'income_tax' => 137.03, 'employer_pension' => 183.02, 'employer_contributions' => 170.61,
        ];
        $common = $this->callTool('book_payroll', $payroll, USER_COMMON);
        $this->assertTrue($common['error']);

        $booked = $this->callTool('book_payroll', $payroll);
        $this->assertFalse($booked['error'], $booked['text']);
        $this->assertSame('payroll', $booked['data']['kind']);
        $this->assertTrue($booked['data']['balanced']);
        $net = array_values(array_filter($booked['data']['entries'], fn($e) => $e['account'] === '250'));
        $this->assertEquals(1413.90, $net[0]['credit']);

        $lock = $this->callTool('set_ledger_lock', ['until' => '2026-12-31', 'dry_run' => false]);
        $this->assertTrue($lock['error']);
        $this->assertStringContainsString('2026', $lock['text']);
    }

    /**
     * @return void
     */
    public function testInvoiceProposal(): void
    {
        $proposal = $this->callTool('propose_invoice_booking', ['invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5']);
        $this->assertFalse($proposal['error'], $proposal['text']);
        $this->assertSame('received', $proposal['data']['invoice']['direction']);
        $this->assertNull($proposal['data']['lines'][0]['account'], 'the cost account is left to choose');
        $this->assertNull($proposal['data']['already_booked_in']);
    }

    /**
     * An invoice booked with a document is open until the payment with the same document closes it.
     *
     * @return void
     */
    public function testOpenItemsAndBankPayment(): void
    {
        $invoice = $this->callTool('create_booking_order', [
            'title' => 'Prejeti račun R-15', 'date' => '2026-01-05', 'dry_run' => false,
            'entries' => [
                ['account' => '410', 'debit' => 106.43],
                ['account' => '220', 'credit' => 106.43, 'partner_id' => PARTNER_1, 'doc_no' => 'R-15',
                    'date_due' => '2026-01-10'],
            ],
        ]);
        $this->assertFalse($invoice['error'], $invoice['text']);
        $this->callTool('post_booking_order', ['id' => $invoice['data']['id'], 'dry_run' => false]);

        $open = $this->callTool('get_open_items', ['account' => '220', 'until' => '2026-02-01']);
        $this->assertFalse($open['error'], $open['text']);
        $this->assertCount(1, $open['data']['groups']);
        $item = $open['data']['groups'][0]['items'][0];
        $this->assertSame('R-15', $item['doc_no']);
        $this->assertEquals(-106.43, $item['open']);
        $this->assertSame(22, $item['days_overdue']);
        $this->assertSame('2026-0001', $item['booking_order']);
        $this->assertSame('2026-01-05', $item['date']);

        $paid = $this->callTool('book_bank_transaction', [
            'transaction_id' => BANK_STATEMENT_ENTRY_1, 'partner_id' => PARTNER_1, 'dry_run' => false,
        ]);
        $this->assertFalse($paid['error'], $paid['text']);
        $this->assertSame('R-15', $paid['data']['matched']['doc_no'], 'matched by the amount');
        $this->assertSame('2026-03-13', $paid['data']['date']);
        $this->assertTrue($paid['data']['balanced']);
        $counter = array_values(array_filter($paid['data']['entries'], fn($e) => $e['account'] === '220'));
        $this->assertEquals(106.43, $counter[0]['debit']);

        $again = $this->callTool('book_bank_transaction', ['transaction_id' => BANK_STATEMENT_ENTRY_1]);
        $this->assertTrue($again['error'], 'a transaction is booked once');

        $this->callTool('post_booking_order', ['id' => $paid['data']['id'], 'dry_run' => false]);
        $open = $this->callTool('get_open_items', ['account' => '220', 'until' => '2026-03-31']);
        $this->assertSame([], $open['data']['groups']);
    }

    /**
     * A booking order made by hand links its entries to bank transactions and the order to the statement;
     * a transaction is booked once.
     *
     * @return void
     */
    public function testCreateOrderLinksBankTransactions(): void
    {
        $args = [
            'title' => 'Izpisek 1', 'date' => '2026-03-13', 'dry_run' => false,
            'bank_statement_id' => BANK_STATEMENT_1,
            'entries' => [
                ['account' => '252', 'debit' => 106.43, 'transaction_id' => BANK_STATEMENT_ENTRY_1],
                ['account' => '110', 'credit' => 106.43, 'transaction_id' => BANK_STATEMENT_ENTRY_1],
            ],
        ];
        $created = $this->callTool('create_booking_order', $args);
        $this->assertFalse($created['error'], $created['text']);
        $this->assertSame('BankStatement:' . BANK_STATEMENT_1, $created['data']['linked']);
        $this->assertSame(
            ['BankStatementEntry:' . BANK_STATEMENT_ENTRY_1, 'BankStatementEntry:' . BANK_STATEMENT_ENTRY_1],
            array_column($created['data']['entries'], 'linked'),
        );

        // The same transaction in another order, or by book_bank_transaction, is refused.
        $again = $this->callTool('create_booking_order', ['title' => 'Še enkrat'] + $args);
        $this->assertTrue($again['error']);
        $this->assertStringContainsString('already booked', $again['text']);
        $book = $this->callTool('book_bank_transaction', ['transaction_id' => BANK_STATEMENT_ENTRY_1]);
        $this->assertTrue($book['error']);

        // Replacing the entries of the same order is allowed.
        $updated = $this->callTool('update_booking_order', [
            'id' => $created['data']['id'], 'dry_run' => false, 'entries' => $args['entries'],
        ]);
        $this->assertFalse($updated['error'], $updated['text']);

        // An unknown transaction or statement, and both links on one entry, are refused.
        $unknown = $this->callTool('create_booking_order', ['bank_statement_id' => 'nope'] + $args);
        $this->assertStringContainsString('Bank statement not found', $unknown['text']);
        $args['bank_statement_id'] = null;
        $args['entries'][0]['transaction_id'] = '99999999-0000-0000-0000-000000000000';
        $unknown = $this->callTool('create_booking_order', $args);
        $this->assertStringContainsString('Bank transaction not found', $unknown['text']);
        $args['entries'][0]['transaction_id'] = BANK_STATEMENT_ENTRY_2;
        $args['entries'][0]['invoice_id'] = 'x';
        $both = $this->callTool('create_booking_order', $args);
        $this->assertStringContainsString('not both', $both['text']);
    }

    /**
     * @return void
     */
    public function testEditingAndPartners(): void
    {
        $partner = $this->callTool('add_partner', [
            'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a45', 'role' => 'seller', 'dry_run' => false,
        ]);
        $this->assertFalse($partner['error'], $partner['text']);
        $this->assertTrue($partner['data']['created']);
        $existing = $this->callTool('add_partner', ['contact_id' => '8155426d-2302-4fa5-97de-e33cefb9d704']);
        $this->assertSame(PARTNER_1, $existing['data']['partner_id']);

        $created = $this->callTool('create_booking_order', [
            'title' => 'Osnutek', 'date' => '2025-05-05', 'dry_run' => false,
            'entries' => [['account' => '100', 'debit' => 10], ['account' => '760', 'credit' => 9]],
        ]);
        $id = $created['data']['id'];
        $entryId = $created['data']['entries'][1]['id'];

        $updated = $this->callTool('update_booking_entry', [
            'entry_id' => $entryId, 'credit' => 10, 'partner_id' => $partner['data']['partner_id'],
            'doc_no' => 'A-1', 'dry_run' => false,
        ]);
        $this->assertFalse($updated['error'], $updated['text']);
        $this->assertTrue($updated['data']['balanced']);
        $this->assertSame('A-1', $updated['data']['entries'][1]['doc_no']);

        $replaced = $this->callTool('update_booking_order', [
            'id' => $id, 'title' => 'Popravljen', 'dry_run' => false,
            'entries' => [
                ['account' => '100', 'debit' => 20],
                ['account' => '760', 'credit' => 15],
                ['account' => '760', 'credit' => 5],
            ],
        ]);
        $this->assertFalse($replaced['error'], $replaced['text']);
        $this->assertSame('Popravljen', $replaced['data']['title']);
        $this->assertCount(3, $replaced['data']['entries']);

        $deleted = $this->callTool('delete_booking_entry', [
            'entry_id' => $replaced['data']['entries'][2]['id'], 'dry_run' => false,
        ]);
        $this->assertCount(2, $deleted['data']['entries']);
        $this->assertFalse($deleted['data']['balanced']);

        $this->callTool('update_booking_entry', [
            'entry_id' => $replaced['data']['entries'][0]['id'], 'debit' => 15, 'dry_run' => false,
        ]);
        $posted = $this->callTool('post_booking_order', ['id' => $id, 'dry_run' => false]);
        $this->assertFalse($posted['error'], $posted['text']);
        $refused = $this->callTool('update_booking_entry', [
            'entry_id' => $replaced['data']['entries'][0]['id'], 'debit' => 1, 'dry_run' => false,
        ]);
        $this->assertTrue($refused['error'], 'entries of a posted order do not change');
    }

    /**
     * @return void
     */
    public function testBookInvoice(): void
    {
        $missing = $this->callTool('book_invoice', ['invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5']);
        $this->assertTrue($missing['error']);
        $this->assertStringContainsString('cost_account', $missing['text']);
    }
}
