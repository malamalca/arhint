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
use Documents\Model\Entity\DocumentsClient;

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
        'plugin.Documents.InvoicesTaxConfirmations',
        'plugin.Documents.Vats',
        'plugin.Documents.Documents',
        'app.Attachments',
        'plugin.Documents.DocumentsClients',
        'plugin.Documents.TravelOrders',
        'plugin.Documents.TravelOrdersExpenses',
        'plugin.Projects.Projects',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsAccounts',
        'plugin.Crm.ContactsEmails',
        'plugin.Crm.ContactsPhones',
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
    private const CONTACT_PERSON = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';
    private const CONTACT_OTHER_COMPANY = '49a90cfe-fda4-49ca-b7ec-ca50783b5a43';

    public function setUp(): void
    {
        parent::setUp();
        // These unit tests run without the HTTP application and use real plugin fixtures.
        $this->loadPlugins([
            'Crm' => ['routes' => false, 'bootstrap' => false],
            'Projects' => ['routes' => false, 'bootstrap' => false],
        ]);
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

    public function testAiAssistantToolsRegisters23Tools(): void
    {
        $event = new Event('App.AIAssistant.tools');
        $toolsList = new ArrayObject();
        $this->listener->aiAssistantTools($event, $toolsList);

        $this->assertCount(23, $toolsList);

        $names = array_map(fn($t) => $t->name, iterator_to_array($toolsList));
        $this->assertContains('Documents.navigate_to_document', $names);
        $this->assertContains('Documents.get_document_counters', $names);
        $this->assertContains('Documents.search_invoices', $names);
        $this->assertContains('Documents.get_invoice', $names);
        $this->assertContains('Documents.create_invoice', $names);
        $this->assertContains('Documents.set_invoice_clients', $names);
        $this->assertContains('Documents.get_vat_rates', $names);
        $this->assertContains('Documents.add_invoice_item', $names);
        $this->assertContains('Documents.update_invoice_item', $names);
        $this->assertContains('Documents.delete_invoice_item', $names);
        $this->assertContains('Documents.get_invoice_report', $names);
        $this->assertContains('Documents.search_documents', $names);
        $this->assertContains('Documents.get_document', $names);
        $this->assertContains('Documents.update_document', $names);
        $this->assertContains('Documents.update_invoice', $names);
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

    public function testCreateReceivedInvoiceSetsOurCompanyAndTheIssuer(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Supplier invoice',
            'dat_issue' => '2025-01-15',
            'issuer_contact_id' => self::CONTACT_PERSON,
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertEquals(self::CONTACT_PERSON, $result['clients']['issuer']['contact_id']);
        $this->assertEquals(COMPANY_FIRST, $result['clients']['receiver']['contact_id']);
        $this->assertEquals(COMPANY_FIRST, $result['clients']['buyer']['contact_id']);

        $clients = $this->invoiceClients($result['id']);
        $this->assertCount(3, $clients);
        $this->assertEquals('Person Second', $clients['II']->title);
        $this->assertEquals('Arhim d.o.o.', $clients['IV']->title);
        $this->assertEquals('Slakova ulica 36', $clients['IV']->street);
    }

    public function testCreateIssuedInvoiceBuyerFollowsTheReceiver(): void
    {
        $this->setInvoicesCounterDirection('issued');

        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Our invoice',
            'dat_issue' => '2025-01-15',
            'receiver_contact_id' => self::CONTACT_PERSON,
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));

        $clients = $this->invoiceClients($result['id']);
        $this->assertEquals(COMPANY_FIRST, $clients['II']->contact_id, 'Our company issues the invoice.');
        $this->assertEquals(self::CONTACT_PERSON, $clients['IV']->contact_id);
        $this->assertEquals(self::CONTACT_PERSON, $clients['BY']->contact_id);
    }

    public function testCreateInvoiceRejectsContactOfAnotherCompany(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $before = $invoices->find()->count();

        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Supplier invoice',
            'dat_issue' => '2025-01-15',
            'issuer_contact_id' => self::CONTACT_OTHER_COMPANY,
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $this->assertStringContainsString('issuer_contact_id', $event->getResult()['error'] ?? '');
        $this->assertSame($before, $invoices->find()->count());
    }

    // -------------------------------------------------------------------------
    // set_invoice_clients
    // -------------------------------------------------------------------------

    public function testSetInvoiceClientsReplacesOnlyTheGivenParty(): void
    {
        $args = ['id' => self::INVOICE_RECEIVED, 'issuer_contact_id' => self::CONTACT_PERSON];
        $event = $this->makeEvent('Documents.set_invoice_clients', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.set_invoice_clients', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertEquals(['issuer'], $result['changed']);

        $clients = $this->invoiceClients(self::INVOICE_RECEIVED);
        $this->assertCount(3, $clients, 'The parties are updated in place, not duplicated.');
        $this->assertEquals('c628ae1b-f846-4818-a043-fb945ebbfdb7', $clients['II']->id);
        $this->assertEquals(self::CONTACT_PERSON, $clients['II']->contact_id);
        $this->assertEquals('Person Second', $clients['II']->title);
        $this->assertNull($clients['IV']->contact_id, 'The receiver stays unchanged.');
        $this->assertNull($clients['BY']->contact_id, 'The buyer of a received invoice does not follow.');
    }

    public function testSetInvoiceClientsBuyerFollowsReceiverOfIssuedInvoice(): void
    {
        $this->setInvoicesCounterDirection('issued');

        $args = ['id' => self::INVOICE_RECEIVED, 'receiver_contact_id' => self::CONTACT_PERSON];
        $event = $this->makeEvent('Documents.set_invoice_clients', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.set_invoice_clients', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertEquals(['receiver', 'buyer'], $result['changed']);

        $clients = $this->invoiceClients(self::INVOICE_RECEIVED);
        $this->assertEquals(self::CONTACT_PERSON, $clients['IV']->contact_id);
        $this->assertEquals(self::CONTACT_PERSON, $clients['BY']->contact_id);
    }

    public function testSetInvoiceClientsKeepsADifferentBuyer(): void
    {
        $this->setInvoicesCounterDirection('issued');
        TableRegistry::getTableLocator()->get('Documents.DocumentsClients')
            ->updateAll(['contact_id' => COMPANY_FIRST], ['id' => 'c628ae1b-f846-4818-a043-fb945ebbfdb9']);

        $args = ['id' => self::INVOICE_RECEIVED, 'receiver_contact_id' => self::CONTACT_PERSON];
        $event = $this->makeEvent('Documents.set_invoice_clients', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.set_invoice_clients', $args);

        $this->assertEquals(['receiver'], $event->getResult()['changed']);
        $clients = $this->invoiceClients(self::INVOICE_RECEIVED);
        $this->assertEquals(self::CONTACT_PERSON, $clients['IV']->contact_id);
        $this->assertEquals(COMPANY_FIRST, $clients['BY']->contact_id);
    }

    public function testSetInvoiceClientsSetsTheBuyer(): void
    {
        $args = ['id' => self::INVOICE_RECEIVED, 'buyer_contact_id' => COMPANY_FIRST];
        $event = $this->makeEvent('Documents.set_invoice_clients', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.set_invoice_clients', $args);

        $this->assertArrayNotHasKey('error', $event->getResult());
        $clients = $this->invoiceClients(self::INVOICE_RECEIVED);
        $this->assertEquals(COMPANY_FIRST, $clients['BY']->contact_id);
        $this->assertEquals('SI56 2420 3901 0691 883', $clients['BY']->iban);
    }

    public function testSetInvoiceClientsRequiresAContact(): void
    {
        $args = ['id' => self::INVOICE_RECEIVED];
        $event = $this->makeEvent('Documents.set_invoice_clients', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.set_invoice_clients', $args);

        $this->assertArrayHasKey('error', $event->getResult());
    }

    public function testSetInvoiceClientsRejectsContactOfAnotherCompany(): void
    {
        $args = ['id' => self::INVOICE_RECEIVED, 'issuer_contact_id' => self::CONTACT_PERSON,
            'buyer_contact_id' => self::CONTACT_OTHER_COMPANY];
        $event = $this->makeEvent('Documents.set_invoice_clients', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.set_invoice_clients', $args);

        $this->assertStringContainsString('buyer_contact_id', $event->getResult()['error'] ?? '');
        $clients = $this->invoiceClients(self::INVOICE_RECEIVED);
        $this->assertNull($clients['II']->contact_id, 'Nothing is saved.');
    }

    public function testSetInvoiceClientsNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000', 'issuer_contact_id' => self::CONTACT_PERSON];
        $event = $this->makeEvent('Documents.set_invoice_clients', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.set_invoice_clients', $args);

        $this->assertArrayHasKey('error', $event->getResult());
    }

    /**
     * The parties of an invoice by kind (II, IV, BY).
     *
     * @param string $invoiceId Invoice id.
     * @return array<string, \Documents\Model\Entity\DocumentsClient>
     */
    private function invoiceClients(string $invoiceId): array
    {
        $clients = [];
        $rows = TableRegistry::getTableLocator()->get('Documents.DocumentsClients')->find()
            ->where(['document_id' => $invoiceId])
            ->all();
        foreach ($rows as $client) {
            $this->assertInstanceOf(DocumentsClient::class, $client);
            $this->assertArrayNotHasKey((string)$client->kind, $clients, 'One party of each kind.');
            $clients[(string)$client->kind] = $client;
        }

        return $clients;
    }

    private function setInvoicesCounterDirection(string $direction): void
    {
        TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->updateAll(['direction' => $direction], ['id' => self::COUNTER_INVOICES_RECEIVED]);
    }

    public function testCreateInvoiceRejectsDocumentsCounter(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $before = $invoices->find()->count();

        $args = ['counter_id' => self::COUNTER_DOCUMENTS, 'title' => 'Offer', 'dat_issue' => '2025-01-15'];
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

    public function testCreateInvoiceRequiresIssueDate(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $before = $invoices->find()->count();

        $args = ['counter_id' => self::COUNTER_INVOICES_RECEIVED, 'title' => 'No date'];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $this->assertStringContainsString('dat_issue', $event->getResult()['error'] ?? '');
        $this->assertSame($before, $invoices->find()->count());
    }

    public function testCreateInvoiceFillsServiceAndDueDateFromIssueDate(): void
    {
        TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->updateAll(['pmt_days' => 15], ['id' => self::COUNTER_INVOICES_RECEIVED]);

        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Dates',
            'dat_issue' => '2025-01-20',
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $invoice = TableRegistry::getTableLocator()->get('Documents.Invoices')->get($result['id']);
        $this->assertSame('2025-01-20', $invoice->dat_service->format('Y-m-d'));
        $this->assertSame('2025-02-04', $invoice->dat_expire->format('Y-m-d'));
    }

    public function testCreateInvoiceKeepsGivenServiceAndDueDate(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Dates',
            'dat_issue' => '2025-01-20',
            'dat_service' => '2025-01-10',
            'dat_expire' => '2025-03-01',
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $invoice = TableRegistry::getTableLocator()->get('Documents.Invoices')->get($result['id']);
        $this->assertSame('2025-01-10', $invoice->dat_service->format('Y-m-d'));
        $this->assertSame('2025-03-01', $invoice->dat_expire->format('Y-m-d'));
    }

    public function testCreateInvoiceStoresPaymentKind(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Paid',
            'dat_issue' => '2025-01-20',
            'pmt_kind' => 2,
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $invoice = TableRegistry::getTableLocator()->get('Documents.Invoices')->get($result['id']);
        $this->assertSame(2, $invoice->pmt_kind);
    }

    public function testCreateInvoiceRejectsUnknownPaymentKind(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'Paid',
            'dat_issue' => '2025-01-20',
            'pmt_kind' => 7,
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $this->assertStringContainsString('pmt_kind', $event->getResult()['error'] ?? '');
    }

    public function testCreateInvoiceItemsTakeTheVatRate(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'VAT',
            'dat_issue' => '2025-01-20',
            'items' => [
                ['descript' => 'Work', 'qty' => 2, 'unit' => 'h', 'price' => 50, 'vat_id' => self::VAT_22],
            ],
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $locator = TableRegistry::getTableLocator();
        $item = $locator->get('Documents.InvoicesItems')->find()->where(['invoice_id' => $result['id']])->first();
        $this->assertEquals(22, $item->vat_percent);
        $this->assertSame('22 %', $item->vat_title);
        $invoice = $locator->get('Documents.Invoices')->get($result['id']);
        $this->assertEquals(100, $invoice->net_total);
        $this->assertEquals(122, $invoice->total);
    }

    public function testCreateInvoiceRejectsUnknownVat(): void
    {
        $args = [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED,
            'title' => 'VAT',
            'dat_issue' => '2025-01-20',
            'items' => [
                ['descript' => 'Work', 'qty' => 1, 'unit' => 'h', 'price' => 50,
                    'vat_id' => '00000000-0000-4000-8000-000000000000'],
            ],
        ];
        $event = $this->makeEvent('Documents.create_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.create_invoice', $args);

        $this->assertStringContainsString('vat_id', $event->getResult()['error'] ?? '');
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

    public function testAddInvoiceItemTakesTheVatRateAndUpdatesTheInvoiceTotals(): void
    {
        $locator = TableRegistry::getTableLocator();
        $items = $locator->get('Documents.InvoicesItems');
        $expectedNet = 100.0;
        $expectedTotal = 122.0;
        foreach ($items->find()->where(['invoice_id' => self::INVOICE_ISSUED]) as $existing) {
            $expectedNet += $existing->net_total;
            $expectedTotal += $existing->total;
        }

        $args = [
            'invoice_id' => self::INVOICE_ISSUED,
            'descript' => 'Work',
            'qty' => 2,
            'unit' => 'h',
            'price' => 50,
            'vat_id' => self::VAT_22,
        ];
        $event = $this->makeEvent('Documents.add_invoice_item', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.add_invoice_item', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertEquals(22, $result['vat_percent']);
        $this->assertEquals(122, $result['total']);

        $item = $items->get($result['id']);
        $this->assertEquals(22, $item->vat_percent);
        $this->assertSame('22 %', $item->vat_title);

        $invoice = $locator->get('Documents.Invoices')->get(self::INVOICE_ISSUED);
        $this->assertEqualsWithDelta($expectedNet, (float)$invoice->net_total, 0.001);
        $this->assertEqualsWithDelta($expectedTotal, (float)$invoice->total, 0.001);
    }

    public function testAddInvoiceItemRejectsUnknownVat(): void
    {
        $args = [
            'invoice_id' => self::INVOICE_ISSUED,
            'descript' => 'Work',
            'qty' => 1,
            'unit' => 'h',
            'price' => 50,
            'vat_id' => '00000000-0000-4000-8000-000000000000',
        ];
        $event = $this->makeEvent('Documents.add_invoice_item', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.add_invoice_item', $args);

        $this->assertStringContainsString('vat_id', $event->getResult()['error'] ?? '');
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
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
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

    public function testUpdateDocumentSetsReceiverOfIssuedDocument(): void
    {
        $args = ['id' => self::DOCUMENT_ID, 'contact_id' => COMPANY_FIRST];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertEquals(
            ['side' => 'receiver', 'contact_id' => COMPANY_FIRST, 'title' => 'Arhim d.o.o.'],
            $result['client'],
        );

        $clients = TableRegistry::getTableLocator()->get('Documents.DocumentsClients');
        $receiverQuery = $clients->find()->where(['document_id' => self::DOCUMENT_ID, 'model' => 'Document', 'kind' => 'IV']);
        $this->assertSame(1, $receiverQuery->count(), 'The receiver is updated in place, not duplicated.');
        $receiver = $receiverQuery->firstOrFail();
        $this->assertEquals('d628ae1b-f846-4818-a043-fb945ebbfdc1', $receiver->id);
        $this->assertEquals(COMPANY_FIRST, $receiver->contact_id);
        $this->assertEquals('Arhim d.o.o.', $receiver->title);
        $this->assertEquals('Slakova ulica 36', $receiver->street);
        $this->assertEquals('Trebnje', $receiver->city);
        $this->assertEquals('info@arhim.si', $receiver->email);
        $this->assertEquals('041 891 824', $receiver->phone);
        $this->assertEquals('SI56 2420 3901 0691 883', $receiver->iban);

        $issuer = $clients->find()->where(['document_id' => self::DOCUMENT_ID, 'model' => 'Document', 'kind' => 'II'])->firstOrFail();
        $this->assertNull($issuer->contact_id, 'The issuer of an issued document stays unchanged.');

        $document = TableRegistry::getTableLocator()->get('Documents.Documents')->get(self::DOCUMENT_ID);
        $this->assertEquals('This is a test', $document->descript, 'The description stays unchanged.');
    }

    public function testUpdateDocumentSetsIssuerOfReceivedDocument(): void
    {
        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counters->updateAll(['direction' => 'received'], ['id' => self::COUNTER_DOCUMENTS]);

        $personId = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';
        $args = ['id' => self::DOCUMENT_ID, 'contact_id' => $personId, 'project_id' => self::PROJECT_ID];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertEquals('issuer', $result['client']['side']);
        $this->assertEquals(self::PROJECT_ID, $result['project_id']);

        $clients = TableRegistry::getTableLocator()->get('Documents.DocumentsClients');
        $issuer = $clients->find()->where(['document_id' => self::DOCUMENT_ID, 'model' => 'Document', 'kind' => 'II'])->firstOrFail();
        $this->assertEquals($personId, $issuer->contact_id);
        $this->assertEquals('Person Second', $issuer->title);
        $this->assertNull($issuer->street, 'Data the contact lacks is cleared.');

        $receiver = $clients->find()->where(['document_id' => self::DOCUMENT_ID, 'model' => 'Document', 'kind' => 'IV'])->firstOrFail();
        $this->assertNull($receiver->contact_id, 'The receiver of a received document stays unchanged.');
    }

    public function testUpdateDocumentRejectsContactOfAnotherCompany(): void
    {
        $args = ['id' => self::DOCUMENT_ID, 'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43',
            'descript' => 'x'];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $this->assertArrayHasKey('error', $event->getResult());
        $receiver = TableRegistry::getTableLocator()->get('Documents.DocumentsClients')
            ->get('d628ae1b-f846-4818-a043-fb945ebbfdc1');
        $this->assertNull($receiver->contact_id);
        $document = TableRegistry::getTableLocator()->get('Documents.Documents')->get(self::DOCUMENT_ID);
        $this->assertEquals('This is a test', $document->descript, 'Nothing is saved.');
    }

    public function testUpdateDocumentNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000', 'descript' => 'x'];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $this->assertArrayHasKey('error', $event->getResult());
    }

    public function testUpdateDocumentChangesOnlySuppliedHeaderFields(): void
    {
        $documents = TableRegistry::getTableLocator()->get('Documents.Documents');
        $before = $documents->get(self::DOCUMENT_ID);
        $args = ['id' => self::DOCUMENT_ID, 'title' => 'New title', 'dat_issue' => '2026-12-01', 'location' => 'Celje'];
        $event = $this->makeEvent('Documents.update_document', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame('2026-12-01', $result['dat_issue']);
        $after = $documents->get(self::DOCUMENT_ID);
        $this->assertSame('New title', $after->title);
        $this->assertSame('Celje', $after->location);
        $this->assertSame('2026-12-01', $after->dat_issue->format('Y-m-d'));
        $this->assertSame($before->no, $after->no);
        $this->assertSame($before->descript, $after->descript);
    }

    public function testUpdateDocumentRejectsBadDateAndEmptyTitle(): void
    {
        foreach ([['dat_issue' => '2026-02-30'], ['title' => '  ']] as $change) {
            $args = ['id' => self::DOCUMENT_ID] + $change;
            $event = $this->makeEvent('Documents.update_document', $args);
            $this->listener->aiAssistantExecuteTool($event, 'Documents.update_document', $args);
            $this->assertArrayHasKey('error', $event->getResult());
        }
        $this->assertSame(
            'First issued document',
            TableRegistry::getTableLocator()->get('Documents.Documents')->get(self::DOCUMENT_ID)->title,
        );
    }

    // -------------------------------------------------------------------------
    // update_invoice
    // -------------------------------------------------------------------------

    /**
     * Run update_invoice.
     *
     * @param array<string, mixed> $args Arguments.
     * @return array<string, mixed>
     */
    private function updateInvoice(array $args): array
    {
        $event = $this->makeEvent('Documents.update_invoice', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Documents.update_invoice', $args);

        return $event->getResult();
    }

    public function testUpdateInvoiceChangesOnlySuppliedFields(): void
    {
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $before = $invoices->get(self::INVOICE_ISSUED);
        $result = $this->updateInvoice([
            'id' => self::INVOICE_ISSUED,
            'title' => 'Corrected title',
            'dat_expire' => '2015-03-01',
            'pmt_type' => 'si',
            'pmt_module' => '00',
            'pmt_ref' => '2015-1',
            'descript' => 'Note',
            'mode' => 'append',
        ]);
        $this->assertArrayNotHasKey('error', $result, (string)json_encode($result));
        $this->assertSame('2015-03-01', $result['dat_expire']);
        $this->assertStringContainsString('/documents/invoices/view/', $result['view_url']);

        $after = $invoices->get(self::INVOICE_ISSUED);
        $this->assertSame('Corrected title', $after->title);
        $this->assertSame('2015-03-01', $after->dat_expire->format('Y-m-d'));
        $this->assertSame('SI', $after->pmt_type);
        $this->assertSame('2015-1', $after->pmt_ref);
        $this->assertStringEndsWith('Note', (string)$after->descript);
        $this->assertSame($before->no, $after->no);
        $this->assertSame($before->counter_id, $after->counter_id);
        $this->assertSame($before->dat_issue->format('Y-m-d'), $after->dat_issue->format('Y-m-d'));
        $this->assertEquals($before->total, $after->total);
    }

    public function testUpdateInvoiceRejectsInvalidValues(): void
    {
        foreach (
            [
                ['dat_issue' => '15.2.2015'],
                ['dat_expire' => '2015-01-01'],
                ['title' => ''],
                ['pmt_kind' => 99],
                ['pmt_type' => 'XX'],
                ['mode' => 'merge', 'descript' => 'x'],
                ['project_id' => 'no-such-project'],
                [],
            ] as $change
        ) {
            $result = $this->updateInvoice(['id' => self::INVOICE_ISSUED] + $change);
            $this->assertArrayHasKey('error', $result, json_encode($change));
        }
        $this->assertArrayHasKey('error', $this->updateInvoice(['id' => 'no-such-invoice', 'title' => 'x']));
        $this->assertSame(
            'First issued document',
            TableRegistry::getTableLocator()->get('Documents.Invoices')->get(self::INVOICE_ISSUED)->title,
        );
    }

    public function testConfirmedOrSignedInvoiceAcceptsOnlyNotesAndProject(): void
    {
        $locator = TableRegistry::getTableLocator();
        $confirmations = $locator->get('Documents.InvoicesTaxConfirmations');
        $confirmations->saveOrFail($confirmations->newEntity(
            ['invoice_id' => self::INVOICE_ISSUED, 'eor' => 'abcd-1234'],
            ['accessibleFields' => ['*' => true]],
        ));

        $refused = $this->updateInvoice(['id' => self::INVOICE_ISSUED, 'dat_issue' => '2015-02-09', 'descript' => 'x']);
        $this->assertStringContainsString('confirmed by the tax authority', $refused['error']);
        $this->assertStringContainsString('dat_issue', $refused['error']);
        $this->assertSame('2015-02-08', $locator->get('Documents.Invoices')->get(self::INVOICE_ISSUED)
            ->dat_issue->format('Y-m-d'));

        $allowed = $this->updateInvoice([
            'id' => self::INVOICE_ISSUED,
            'descript' => 'Paid in cash',
            'project_id' => self::PROJECT_ID,
        ]);
        $this->assertArrayNotHasKey('error', $allowed);
        $this->assertSame(self::PROJECT_ID, $allowed['project_id']);
        $updated = $locator->get('Documents.Invoices')->get(self::INVOICE_ISSUED);
        $this->assertSame('Paid in cash', $updated->internal_note);
        $this->assertNotSame('Paid in cash', $updated->descript);

        $locator->get('Documents.Invoices')->updateAll(['signed' => '<sig/>'], ['id' => self::INVOICE_RECEIVED]);
        $signed = $this->updateInvoice(['id' => self::INVOICE_RECEIVED, 'title' => 'x']);
        $this->assertStringContainsString('signed', $signed['error']);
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
        $this->assertArrayHasKey('id', $result, json_encode($result));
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
        $args = ['id' => self::TRAVEL_ORDER_WAITING, 'action' => 'process',
            'authorized' => true, 'revision' => 0, 'basis' => 'Policy',
        ];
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
            $this->assertArrayNotHasKey('error', $result, $search . ': ' . json_encode($result, JSON_THROW_ON_ERROR));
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

    private function runTool(string $name, array $args): mixed
    {
        $event = new Event('App.AIAssistant.executeTool', null, [$name, $args, $this->user]);
        $this->listener->aiAssistantExecuteTool($event, $name, $args);

        return $event->getResult();
    }

    public function testTaxOnlyCreationSetsGross(): void
    {
        $result = $this->runTool('Documents.create_invoice', [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED, 'title' => 'Review', 'dat_issue' => '2026-03-15',
            'taxes' => [['vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c', 'vat_percent' => 22, 'base' => 500]],
        ]);
        $this->assertArrayHasKey('id', $result);
        $saved = TableRegistry::getTableLocator()->get('Documents.Invoices')->get($result['id']);
        $this->assertEquals(500, $saved->net_total);
        $this->assertEquals(610, $saved->total);
    }

    public function testFailedCreationDoesNotAdvanceCounter(): void
    {
        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $before = $counters->get(self::COUNTER_INVOICES_RECEIVED)->counter;
        $result = $this->runTool('Documents.create_invoice', [
            'counter_id' => self::COUNTER_INVOICES_RECEIVED, 'title' => '', 'dat_issue' => '2026-03-15',
        ]);
        $this->assertArrayHasKey('error', $result);
        $this->assertSame($before, $counters->get(self::COUNTER_INVOICES_RECEIVED)->counter);
    }

    public function testRemovingLastLineClearsBalance(): void
    {
        $locator = TableRegistry::getTableLocator();
        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        $taxes = $locator->get('Documents.InvoicesTaxes');
        $taxes->saveOrFail($taxes->newEntity(['invoice_id' => $id, 'base' => 290, 'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c', 'vat_percent' => 22]));
        $result = $this->runTool('Documents.delete_invoice_item', ['id' => 1]);
        $this->assertArrayNotHasKey('error', $result);
        $this->assertEquals(0, $locator->get('Documents.Invoices')->get($id)->total);
    }
}
