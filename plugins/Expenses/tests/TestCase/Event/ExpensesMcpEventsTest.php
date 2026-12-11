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
use Expenses\Event\ExpensesMcpEvents;

/**
 * The Expenses tools of the MCP server: bank statements, transactions, the camt.053 import and expenses.
 */
class ExpensesMcpEventsTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = [
        'app.Users',
        'app.McpClients',
        'app.McpGrants',
        'app.McpTokens',
        'plugin.Expenses.BankStatements',
        'plugin.Expenses.BankStatementEntries',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.Expenses',
    ];

    private EventManager $previousEvents;

    public function setUp(): void
    {
        parent::setUp();
        $this->previousEvents = EventManager::instance();
        $events = new EventManager();
        $events->on(new ExpensesMcpEvents());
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
     * A camt.053 statement with one credit and one debit.
     *
     * @param string $no Statement id.
     * @return string
     */
    private function camt(string $no = 'STMT-2026-001'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">
  <BkToCstmrStmt>
    <GrpHdr><MsgId>MSG-1</MsgId><CreDtTm>2026-11-30T18:00:00</CreDtTm></GrpHdr>
    <Stmt>
      <Id>{$no}</Id>
      <LglSeqNb>12</LglSeqNb>
      <CreDtTm>2026-11-30T18:00:00</CreDtTm>
      <Acct><Id><IBAN>SI56191000000123438</IBAN></Id><Ccy>EUR</Ccy></Acct>
      <Bal>
        <Tp><CdOrPrtry><Cd>OPBD</Cd></CdOrPrtry></Tp>
        <Amt Ccy="EUR">1000.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>2026-11-30</Dt></Dt>
      </Bal>
      <Bal>
        <Tp><CdOrPrtry><Cd>CLBD</Cd></CdOrPrtry></Tp>
        <Amt Ccy="EUR">1200.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>2026-11-30</Dt></Dt>
      </Bal>
      <Ntry>
        <Amt Ccy="EUR">250.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts>BOOK</Sts>
        <BookgDt><Dt>2026-11-30</Dt></BookgDt><ValDt><Dt>2026-11-30</Dt></ValDt>
        <AcctSvcrRef>REF-A</AcctSvcrRef>
        <BkTxCd/>
        <NtryDtls><TxDtls>
          <RltdPties>
            <Dbtr><Nm>Kupec d.o.o.</Nm></Dbtr>
            <DbtrAcct><Id><IBAN>SI56011008881000030</IBAN></Id></DbtrAcct>
          </RltdPties>
          <RmtInf><Ustrd>Plačilo računa 2026-0042</Ustrd></RmtInf>
        </TxDtls></NtryDtls>
      </Ntry>
      <Ntry>
        <Amt Ccy="EUR">50.00</Amt><CdtDbtInd>DBIT</CdtDbtInd><Sts>BOOK</Sts>
        <BookgDt><Dt>2026-11-30</Dt></BookgDt><ValDt><Dt>2026-11-30</Dt></ValDt>
        <AcctSvcrRef>REF-B</AcctSvcrRef>
        <BkTxCd/>
        <NtryDtls><TxDtls>
          <RltdPties>
            <Cdtr><Nm>Dobavitelj s.p.</Nm></Cdtr>
            <CdtrAcct><Id><IBAN>SI56263300012039086</IBAN></Id></CdtrAcct>
          </RltdPties>
          <RmtInf><Ustrd>Material</Ustrd></RmtInf>
        </TxDtls></NtryDtls>
      </Ntry>
    </Stmt>
  </BkToCstmrStmt>
</Document>
XML;
    }

    public function testToolsAreListedAsExpensesModule(): void
    {
        $names = array_column((new ToolRegistry())->descriptors(), 'name');

        foreach (
            [
                'list_bank_accounts', 'search_bank_statements', 'get_bank_statement', 'search_bank_transactions',
                'import_bank_statement', 'search_expenses',
            ] as $name
        ) {
            $this->assertContains($name, $names);
        }
        $this->assertSame('Expenses', (new ToolRegistry())->get('import_bank_statement')->module()?->name);
    }

    public function testListAccountsAndStatements(): void
    {
        $result = $this->callTool('list_bank_accounts');
        $this->assertFalse($result['error'], $result['text']);
        $accounts = $result['data']['accounts'];
        $this->assertSame('SI56610000005092459', $accounts[0]['iban']);
        $this->assertSame(2, $accounts[0]['statements']);

        $statements = $this->callTool('search_bank_statements', ['iban' => 'SI56 6100 0000 5092 459'])['data'];
        $this->assertSame(2, $statements['count']);

        $statement = $this->callTool('get_bank_statement', ['id' => BANK_STATEMENT_1])['data'];
        $this->assertSame('978-2026-00034', $statement['no']);
        $this->assertNotEmpty($statement['transactions']);
        $this->assertArrayHasKey('booked', $statement['transactions'][0]);
    }

    public function testSearchTransactions(): void
    {
        $found = $this->callTool('search_bank_transactions', ['search' => 'ZPIZ', 'direction' => 'debit'])['data'];

        $this->assertGreaterThanOrEqual(1, $found['count']);
        $this->assertStringContainsString('ZPIZ', $found['transactions'][0]['counterparty']);
        $this->assertSame('978-2026-00034', $found['transactions'][0]['statement_no']);

        $none = $this->callTool('search_bank_transactions', ['direction' => 'credit', 'min_amount' => 1000000])['data'];
        $this->assertSame(0, $none['count']);

        $this->assertTrue($this->callTool('search_bank_transactions', ['start' => '30.11.2026'])['error']);
    }

    public function testImportDryRunStoresNothing(): void
    {
        $Statements = TableRegistry::getTableLocator()->get('Expenses.BankStatements');
        $before = $Statements->find()->count();

        $result = $this->callTool('import_bank_statement', ['xml' => $this->camt()]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertTrue($result['data']['dry_run']);
        $statement = $result['data']['result'];
        $this->assertSame('STMT-2026-001', $statement['no']);
        $this->assertSame('250.00', $statement['total_credit']);
        $this->assertSame('50.00', $statement['total_debit']);
        $this->assertTrue($statement['new_account']);
        $this->assertSame('Kupec d.o.o.', $statement['transactions'][0]['counterparty']);
        $this->assertSame($before, $Statements->find()->count());
    }

    public function testImportStoresAndRefusesTheSameStatementTwice(): void
    {
        $result = $this->callTool('import_bank_statement', [
            'xml_base64' => base64_encode($this->camt()),
            'dry_run' => false,
        ]);
        $this->assertFalse($result['error'], $result['text']);
        $id = $result['data']['result']['id'];

        $stored = TableRegistry::getTableLocator()->get('Expenses.BankStatements')
            ->get($id, contain: ['BankStatementEntries']);
        $this->assertSame(COMPANY_FIRST, $stored->owner_id);
        $this->assertCount(2, $stored->bank_statement_entries);

        $again = $this->callTool('import_bank_statement', ['xml' => $this->camt(), 'dry_run' => false]);
        $this->assertTrue($again['error']);
        $this->assertStringContainsString('already been imported', $again['text']);
    }

    public function testImportRefusesInvalidXmlAndUsersWithoutEditorRole(): void
    {
        $invalid = $this->callTool('import_bank_statement', ['xml' => '<not-camt/>']);
        $this->assertTrue($invalid['error']);

        TableRegistry::getTableLocator()->get('Users')->updateAll(['privileges' => 20], ['id' => USER_COMMON]);
        $refused = $this->callTool('import_bank_statement', ['xml' => $this->camt()], USER_COMMON);
        $this->assertTrue($refused['error']);
        $this->assertStringContainsString('editor', $refused['text']);
    }

    public function testSearchExpenses(): void
    {
        $result = $this->callTool('search_expenses', ['limit' => 5]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertArrayHasKey('sum_total', $result['data']);
        $this->assertLessThanOrEqual(5, $result['data']['shown']);
    }
}
