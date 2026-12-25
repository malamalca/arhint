<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Event;

use App\Event\AppAIToolsEvents;
use App\Mcp\McpContext;
use App\Mcp\Server;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use App\Test\TestCase\Mcp\McpTestTrait;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\ORM\TableRegistry;
use Cake\Routing\Route\DashedRoute;
use Cake\Routing\Router;
use Cake\TestSuite\TestCase;
use Documents\Event\DocumentsAIToolsEvents;
use Documents\Event\DocumentsMcpEvents;

/**
 * The Documents tools of the MCP server (invoices, documents, travel orders).
 */
class DocumentsMcpEventsTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = [
        'app.Users',
        'app.McpClients',
        'app.McpGrants',
        'app.McpTokens',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.Invoices',
        'plugin.Documents.InvoicesItems',
        'plugin.Documents.InvoicesTaxes',
        'plugin.Documents.Vats',
        'plugin.Documents.Documents',
        'app.Attachments',
        'plugin.Documents.DocumentsClients',
        'plugin.Documents.TravelOrders',
        'plugin.Documents.TravelOrdersExpenses',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsAccounts',
        'plugin.Crm.ContactsEmails',
        'plugin.Crm.ContactsPhones',
    ];

    private const COUNTER_INVOICES_RECEIVED = '1d53bc5b-de2d-4e85-b13b-81b39a97fc88';
    private const COUNTER_DOCUMENTS = '1d53bc5b-de2d-4e85-b13b-81b39a97fc90';
    private const COUNTER_TRAVEL_ORDERS = '1d53bc5b-de2d-4e85-b13b-81b39a97fc91';
    private const INVOICE_RECEIVED = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5';
    private const VAT_22 = '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c';

    private EventManager $previousEvents;

    public function setUp(): void
    {
        parent::setUp();
        // These unit tests run without the HTTP application and use real plugin fixtures.
        $this->loadPlugins([
            'Crm' => ['routes' => false, 'bootstrap' => false],
            'Projects' => ['routes' => false, 'bootstrap' => false],
        ]);
        // The plugin registers its listeners when the HTTP application runs; here they are attached by hand.
        $this->previousEvents = EventManager::instance();
        $events = new EventManager();
        $events->on(new DocumentsMcpEvents());
        $events->on(new DocumentsAIToolsEvents());
        EventManager::instance($events);
        Router::reload();
        Router::createRouteBuilder('/')->scope('/documents', ['plugin' => 'Documents'], function ($routes): void {
            $routes->fallbacks(DashedRoute::class);
        });
    }

    public function tearDown(): void
    {
        EventManager::instance($this->previousEvents);
        parent::tearDown();
    }

    /**
     * Call a tool through the server, as a user.
     *
     * @param string $tool Tool.
     * @param array<string, mixed> $arguments Arguments.
     * @param string $scope Scope of the grant.
     * @return array{error: bool, text: string, data: mixed}
     */
    private function callTool(string $tool, array $arguments, string $scope = McpGrant::SCOPE_WRITE): array
    {
        $response = (new Server(new ToolRegistry()))->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
                'name' => $tool,
                'arguments' => $arguments,
            ]],
            new McpContext($this->access(USER_ADMIN, $scope)),
        );
        $result = $response['result'];
        $text = $result['content'][0]['text'];

        return ['error' => $result['isError'], 'text' => $text, 'data' => json_decode($text, true)];
    }

    public function testDocumentToolsAreListed(): void
    {
        $tools = [];
        foreach ((new ToolRegistry())->descriptors() as $descriptor) {
            $tools[$descriptor['name']] = $descriptor;
        }

        foreach (
            [
                'list_document_counters', 'get_vat_rates', 'search_invoices', 'get_invoice', 'get_invoice_report',
                'create_invoice', 'update_invoice', 'set_invoice_clients', 'add_invoice_item', 'update_invoice_item',
                'delete_invoice_item',
                'search_documents', 'get_document', 'read_counter_documents', 'create_document', 'update_document',
                'search_travel_orders', 'get_travel_order', 'create_travel_order', 'add_travel_expense',
                'submit_travel_order', 'send_document_email',
                'list_mail_folders', 'search_emails', 'get_email', 'update_email_flag',
            ] as $name
        ) {
            $this->assertArrayHasKey($name, $tools, $name);
            $this->assertDoesNotMatchRegularExpression('/[^a-zA-Z0-9_-]/', $name);
        }
        $this->assertTrue($tools['search_invoices']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['create_invoice']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['create_invoice']['annotations']['destructiveHint']);
        $this->assertTrue($tools['send_document_email']['annotations']['destructiveHint']);
        $this->assertTrue($tools['create_invoice']['inputSchema']['properties']['dry_run']['default']);
        $this->assertArrayNotHasKey('dry_run', $tools['search_invoices']['inputSchema']['properties']);
    }

    public function testReadToolReturnsData(): void
    {
        $result = $this->callTool('get_vat_rates', []);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertContains(self::VAT_22, array_column($result['data'], 'id'));
    }

    public function testRequiredArgumentIsChecked(): void
    {
        $result = $this->callTool('get_invoice', []);

        $this->assertTrue($result['error']);
        $this->assertStringContainsString('"id" is required', $result['text']);
    }

    public function testCreateInvoiceDefaultsToDryRunAndStoresNothing(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $before = $invoices->find()->count();
        $counterBefore = $counters->get(self::COUNTER_INVOICES_RECEIVED)->counter;

        $result = $this->callTool('create_invoice', [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Dry invoice',
            'dat_issue' => '2026-01-15',
        ]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertTrue($result['data']['dry_run']);
        $this->assertSame('Dry invoice', $result['data']['result']['title']);
        $this->assertNotEmpty($result['data']['result']['id']);
        $this->assertSame($before, $invoices->find()->count());
        $this->assertSame($counterBefore, $counters->get(self::COUNTER_INVOICES_RECEIVED)->counter);
    }

    public function testCreateInvoiceStoresWithDryRunFalse(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $before = $invoices->find()->count();

        $result = $this->callTool('create_invoice', [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Real invoice',
            'dat_issue' => '2026-01-15',
            'dry_run' => false,
        ]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertFalse($result['data']['dry_run']);
        $this->assertSame($before + 1, $invoices->find()->count());
        $this->assertTrue($invoices->exists(['id' => $result['data']['result']['id']]));
    }

    public function testSetInvoiceClientsDefaultsToDryRun(): void
    {
        $result = $this->callTool('set_invoice_clients', [
            'id' => self::INVOICE_RECEIVED,
            'issuer_contact_id' => COMPANY_FIRST,
        ]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertTrue($result['data']['dry_run']);
        $this->assertSame(COMPANY_FIRST, $result['data']['result']['clients']['issuer']['contact_id']);
        $issuer = TableRegistry::getTableLocator()->get('Documents.DocumentsClients')
            ->get('c628ae1b-f846-4818-a043-fb945ebbfdb7');
        $this->assertNull($issuer->contact_id, 'Nothing was stored.');
    }

    public function testExecutorErrorIsAToolError(): void
    {
        $result = $this->callTool('create_invoice', [
            'counter_id' => self::COUNTER_DOCUMENTS,
            'title' => 'Offer',
            'dat_issue' => '2025-01-15',
            'dry_run' => false,
        ]);

        $this->assertTrue($result['error']);
        $this->assertStringContainsString('not Invoices', $result['text']);
    }

    public function testReadOnlyGrantCannotWrite(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $before = $invoices->find()->count();

        $result = $this->callTool('create_invoice', [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'No',
            'dat_issue' => '2025-01-15',
            'dry_run' => false,
        ], McpGrant::SCOPE_READ);

        $this->assertTrue($result['error']);
        $this->assertStringContainsString('read-only', $result['text']);
        $this->assertSame($before, $invoices->find()->count());
        // reading still works
        $this->assertFalse($this->callTool('get_vat_rates', [], McpGrant::SCOPE_READ)['error']);
    }

    public function testSendEmailDryRunDoesNotRunTheExecutor(): void
    {
        $result = $this->callTool('send_document_email', [
            'id' => self::INVOICE_RECEIVED,
            'kind' => 'invoice',
            'to' => 'someone@example.com',
            'subject' => 'Invoice',
        ]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertTrue($result['data']['dry_run']);
        $this->assertSame('someone@example.com', $result['data']['would_run']['arguments']['to']);
        $this->assertArrayNotHasKey('result', $result['data']);
    }

    public function testTravelOrderDoesNotExposeUserSecrets(): void
    {
        $locator = TableRegistry::getTableLocator();
        $orderId = 'a1b23456-7890-4bcd-8f12-345678901234';
        $locator->get('Users')->updateAll([
            'properties' => '{"ai_assistant":{"api_key":"test-private-company-key"}}',
            'reset_key' => 'test-private-reset-key',
        ], ['id' => USER_ADMIN]);
        $locator->get('Documents.TravelOrders')->updateAll([
            'employee_id' => USER_ADMIN,
            'entered_by_id' => USER_ADMIN,
        ], ['id' => $orderId]);

        $result = $this->callTool('get_travel_order', ['id' => $orderId]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertSame(USER_ADMIN, $result['data']['employee']['id']);
        $this->assertArrayNotHasKey('properties', $result['data']['employee']);
        $this->assertStringNotContainsString('test-private-company-key', $result['text']);
        $this->assertStringNotContainsString('test-private-reset-key', $result['text']);
    }

    public function testUpdateInvoiceIsADryRunByDefault(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        $before = $invoices->get($id);

        $preview = $this->callTool('update_invoice', ['id' => $id, 'title' => 'Preview title']);
        $this->assertFalse($preview['error'], $preview['text']);
        $this->assertSame($before->title, $invoices->get($id)->title);

        $real = $this->callTool('update_invoice', ['id' => $id, 'title' => 'Stored title', 'dry_run' => false]);
        $this->assertFalse($real['error'], $real['text']);
        $this->assertSame('Stored title', $invoices->get($id)->title);
        $this->assertSame($before->no, $invoices->get($id)->no);

        $this->assertTrue($this->callTool('update_invoice', ['id' => $id, 'title' => 'x'], McpGrant::SCOPE_READ)['error']);
    }

    public function testSyncTravelOrderIssueDate(): void
    {
        $orders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $id = 'a2b23456-7890-4bcd-8f12-345678901234';
        $tool = 'sync_travel_order_issue_date';
        $original = $orders->get($id);
        $args = [
            'id' => $id,
            'expected_status' => 'approved',
            'expected_date' => $original->dat_task->format('Y-m-d'),
            'expected_issue' => $original->dat_issue->format('Y-m-d'),
        ];
        $this->assertTrue($this->callTool($tool, ['expected_status' => 'draft'] + $args)['error']);
        $this->assertTrue($this->callTool($tool, $args, McpGrant::SCOPE_READ)['error']);
        $preview = $this->callTool($tool, $args);
        $this->assertFalse($preview['error'], $preview['text']);
        $this->assertEquals($original->dat_issue, $orders->get($id)->dat_issue);
        $real = $this->callTool($tool, ['dry_run' => false] + $args);
        $this->assertFalse($real['error'], $real['text']);
        $after = $orders->get($id);
        $this->assertEquals($original->dat_task, $after->dat_issue);
        $this->assertNull($after->approved_at);
        $this->assertSame($original->no, $after->no);
        $this->assertSame('draft', $after->status);
    }

    public function testSubmitWithMileageIsAtomic(): void
    {
        $locator = TableRegistry::getTableLocator();
        $orders = $locator->get('Documents.TravelOrders');
        $rows = $locator->get('Documents.TravelOrdersMileages');
        $id = 'a2b23456-7890-4bcd-8f12-345678901234';
        $tool = 'submit_travel_order_with_mileage';
        $args = [
            'id' => $id,
            'authorized' => true,
            'revision' => 0,
            'road_description' => 'Trebnje - Ljubljana - Trebnje',
            'distance_km' => 92,
            'price_per_km' => 0.43,
        ];
        $orders->updateAll(['status' => 'draft', 'total' => 0], ['id' => $id]);
        $this->assertTrue($this->callTool($tool, $args, McpGrant::SCOPE_READ)['error']);
        $this->assertTrue($this->callTool($tool, ['distance_km' => -5] + $args)['error']);
        $preview = $this->callTool($tool, $args);
        $this->assertFalse($preview['error'], $preview['text']);
        $this->assertSame('draft', $orders->get($id)->status);
        $this->assertFalse($rows->exists(['travel_order_id' => $id]));
        $write = ['dry_run' => false] + $args;
        $real = $this->callTool($tool, $write);
        $this->assertFalse($real['error'], $real['text']);
        $order = $orders->get($id);
        $this->assertSame('waiting_processing', $order->status);
        $this->assertSame(USER_ADMIN, $order->approved_by_id);
        $this->assertSame(39.56, (float)$order->total);
        $this->assertTrue($this->callTool($tool, $write)['error']);
        $orders->updateAll(['status' => 'draft', 'total' => 0], ['id' => $id]);
        $this->assertTrue($this->callTool($tool, $write)['error']);
        $this->assertSame(1, $rows->find()->where(['travel_order_id' => $id])->count());
        $rows->deleteAll(['travel_order_id' => $id]);
    }

    public function testUpdateTravelOrderDraft(): void
    {
        $locator = TableRegistry::getTableLocator();
        $orders = $locator->get('Documents.TravelOrders');
        $id = 'a1b23456-7890-4bcd-8f12-345678901234';
        $vehicles = $locator->get('Documents.Vehicles');
        $vehicle = $vehicles->newEntity([
            'owner_id' => COMPANY_FIRST,
            'title' => 'Test car',
            'registration' => 'TEST123',
            'owner' => 'Test',
        ]);
        $vehicles->saveOrFail($vehicle);
        try {
            $args = [
                'id' => $id,
                'vehicle_id' => $vehicle->id,
                'departure' => '2026-01-06 08:00',
                'arrival' => '2026-01-06 11:00',
                'descript' => 'Changed notes',
                'location' => 'Ljubljana',
            ];
            $this->assertTrue($this->callTool('update_travel_order', $args)['error']);
            $orders->updateAll(['status' => 'draft'], ['id' => $id]);
            $before = $orders->get($id);
            $preview = $this->callTool('update_travel_order', $args);
            $this->assertFalse($preview['error'], $preview['text']);
            $this->assertSame($before->descript, $orders->get($id)->descript);
            $invalid = ['arrival' => '2026-01-06 07:00'] + $args;
            $this->assertTrue($this->callTool('update_travel_order', $invalid)['error']);
            $real = $this->callTool('update_travel_order', ['dry_run' => false] + $args);
            $this->assertFalse($real['error'], $real['text']);
            $updated = $orders->get($id);
            $this->assertSame($before->no, $updated->no);
            $this->assertSame('draft', $updated->status);
            $this->assertSame('Changed notes', $updated->descript);
            $this->assertSame('Ljubljana', $updated->location);
            $this->assertSame('TEST123', $updated->vehicle_registration);
            $this->assertSame($vehicle->id, $updated->vehicle_id);
            $this->assertSame($args['departure'], $updated->departure->format('Y-m-d H:i'));
            $this->assertSame($args['arrival'], $updated->arrival->format('Y-m-d H:i'));
        } finally {
            $vehicles->deleteOrFail($vehicle);
        }
    }

    public function testReplaceDraftPdf(): void
    {
        $orders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $id = 'a1b23456-7890-4bcd-8f12-345678901234';
        $orders->updateAll(['status' => 'draft'], ['id' => $id]);
        $oldFolder = Configure::read('App.uploadFolder');
        $folder = TMP . 'mcp-' . bin2hex(random_bytes(6)) . DS;
        mkdir($folder);
        Configure::write('App.uploadFolder', $folder);
        $path = $folder . 'TravelOrder' . DS . 'trip.pdf';
        try {
            $original = "%PDF-1.4\noriginal\n%%EOF";
            $replacement = "%PDF-1.4\nformatted text\n%%EOF";
            $add = $this->callTool('add_attachment', [
                'kind' => 'travel_order', 'id' => $id, 'filename' => 'trip.pdf',
                'content_base64' => base64_encode($original), 'dry_run' => false,
            ]);
            $this->assertFalse($add['error'], $add['text']);
            $args = [
                'attachment_id' => $add['data']['result']['id'],
                'id' => $id,
                'content_base64' => base64_encode($replacement),
            ];
            $tool = 'replace_travel_order_pdf';
            $this->assertTrue($this->callTool($tool, ['id' => USER_ADMIN] + $args)['error']);
            $this->assertTrue($this->callTool($tool, ['content_base64' => 'bad'] + $args)['error']);
            $preview = $this->callTool($tool, $args);
            $this->assertFalse($preview['error'], $preview['text']);
            $this->assertSame($original, file_get_contents($path));
            $real = $this->callTool($tool, ['dry_run' => false] + $args);
            $this->assertFalse($real['error'], $real['text']);
            $this->assertSame($replacement, file_get_contents($path));
            $file = TableRegistry::getTableLocator()->get('Attachments')->get($args['attachment_id']);
            $this->assertSame(strlen($replacement), $file->filesize);
        } finally {
            Configure::write('App.uploadFolder', $oldFolder);
            if (is_file($path)) {
                unlink($path);
                rmdir(dirname($path));
                rmdir($folder);
            }
        }
    }

    public function testCreateTravelOrderDryRun(): void
    {
        $orders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $before = $orders->find()->count();

        $result = $this->callTool('create_travel_order', [
            'counter_id' => self::COUNTER_TRAVEL_ORDERS,
            'title' => 'Trip to Zagreb',
            'dat_task' => '2026-02-10',
        ]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertTrue($result['data']['dry_run']);
        $this->assertSame($before, $orders->find()->count());
    }

    public function testAddAttachmentDryRunStoresNothingAndRealRunIsListed(): void
    {
        EventManager::instance()->on(new AppAIToolsEvents());
        $folder = TMP . 'mcp-attachments-test' . DS;
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        Configure::write('App.uploadFolder', $folder);
        $Attachments = TableRegistry::getTableLocator()->get('Attachments');
        $before = $Attachments->find()->count();
        $args = [
            'kind' => 'invoice',
            'id' => self::INVOICE_RECEIVED,
            'filename' => '../note.txt',
            'content_base64' => base64_encode("Payment confirmed\n"),
            'description' => 'Confirmation',
        ];

        $dry = $this->callTool('add_attachment', $args);
        $this->assertFalse($dry['error'], $dry['text']);
        $this->assertSame('note.txt', $dry['data']['result']['filename']);
        $this->assertSame('text/plain', $dry['data']['result']['mimetype']);
        $this->assertSame($before, $Attachments->find()->count());
        $this->assertFileDoesNotExist($folder . 'Invoice' . DS . 'note.txt');

        try {
            $real = $this->callTool('add_attachment', ['dry_run' => false] + $args);
            $this->assertFalse($real['error'], $real['text']);
            $this->assertFileExists($folder . 'Invoice' . DS . $real['data']['result']['filename']);

            $listed = $this->callTool('list_attachments', ['kind' => 'invoice', 'id' => self::INVOICE_RECEIVED]);
            $this->assertFalse($listed['error'], $listed['text']);
            $this->assertContains($real['data']['result']['id'], array_column($listed['data'], 'id'));
        } finally {
            array_map('unlink', glob($folder . 'Invoice' . DS . '*') ?: []);
        }
    }

    public function testAddAttachmentRefusesUnknownOwnerAndBadContent(): void
    {
        $unknown = $this->callTool('add_attachment', [
            'kind' => 'document',
            'id' => '00000000-0000-0000-0000-000000000000',
            'filename' => 'a.txt',
            'content_base64' => base64_encode('x'),
        ]);
        $this->assertTrue($unknown['error']);
        $this->assertStringContainsString('not found', $unknown['text']);

        $bad = $this->callTool('add_attachment', [
            'kind' => 'invoice',
            'id' => self::INVOICE_RECEIVED,
            'filename' => 'a.txt',
            'content_base64' => '***',
        ]);
        $this->assertTrue($bad['error']);
        $this->assertStringContainsString('base64', $bad['text']);
    }
}
