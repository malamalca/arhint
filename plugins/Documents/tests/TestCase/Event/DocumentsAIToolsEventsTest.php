<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Event;

use App\Model\Entity\User;
use App\Test\TestCase\MakesPdfTrait;
use ArrayObject;
use Authorization\AuthorizationServiceInterface;
use Cake\Core\Configure;
use Cake\Event\Event;
use Cake\ORM\TableRegistry;
use Cake\Routing\Route\DashedRoute;
use Cake\Routing\Router;
use Cake\TestSuite\TestCase;
use Documents\Event\DocumentsAIToolsEvents;

/**
 * Documents\Event\DocumentsAIToolsEvents Test Case
 */
class DocumentsAIToolsEventsTest extends TestCase
{
    use MakesPdfTrait;

    protected array $fixtures = [
        'app.Users',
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
        'plugin.Projects.Projects',
        'app.Logs',
    ];

    protected DocumentsAIToolsEvents $listener;
    protected User $user;

    /** Fixture IDs */
    private const COUNTER_INVOICES_RECEIVED = '1d53bc5b-de2d-4e85-b13b-81b39a97fc88';
    // Belongs to another company: tools must not create records in it.
    private const COUNTER_INVOICES_ISSUED = '1d53bc5b-de2d-4e85-b13b-81b39a97fc89';
    private const COUNTER_DOCUMENTS = '1d53bc5b-de2d-4e85-b13b-81b39a97fc90';
    private const COUNTER_TRAVEL_ORDERS = '1d53bc5b-de2d-4e85-b13b-81b39a97fc91';
    private const INVOICE_RECEIVED = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5';
    private const INVOICE_ISSUED = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
    private const INVOICE_ITEM_ID = 1;
    private const VAT_22 = '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c';
    private const DOCUMENT_ID = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
    private const TRAVEL_ORDER_WAITING = 'a1b23456-7890-4bcd-8f12-345678901234';
    private const TRAVEL_ORDER_APPROVED = 'a2b23456-7890-4bcd-8f12-345678901234';
    private const PROJECT_ID = '4dd53305-9715-4be4-b169-20defe113d2a';

    public function setUp(): void
    {
        parent::setUp();
        Router::reload();
        Router::createRouteBuilder('/')->scope('/documents', ['plugin' => 'Documents'], function ($routes): void {
            $routes->fallbacks(DashedRoute::class);
        });
        $this->listener = new DocumentsAIToolsEvents();

        $authService = $this->createStub(AuthorizationServiceInterface::class);
        $authService->method('applyScope')
            ->willReturnCallback(fn($identity, $action, $resource) => $resource);
        $authService->method('can')
            ->willReturn(true);

        $this->user = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $this->user->setAuthorization($authService);
    }

    // -------------------------------------------------------------------------
    // implementedEvents
    // -------------------------------------------------------------------------

    public function testImplementedEvents(): void
    {
        $events = $this->listener->implementedEvents();

        $this->assertArrayHasKey('App.AIAssistant.registerModule', $events);
        $this->assertArrayHasKey('App.AIAssistant.tools', $events);
        $this->assertArrayHasKey('App.AIAssistant.executeTool', $events);
        $this->assertCount(3, $events);
        $this->assertEquals('aiAssistantRegisterModule', $events['App.AIAssistant.registerModule']);
        $this->assertEquals('aiAssistantTools', $events['App.AIAssistant.tools']);
        $this->assertEquals('aiAssistantExecuteTool', $events['App.AIAssistant.executeTool']);
    }

    // -------------------------------------------------------------------------
    // aiAssistantTools — tool registration
    // -------------------------------------------------------------------------

    public function testAiAssistantToolsRegisters21Tools(): void
    {
        $event = new Event('App.AIAssistant.tools');
        $toolsList = new ArrayObject();
        $this->listener->aiAssistantTools($event, $toolsList);

        $this->assertCount(21, $toolsList);

        $names = array_map(fn($t) => $t->name, iterator_to_array($toolsList));
        $this->assertContains('Documents.navigate_to_document', $names);
        $this->assertContains('Documents.get_document_counters', $names);
        $this->assertContains('Documents.search_invoices', $names);
        $this->assertContains('Documents.get_invoice', $names);
        $this->assertContains('Documents.create_invoice', $names);
        $this->assertContains('Documents.get_vat_rates', $names);
        $this->assertContains('Documents.add_invoice_item', $names);
        $this->assertContains('Documents.update_invoice_item', $names);
        $this->assertContains('Documents.delete_invoice_item', $names);
        $this->assertContains('Documents.get_invoice_report', $names);
        $this->assertContains('Documents.search_documents', $names);
        $this->assertContains('Documents.get_document', $names);
        $this->assertContains('Documents.update_document', $names);
        $this->assertContains('Documents.create_document', $names);
        $this->assertContains('Documents.read_counter_documents', $names);
        $this->assertContains('Documents.search_travel_orders', $names);
        $this->assertContains('Documents.get_travel_order', $names);
        $this->assertContains('Documents.create_travel_order', $names);
        $this->assertContains('Documents.add_travel_expense', $names);
        $this->assertContains('Documents.send_document_email', $names);
        $this->assertContains('Documents.submit_travel_order', $names);
    }

    // -------------------------------------------------------------------------
    // get_document_counters
    // -------------------------------------------------------------------------

    public function testGetDocumentCountersReturnsAll(): void
    {
        $event = $this->makeEvent('Documents.get_document_counters', []);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_document_counters', []);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertCount(4, $result);
    }

    public function testGetDocumentCountersFilteredByKind(): void
    {
        $args = ['kind' => 'Invoices'];
        $event = $this->makeEvent('Documents.get_document_counters', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_document_counters', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertCount(2, $result);
    }

    // -------------------------------------------------------------------------
    // get_vat_rates
    // -------------------------------------------------------------------------

    public function testGetVatRatesReturnsArray(): void
    {
        $event = $this->makeEvent('Documents.get_vat_rates', []);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_vat_rates', []);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertArrayHasKey('id', $result[0]);
        $this->assertArrayHasKey('descript', $result[0]);
        $this->assertArrayHasKey('percent', $result[0]);
    }

    // -------------------------------------------------------------------------
    // search_invoices
    // -------------------------------------------------------------------------

    public function testSearchInvoicesReturnsArray(): void
    {
        $event = $this->makeEvent('Documents.search_invoices', []);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.search_invoices', []);

        $this->assertIsArray($event->getResult());
    }

    public function testSearchInvoicesFilteredByCounter(): void
    {
        $args = ['counter_id' => self::COUNTER_INVOICES_RECEIVED];
        $event = $this->makeEvent('Documents.search_invoices', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.search_invoices', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertEquals(self::INVOICE_RECEIVED, $result[0]->id);
    }

    // -------------------------------------------------------------------------
    // get_invoice
    // -------------------------------------------------------------------------

    public function testGetInvoiceFound(): void
    {
        $args = ['id' => self::INVOICE_ISSUED];
        $event = $this->makeEvent('Documents.get_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_invoice', $args);

        $result = $event->getResult();
        $this->assertNotNull($result);
        $this->assertIsNotArray($result);
        $this->assertEquals(self::INVOICE_ISSUED, $result->id);
    }

    public function testGetInvoiceNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Documents.get_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_invoice', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // create_invoice
    // -------------------------------------------------------------------------

    public function testCreateInvoice(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Test Invoice',
            'dat_issue' => '2025-01-15',
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals('Test Invoice', $result['title']);
    }

    public function testCreateInvoiceRejectsDocumentsCounter(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $before = $invoices->find()->count();

        $args = ['counter_id' => self::COUNTER_DOCUMENTS, 'title' => 'Offer'];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('Documents.create_document', $result['error']);
        $this->assertSame($before, $invoices->find()->count());
    }

    // -------------------------------------------------------------------------
    // create_document
    // -------------------------------------------------------------------------

    public function testCreateDocumentCopiesSourceAndReplacesReceiver(): void
    {
        $args = [
            'counter_id' => self::COUNTER_DOCUMENTS,
            'copy_from_id' => self::DOCUMENT_ID,
            'title' => 'Offer for a house',
            'descript' => '<p>Location: parcel 743</p>',
            'receiver' => ['title' => 'Matej Hlebec', 'email' => 'investor@example.com'],
        ];
        $event = $this->makeEvent('Documents.create_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_document', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('error', $result, json_encode($result) ?: '');
        $this->assertSame('DOC-02', $result['no']);

        $document = TableRegistry::getTableLocator()->get('Documents.Documents')
            ->get($result['id'], contain: ['Issuers', 'Receivers']);
        $this->assertSame(self::COUNTER_DOCUMENTS, $document->counter_id);
        $this->assertSame('Offer for a house', $document->title);
        $this->assertSame('<p>Location: parcel 743</p>', $document->descript);
        $this->assertSame('Matej Hlebec', $document->receiver->title);
        $this->assertSame('investor@example.com', $document->receiver->email);
        $this->assertNotNull($document->issuer);
    }

    public function testCreateDocumentRejectsInvoicesCounter(): void
    {
        $documents = TableRegistry::getTableLocator()->get('Documents.Documents');
        $before = $documents->find()->count();

        $args = ['counter_id' => self::COUNTER_INVOICES_RECEIVED, 'title' => 'Invoice'];
        $event = $this->makeEvent('Documents.create_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_document', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertStringContainsString('Documents.create_invoice', $result['error']);
        $this->assertSame($before, $documents->find()->count());
    }

    public function testCreateInvoiceRejectsCounterOfAnotherCompany(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $before = $invoices->find()->count();

        $args = ['counter_id' => self::COUNTER_INVOICES_ISSUED, 'title' => 'Foreign'];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
        $this->assertSame($before, $invoices->find()->count());
    }

    public function testCreateInvoiceWithItems(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Issued Invoice With Items',
            'dat_issue' => '2025-01-15',
            'items' => [
                [
                    'descript' => 'Consulting',
                    'qty' => 10,
                    'unit' => 'h',
                    'price' => 100,
                    'discount' => 0,
                    'vat_id' => self::VAT_22,
                ],
                [
                    'descript' => 'License',
                    'qty' => 1,
                    'unit' => 'pcs',
                    'price' => 500,
                    'discount' => 10,
                    'vat_id' => self::VAT_22,
                ],
            ],
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals('Issued Invoice With Items', $result['title']);

        $savedItems = TableRegistry::getTableLocator()->get('Documents.InvoicesItems')
            ->find()
            ->where(['invoice_id' => $result['id']])
            ->toArray();
        $this->assertCount(2, $savedItems);
    }

    public function testCreateInvoiceWithTaxes(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Received Invoice With Taxes',
            'dat_issue' => '2025-01-15',
            'taxes' => [
                [
                    'vat_id' => self::VAT_22,
                    'vat_percent' => 22,
                    'base' => 500,
                ],
            ],
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals('Received Invoice With Taxes', $result['title']);

        $savedTaxes = TableRegistry::getTableLocator()->get('Documents.InvoicesTaxes')
            ->find()
            ->where(['invoice_id' => $result['id']])
            ->toArray();
        $this->assertCount(1, $savedTaxes);
    }

    // -------------------------------------------------------------------------
    // add_invoice_item
    // -------------------------------------------------------------------------

    public function testAddInvoiceItemNotFound(): void
    {
        $args = ['invoice_id' => '00000000-0000-0000-0000-000000000000', 'descript' => 'x', 'qty' => 1,
            'unit' => 'pcs', 'price' => 10, 'vat_id' => self::VAT_22];
        $event = $this->makeEvent('Documents.add_invoice_item', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.add_invoice_item', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testAddInvoiceItem(): void
    {
        $args = [
            'invoice_id' => self::INVOICE_ISSUED,
            'descript' => 'Test item',
            'qty' => 2,
            'unit' => 'pcs',
            'price' => 50.0,
            'discount' => 0,
            'vat_id' => self::VAT_22,
        ];
        $event = $this->makeEvent('Documents.add_invoice_item', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.add_invoice_item', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
    }

    // -------------------------------------------------------------------------
    // update_invoice_item
    // -------------------------------------------------------------------------

    public function testUpdateInvoiceItemNotFound(): void
    {
        $args = ['id' => '999999', 'qty' => 5];
        $event = $this->makeEvent('Documents.update_invoice_item', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_invoice_item', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testUpdateInvoiceItem(): void
    {
        $args = ['id' => (string)self::INVOICE_ITEM_ID, 'qty' => 3, 'descript' => 'Updated item'];
        $event = $this->makeEvent('Documents.update_invoice_item', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_invoice_item', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
    }

    // -------------------------------------------------------------------------
    // delete_invoice_item
    // -------------------------------------------------------------------------

    public function testDeleteInvoiceItemNotFound(): void
    {
        $args = ['id' => '999999'];
        $event = $this->makeEvent('Documents.delete_invoice_item', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.delete_invoice_item', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testDeleteInvoiceItem(): void
    {
        $args = ['id' => (string)self::INVOICE_ITEM_ID];
        $event = $this->makeEvent('Documents.delete_invoice_item', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.delete_invoice_item', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('success', $result);
        $this->assertTrue($result['success']);
    }

    // -------------------------------------------------------------------------
    // get_invoice_report
    // -------------------------------------------------------------------------

    public function testGetInvoiceReportRequiresCounterId(): void
    {
        $event = $this->makeEvent('Documents.get_invoice_report', []);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_invoice_report', []);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testGetInvoiceReport(): void
    {
        $args = ['counter_id' => self::COUNTER_INVOICES_RECEIVED];
        $event = $this->makeEvent('Documents.get_invoice_report', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_invoice_report', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('count', $result);
        $this->assertArrayHasKey('sum_net_total', $result);
        $this->assertArrayHasKey('sum_total', $result);
        $this->assertEquals(self::COUNTER_INVOICES_RECEIVED, $result['counter_id']);
        $this->assertGreaterThanOrEqual(1, $result['count']);
    }

    // -------------------------------------------------------------------------
    // search_documents
    // -------------------------------------------------------------------------

    public function testSearchDocumentsReturnsArray(): void
    {
        $event = $this->makeEvent('Documents.search_documents', []);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.search_documents', []);

        $this->assertIsArray($event->getResult());
    }

    // -------------------------------------------------------------------------
    // get_document
    // -------------------------------------------------------------------------

    public function testGetDocumentFound(): void
    {
        $args = ['id' => self::DOCUMENT_ID];
        $event = $this->makeEvent('Documents.get_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_document', $args);

        $result = $event->getResult();
        $this->assertNotNull($result);
        $this->assertIsNotArray($result);
        $this->assertEquals(self::DOCUMENT_ID, $result->id);
    }

    public function testGetDocumentNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Documents.get_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_document', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // update_document
    // -------------------------------------------------------------------------

    public function testUpdateDocumentReplacesDescription(): void
    {
        $args = ['id' => self::DOCUMENT_ID, 'descript' => 'Requirements: R1, R2'];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result);
        $this->assertEquals(self::DOCUMENT_ID, $result['id']);

        $document = TableRegistry::getTableLocator()->get('Documents.Documents')->get(self::DOCUMENT_ID);
        $this->assertEquals('Requirements: R1, R2', $document->descript);
    }

    public function testUpdateDocumentAppendsToDescription(): void
    {
        $args = ['id' => self::DOCUMENT_ID, 'descript' => 'Findings', 'mode' => 'append'];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $this->assertArrayNotHasKey('error', $event->getResult());

        $document = TableRegistry::getTableLocator()->get('Documents.Documents')->get(self::DOCUMENT_ID);
        $this->assertEquals("This is a test\n\nFindings", $document->descript);
    }

    public function testUpdateDocumentLinksProject(): void
    {
        $args = ['id' => self::DOCUMENT_ID, 'project_id' => self::PROJECT_ID];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        $this->assertEquals(self::PROJECT_ID, $result['project_id']);

        $document = TableRegistry::getTableLocator()->get('Documents.Documents')->get(self::DOCUMENT_ID);
        $this->assertEquals(self::PROJECT_ID, $document->project_id);
        $this->assertEquals('This is a test', $document->descript, 'The description stays unchanged.');
    }

    public function testUpdateDocumentRejectsUnknownProject(): void
    {
        $args = ['id' => self::DOCUMENT_ID, 'project_id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $this->assertArrayHasKey('error', $event->getResult());
        $document = TableRegistry::getTableLocator()->get('Documents.Documents')->get(self::DOCUMENT_ID);
        $this->assertNull($document->project_id);
    }

    public function testUpdateDocumentRequiresDescriptOrProject(): void
    {
        $args = ['id' => self::DOCUMENT_ID, 'descript' => '  '];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $this->assertArrayHasKey('error', $event->getResult());
    }

    public function testUpdateDocumentRejectsUnknownMode(): void
    {
        $args = ['id' => self::DOCUMENT_ID, 'descript' => 'x', 'mode' => 'delete'];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $this->assertArrayHasKey('error', $event->getResult());
    }

    public function testUpdateDocumentNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000', 'descript' => 'x'];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $this->assertArrayHasKey('error', $event->getResult());
    }

    // -------------------------------------------------------------------------
    // search_travel_orders
    // -------------------------------------------------------------------------

    public function testSearchTravelOrdersReturnsArray(): void
    {
        $event = $this->makeEvent('Documents.search_travel_orders', []);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.search_travel_orders', []);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function testSearchTravelOrdersFilterByStatus(): void
    {
        $args = ['status' => 'approved'];
        $event = $this->makeEvent('Documents.search_travel_orders', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.search_travel_orders', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertEquals('approved', $result[0]->status);
    }

    // -------------------------------------------------------------------------
    // get_travel_order
    // -------------------------------------------------------------------------

    public function testGetTravelOrderFound(): void
    {
        $args = ['id' => self::TRAVEL_ORDER_WAITING];
        $event = $this->makeEvent('Documents.get_travel_order', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_travel_order', $args);

        $result = $event->getResult();
        $this->assertNotNull($result);
        $this->assertIsNotArray($result);
        $this->assertEquals(self::TRAVEL_ORDER_WAITING, $result->id);
    }

    public function testGetTravelOrderNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Documents.get_travel_order', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.get_travel_order', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // create_travel_order
    // -------------------------------------------------------------------------

    public function testCreateTravelOrder(): void
    {
        $args = [
            'counter_id' => self::COUNTER_TRAVEL_ORDERS,
            'title' => 'Test Trip',
            'dat_task' => '2025-03-15',
            'location' => 'Zagreb',
        ];
        $event = $this->makeEvent('Documents.create_travel_order', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_travel_order', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals('draft', $result['status']);
    }

    // -------------------------------------------------------------------------
    // add_travel_expense
    // -------------------------------------------------------------------------

    public function testAddTravelExpenseNotFound(): void
    {
        $args = ['travel_order_id' => '00000000-0000-0000-0000-000000000000',
            'type' => 'fuel', 'quantity' => 1, 'price' => 20, 'currency' => 'EUR'];
        $event = $this->makeEvent('Documents.add_travel_expense', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.add_travel_expense', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testAddTravelExpense(): void
    {
        $args = [
            'travel_order_id' => self::TRAVEL_ORDER_APPROVED,
            'type' => 'meal',
            'quantity' => 1,
            'price' => 12.50,
            'currency' => 'EUR',
            'description' => 'Lunch',
        ];
        $event = $this->makeEvent('Documents.add_travel_expense', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.add_travel_expense', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
    }

    // -------------------------------------------------------------------------
    // submit_travel_order
    // -------------------------------------------------------------------------

    public function testSubmitTravelOrderNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000', 'action' => 'sign'];
        $event = $this->makeEvent('Documents.submit_travel_order', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.submit_travel_order', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testSubmitTravelOrderProcess(): void
    {
        // waiting_processing → completed (admin action)
        $args = ['id' => self::TRAVEL_ORDER_WAITING, 'action' => 'process'];
        $event = $this->makeEvent('Documents.submit_travel_order', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.submit_travel_order', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('status', $result);
        $this->assertEquals('completed', $result['status']);
    }

    public function testSubmitTravelOrderSubmit(): void
    {
        // approved → waiting_processing
        $args = ['id' => self::TRAVEL_ORDER_APPROVED, 'action' => 'submit'];
        $event = $this->makeEvent('Documents.submit_travel_order', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.submit_travel_order', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('status', $result);
        $this->assertEquals('waiting_processing', $result['status']);
    }

    // -------------------------------------------------------------------------
    // Unknown tool
    // -------------------------------------------------------------------------

    public function testUnknownToolDoesNothing(): void
    {
        $event = $this->makeEvent('Documents.nonexistent_tool', []);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.nonexistent_tool', []);

        $this->assertNull($event->getResult());
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeEvent(string $tool, array $arguments): Event
    {
        return new Event('App.AIAssistant.executeTool', null, [$tool, $arguments, $this->user]);
    }

    // -------------------------------------------------------------------------
    // read_counter_documents
    // -------------------------------------------------------------------------

    public function testReadCounterDocumentsByCounterId(): void
    {
        $args = ['counter' => self::COUNTER_DOCUMENTS];
        $event = $this->makeEvent('Documents.read_counter_documents', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.read_counter_documents', $args);

        $result = $event->getResult();
        $this->assertCount(1, $result);
        $this->assertEquals(self::DOCUMENT_ID, $result[0]['id']);
        $this->assertEquals('First issued document', $result[0]['title']);
        $this->assertEquals('This is a test', $result[0]['descript']);
        $this->assertEquals(1, $result[0]['total_documents']);
        $this->assertNull($result[0]['next_offset']);
        $this->assertStringContainsString('/documents/documents/view/' . self::DOCUMENT_ID, $result[0]['view_url']);
    }

    public function testReadCounterDocumentsFindsCounterByLooseTitle(): void
    {
        // Case, a missing leading underscore and a partial title are enough.
        $args = ['counter' => 'issued documents'];
        $event = $this->makeEvent('Documents.read_counter_documents', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.read_counter_documents', $args);

        $this->assertEquals(self::DOCUMENT_ID, $event->getResult()[0]['id']);
    }

    public function testReadCounterDocumentsReadsAttachments(): void
    {
        $uploads = TMP . 'tests_uploads_' . uniqid() . DS;
        mkdir($uploads . 'Document', 0777, true);
        $originalFolder = (string)Configure::read('App.uploadFolder');
        Configure::write('App.uploadFolder', $uploads);
        $this->writePdf($uploads . 'Document' . DS . 'soglasje.pdf', ['Soglasje: Elektro d.o.o. - DA']);
        TableRegistry::getTableLocator()->get('Attachments')->saveOrFail(
            TableRegistry::getTableLocator()->get('Attachments')->newEntity([
                'model' => 'Document',
                'foreign_id' => self::DOCUMENT_ID,
                'filename' => 'soglasje.pdf',
                'ext' => 'pdf',
                'mimetype' => 'application/pdf',
                'filesize' => 100,
            ]),
        );

        $args = ['counter' => self::COUNTER_DOCUMENTS];
        $event = $this->makeEvent('Documents.read_counter_documents', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.read_counter_documents', $args);

        unlink($uploads . 'Document' . DS . 'soglasje.pdf');
        rmdir($uploads . 'Document');
        rmdir($uploads);
        Configure::write('App.uploadFolder', $originalFolder);

        $result = $event->getResult();
        $this->assertEquals('soglasje.pdf', $result[0]['attachments']);
        $this->assertStringContainsString('--- soglasje.pdf ---', $result[0]['attachments_text']);
        $this->assertStringContainsString('Elektro d.o.o. - DA', $result[0]['attachments_text']);
    }

    public function testReadCounterDocumentsSearchesTitleAndParties(): void
    {
        foreach (['First issued' => 1, 'SomeCompany Is Receiver' => 1, 'No such text' => 0] as $search => $count) {
            $args = ['counter' => self::COUNTER_DOCUMENTS, 'search' => $search];
            $event = $this->makeEvent('Documents.read_counter_documents', $args);
            $this->listener->aiAssistantExecuteTool($event, 'Documents.read_counter_documents', $args);

            $result = $event->getResult();
            $this->assertArrayNotHasKey('error', $result, $search . ': ' . json_encode($result));
            if ($count === 0) {
                $this->assertSame(0, $result['total_documents'], $search);
            } else {
                $this->assertEquals(self::DOCUMENT_ID, $result[0]['id'], $search);
            }
        }
    }

    public function testReadCounterDocumentsOffsetBeyondEnd(): void
    {
        $args = ['counter' => self::COUNTER_DOCUMENTS, 'offset' => 5];
        $event = $this->makeEvent('Documents.read_counter_documents', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.read_counter_documents', $args);

        $this->assertArrayHasKey('message', $event->getResult());
    }

    public function testReadCounterDocumentsValidatesCounter(): void
    {
        foreach ([[], ['counter' => 'No such counter']] as $args) {
            $event = $this->makeEvent('Documents.read_counter_documents', $args);
            $this->listener->aiAssistantExecuteTool($event, 'Documents.read_counter_documents', $args);

            $this->assertArrayHasKey('error', $event->getResult());
        }
    }
}
