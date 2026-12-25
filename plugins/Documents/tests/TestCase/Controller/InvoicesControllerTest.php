<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\Event\EventList;
use Cake\Event\EventManager;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Cake\Utility\Text;
use Documents\Lib\EslogImport;
use Documents\Model\Entity\InvoicesItem;
use Laminas\Diactoros\UploadedFile;
use const UPLOAD_ERR_OK;

/**
 * Documents\Controller\InvoicesController Test Case
 */
class InvoicesControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    public array $fixtures = [
        'Users' => 'app.Users',
        'Attachments' => 'app.Attachments',
        'Contacts' => 'plugin.Crm.Contacts',
        'ContactsAddresses' => 'plugin.Crm.ContactsAddresses',
        'ContactsAccounts' => 'plugin.Crm.ContactsAccounts',
        'Documents' => 'plugin.Documents.Documents',
        'Invoices' => 'plugin.Documents.Invoices',
        'DocumentsCounters' => 'plugin.Documents.DocumentsCounters',
        'DocumentsLinks' => 'plugin.Documents.DocumentsLinks',
        'InvoicesItems' => 'plugin.Documents.InvoicesItems',
        'InvoicesTaxes' => 'plugin.Documents.InvoicesTaxes',
        'DocumentsClients' => 'plugin.Documents.DocumentsClients',
        'Vats' => 'plugin.Documents.Vats',
        'Items' => 'plugin.Documents.Items',
        'Expenses' => 'plugin.Expenses.Expenses',
        'Payments' => 'plugin.Expenses.Payments',
        'PaymentsExpenses' => 'plugin.Expenses.PaymentsExpenses',
        'PaymentsAccounts' => 'plugin.Expenses.PaymentsAccounts',
        'Projects' => 'plugin.Projects.Projects',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->configRequest([
            'environment' => [
                'SERVER_NAME' => 'localhost',
            ],
        ]);

        TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->updateAll(['owner_id' => COMPANY_FIRST], ['id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89']);
        EventManager::instance()->setEventList(new EventList());
    }

    private function login($userId)
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);
        $this->session(['Auth' => $user]);
    }

    /**
     * Test index method
     *
     * @return void
     */
    public function testIndex()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/documents/invoices/index');
        $this->assertResponseOk();
    }

    /**
     * Test index search method
     *
     * @return void
     */
    public function testIndexSearch()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/documents/invoices/index?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc88&search=test');
        $this->assertResponseOk();
    }

    /**
     * Regression test: InvoicesController::list() must not break for non-admin
     * users. InvoicesTablePolicy::scopeIndex() joins documents_counters_users
     * (aliased 'c', which also has a counter_id column) for non-admin users, and
     * the counters subquery's distinct()/select() must qualify counter_id with
     * the Invoices alias, otherwise MySQL raises
     * "Column 'counter_id' in GROUP BY is ambiguous".
     *
     * @return void
     */
    public function testListNonAdmin()
    {
        $this->login(USER_COMMON);

        $source = urlencode('/crm/contacts/view/49a90cfe-fda4-49ca-b7ec-ca50783b5a43');
        $this->get('/documents/invoices/list.aht?source=' . $source);
        $this->assertResponseOk();
    }

    /**
     * Test view method
     *
     * @return void
     */
    public function testView()
    {
        // Set session data
        $this->login(USER_ADMIN);
        $this->get('/documents/invoices/view/d0d59a31-6de7-4eb4-8230-ca09113a7fe5');
        $this->assertResponseOk();
    }

    /**
     * Test add method
     *
     * * ..\..\vendor\bin\phpunit --filter testAddIssued tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testAddIssued()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counter = $counters->get('1d53bc5b-de2d-4e85-b13b-81b39a97fc89');

        $data = [
            'id' => '',
            'owner_id' => COMPANY_FIRST,
            'user_id' => USER_ADMIN,
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89',
            'doc_type' => 'IV',

            'title' => 'Totally new document',
            'descript' => 'Payment details etc',
            'dat_issue' => '2015-02-08',
            'dat_service' => '2015-02-08',
            'dat_expire' => '2015-02-16',
            'dat_approval' => null,

            'pmt_kind' => 0,
            'pmt_sepa_type' => 'OTHR',
            'pmt_type' => 'SI',
            'pmt_module' => '00',
            'pmt_ref' => '02',
            'pmt_descript' => 'New document',

            'location' => 'Ljubljana',

            'invoices_items' => [
                // and new item
                [
                    'id' => null,
                    'invoice_id' => null,
                    'item_id' => null,
                    'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c',
                    'vat_descript' => '22 %',
                    'vat_percent' => 22,
                    'descript' => 'Hrup\' 13 SE',
                    'qty' => 2,
                    'unit' => 'pcs',
                    'price' => 100,
                    'discount' => 30,
                ],
            ],
            'buyer' => [
                'id' => null,
                'document_id' => null,
                'title' => 'SomeCompany ltd',
            ],
            'receiver' => [
                'id' => null,
                'document_id' => null,
                'title' => 'SomeCompany ltd',
            ],
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->setUnlockedFields(['invoices_items', 'buyer', 'receiver']);

        $this->post('/documents/invoices/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices
            ->find()
            ->contain(['InvoicesItems'])
            ->where(['counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89'])
            ->orderBy(['created DESC'])->first();

        $this->assertRedirect(['action' => 'view', $invoice->id]);

        $this->assertEquals('Totally new document', $invoice->title);
        $this->assertEquals($counter->counter + 1, $invoice->counter);
        $this->assertEquals(1, count($invoice->invoices_items));
        $this->assertEquals(100 * 0.7 * 2, $invoice->net_total);
        $this->assertEquals(round((100 * 0.7 * 2) * 1.22, 2), $invoice->total);

        // test if counter increases
        $newCounter = $counters->get('1d53bc5b-de2d-4e85-b13b-81b39a97fc89');
        $this->assertEquals($counter->counter + 1, $newCounter->counter);

        // test attached clients
        $Contacts = TableRegistry::getTableLocator()->get('Documents.DocumentsClients');
        $buyer = $Contacts
            ->find()
            ->where(['document_id' => $invoice->id, 'DocumentsClients.kind' => 'BY'])
            ->first();

        $this->assertFalse(empty($buyer));
        $this->assertTextEquals('SomeCompany ltd', $buyer->title);

        $seller = $Contacts
            ->find()
            ->where(['document_id' => $invoice->id, 'DocumentsClients.kind' => 'II'])
            ->first();
        $this->assertFalse(empty($seller));
        $this->assertTextEquals('Arhim d.o.o.', $seller->title);
    }

    /**
     * Test add from ArhintScan
     *
     * * ..\..\vendor\bin\phpunit --filter testAddArhintScan tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testAddArhintScan()
    {
        // External program has to send a valid header
        $this->configRequest([
            'headers' => ['Lil-Scan' => 'Valid'],
        ]);
        // Set session data
        $this->login(USER_ADMIN);

        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counter = $counters->get('1d53bc5b-de2d-4e85-b13b-81b39a97fc89');

        $jpgSource = TMP . 'scan_' . uniqid() . '.jpg';
        file_put_contents($jpgSource, 'fake-jpeg-bytes');
        $jpgAttachment = new UploadedFile(
            $jpgSource,
            (int)filesize($jpgSource),
            UPLOAD_ERR_OK,
            'sunset.jpg',
            'image/jpg',
        );
        Configure::write('App.uploadFolder', TMP);

        $data = [
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89',
            'title' => 'Uploaded Document',
            'dat_issue' => '2020-05-31',
            'attachments' => [
                0 => [
                    'model' => 'Invoice',
                    'filename' => $jpgAttachment,
                ],
            ],
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        // Start from a clean upload folder so the persisted filename is deterministic.
        $invoiceFolder = TMP . 'Invoice' . DS;
        array_map('unlink', glob($invoiceFolder . 'sunset*.jpg') ?: []);

        $this->post('/documents/invoices/edit', $data);

        $this->assertResponseSuccess();
        $this->assertContentType('application/json');
        $this->assertResponseContains('{"document":{');

        //dd((string)$this->_response->getBody());

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices
            ->find()
            ->contain(['InvoicesItems'])
            ->where(['counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89'])
            ->orderBy(['created DESC'])->first();

        $this->assertEquals('Uploaded Document', $invoice->title);
        $this->assertEquals($counter->counter + 1, $invoice->counter);

        // test if counter increases
        $newCounter = $counters->get('1d53bc5b-de2d-4e85-b13b-81b39a97fc89');
        $this->assertEquals($counter->counter + 1, $newCounter->counter);

        $this->assertEventFired('Model.beforeSave');

        // The scanned/uploaded file is persisted to the upload folder by AttachmentsTable.
        $dest = Configure::read('App.uploadFolder') . 'Invoice' . DS . 'sunset.jpg';
        try {
            $this->assertFileExists($dest);

            $Attachments = TableRegistry::getTableLocator()->get('Attachments');
            $attachment = $Attachments->find()
                ->where(['model' => 'Invoice', 'foreign_id' => $invoice->id])
                ->first();
            $this->assertNotNull($attachment, 'The scanned file should be attached to the invoice');
            $this->assertSame('sunset.jpg', $attachment->filename);
        } finally {
            if (file_exists($dest)) {
                unlink($dest);
            }
        }
    }

    /**
     * Test adding an invoice with an attachment through the normal edit form (FormProtection on).
     *
     * @return void
     */
    public function testAddInvoiceWithAttachment()
    {
        $this->login(USER_ADMIN);
        Configure::write('App.uploadFolder', TMP);

        $source = TMP . 'formscan_' . uniqid() . '.pdf';
        file_put_contents($source, '%PDF-1.4 attached via form');
        $upload = new UploadedFile($source, (int)filesize($source), UPLOAD_ERR_OK, 'scan.pdf', 'application/pdf');

        $invoiceFolder = TMP . 'Invoice' . DS;
        array_map('unlink', glob($invoiceFolder . 'scan*.pdf') ?: []);

        $data = [
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89',
            'title' => 'With attachment',
            'dat_issue' => '2026-06-28',
            'attachments' => [
                0 => ['model' => 'Invoice', 'filename' => $upload],
            ],
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->setUnlockedFields(['attachments']);

        $dest = $invoiceFolder . 'scan.pdf';
        try {
            $this->post('/documents/invoices/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);
            $this->assertResponseSuccess();

            $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
            $invoice = $Invoices->find()
                ->where(['counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89', 'title' => 'With attachment'])
                ->orderBy(['created DESC'])
                ->first();
            $this->assertNotNull($invoice, 'Invoice should have been saved');

            $Attachments = TableRegistry::getTableLocator()->get('Attachments');
            $attachment = $Attachments->find()
                ->where(['model' => 'Invoice', 'foreign_id' => $invoice->id])
                ->first();
            $this->assertNotNull($attachment, 'The uploaded file should be attached to the invoice');
            $this->assertSame('scan.pdf', $attachment->filename);
            $this->assertFileExists($dest);
        } finally {
            foreach ([$dest, $source] as $f) {
                if (file_exists($f)) {
                    unlink($f);
                }
            }
        }
    }

    /**
     * Test edit received document method
     *
     * ..\..\vendor\bin\phpunit --filter testEditReceived tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testEditReceived()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $data = [
            'id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5',
            'owner_id' => COMPANY_FIRST,
            'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43',
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc88',
            'kind' => 'IV',
            'counter' => 1,
            'no' => 'R-cust-012',
            'title' => 'First received document',
            'descript' => 'Usually empty in received documents',
            'dat_issue' => '2015-02-08',
            'dat_service' => '2015-02-08',
            'dat_expire' => '2015-02-16',
            'dat_approval' => null,
            'total' => 146.4,
            'pmt_type' => 'SI',
            'pmt_module' => '12',
            'pmt_ref' => '0000002026023',
            'invoices_taxes' => [
                [
                    'id' => 1,
                    'invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5',
                    'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c',
                    'base' => 120,
                ],
            ],
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->setUnlockedFields(['invoices_taxes']);

        $this->post('/documents/invoices/edit/d0d59a31-6de7-4eb4-8230-ca09113a7fe5?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc88', $data);
        $this->assertRedirect(['action' => 'view', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5']);

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe5');

        $this->assertEquals(120, $invoice->net_total);
        $this->assertEquals(round(120 * 1.22, 2), $invoice->total);
    }

    /**
     * Test edit taxes in received invoice
     *
     * ..\..\vendor\bin\phpunit --filter testEditReceivedReceivedTaxes tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testEdit2ReceivedInvoicesTaxes()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $data = [
            'id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5',
            'owner_id' => COMPANY_FIRST,
            //'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43',
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc88',
            'kind' => 'IV',
            'counter' => 1,
            'no' => 'R-cust-012',
            'title' => 'First received document',
            'descript' => 'Usually empty in received documents',
            'dat_issue' => '2015-02-08',
            'dat_service' => '2015-02-08',
            'dat_expire' => '2015-02-16',
            'dat_approval' => null,
            'total' => 132.95,
            'pmt_type' => 'SI',
            'pmt_module' => '12',
            'pmt_ref' => '0000002026023',
            'invoices_taxes' => [
                /*
                // delete this item
                [
                    'id' => 1,
                    'document_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5',
                    'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c',
                    'base' => 120,
                ],*/
                // and add two new items
                [
                    'id' => null,
                    'invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5',
                    'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c',
                    'vat_title' => 'DDV 22%',
                    'vat_percent' => 22,
                    'base' => 100,
                ],
                [
                    'id' => null,
                    'invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5',
                    'vat_id' => 'e0ef11f0-0d75-4731-a147-9efaf4462e93',
                    'vat_title' => 'DDV 9.5%',
                    'vat_percent' => 9.5,
                    'base' => 10,
                ],
            ],
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->setUnlockedFields(['invoices_taxes']);

        $this->post('/documents/invoices/edit/d0d59a31-6de7-4eb4-8230-ca09113a7fe5?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc88', $data);

        //var_dump($this->_response);
        $this->assertRedirect(['action' => 'view', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5']);

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe5', contain: ['InvoicesTaxes']);

        $this->assertEquals(2, count($invoice->invoices_taxes));
        $this->assertEquals(110, $invoice->net_total);
        $this->assertEquals(round(100 * 1.22 + 10 * 1.095, 2), $invoice->total);

        //$taxes = TableRegistry::getTableLocator()->get('Documents.InvoicesTaxes');
        //$taxExist = $taxes->exists(['id' => 1]);
        //$this->assertFalse($taxExist);
    }

    /**
     * Test edit items in issued document
     *
     * ..\..\vendor\bin\phpunit --filter testEditIssedDocumentWithItems tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testEditIssedDocumentWithItems()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $data = [
            'id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6',
            'owner_id' => COMPANY_FIRST,
            'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43',
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89',
            'counter' => 1,
            'no' => 'ISU-01',
            'title' => 'First issued document',
            'descript' => 'Payment details etc',
            'dat_issue' => '2015-02-08',
            'dat_service' => '2015-02-08',
            'dat_expire' => '2015-02-16',
            'dat_approval' => null,
            'pmt_type' => 'SI',
            'pmt_module' => '00',
            'pmt_ref' => '01',
            'invoices_items' => [
                // edit items price
                [
                    'id' => 1,
                    'invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6',
                    'item_id' => null,
                    'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c',
                    'vat_title' => 'DDV 22%',
                    'vat_percent' => 22,
                    'descript' => 'Hrup\' 13',
                    'qty' => 1,
                    'unit' => 'pcs',
                    'price' => 300,
                    'discount' => 0,
                ],
                // and new item
                [
                    'id' => null,
                    'invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6',
                    'item_id' => null,
                    'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c',
                    'vat_title' => 'DDV 22%',
                    'vat_percent' => 22,
                    'descript' => 'Hrup\' 13 SE',
                    'qty' => 2,
                    'unit' => 'pcs',
                    'price' => 100,
                    'discount' => 10,
                ],
            ],
        ];

        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->setUnlockedFields(['invoices_items']);

        $this->post('/documents/invoices/edit/d0d59a31-6de7-4eb4-8230-ca09113a7fe6?filter%5Bcounter%5D=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);
        $this->assertRedirect(['action' => 'view', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6']);

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe6', contain: ['InvoicesItems']);

        $this->assertEquals(2, count($invoice->invoices_items));
        $this->assertEquals(300 + 100 * 0.9 * 2, $invoice->net_total);
        $this->assertEquals(round((300 + 100 * 0.9 * 2) * 1.22, 2), $invoice->total);
    }

    /**
     * Test edit items in issued document with delete
     *
     * ..\..\vendor\bin\phpunit --filter testEditIssedDocumentWithItemsDelete tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testEditIssedDocumentWithItemsDelete()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $data = [
            'id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6',
            'owner_id' => COMPANY_FIRST,
            'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43',
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89',
            'counter' => 1,
            'no' => 'ISU-01',
            'title' => 'First issued document',
            'descript' => 'Payment details etc',
            'dat_issue' => '2015-02-08',
            'dat_service' => '2015-02-08',
            'dat_expire' => '2015-02-16',
            'dat_approval' => null,
            'pmt_type' => 'SI',
            'pmt_module' => '00',
            'pmt_ref' => '01',
            'invoices_items' => [
                // delete this item
                /*[
                    'id' => 1,
                    'document_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6',
                    'item_id' => null,
                    'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c',
                    'descript' => 'Hrup\' 13',
                    'qty' => 1,
                    'unit' => 'pcs',
                    'price' => 300,
                    'discount' => 0,
                ],*/
                // and new item
                [
                    'id' => null,
                    'invoice_id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6',
                    'item_id' => null,
                    'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c',
                    'vat_title' => 'DDV 22%',
                    'vat_percent' => 22,
                    'descript' => 'Hrup\' 13 SE',
                    'qty' => 2,
                    'unit' => 'pcs',
                    'price' => 100,
                    'discount' => 10,
                ],
            ],
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->setUnlockedFields(['invoices_items']);

        $this->post('/documents/invoices/edit/d0d59a31-6de7-4eb4-8230-ca09113a7fe6?filter%5Bcounter%5D=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);
        $this->assertRedirect(['action' => 'view', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6']);

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe6', contain: ['InvoicesItems']);

        $this->assertEquals(1, count($invoice->invoices_items));
        $this->assertEquals(100 * 0.9 * 2, $invoice->net_total);
        $this->assertEquals(round((100 * 0.9 * 2) * 1.22, 2), $invoice->total);

        //$items = TableRegistry::getTableLocator()->get('Documents.DocumentsItems');
        //$deletedItem = $items->exists(['id' => 1]);
        //$this->assertFalse($deletedItem);
    }

    /**
     * Test edit document layouts only
     *
     * ..\..\vendor\bin\phpunit --filter testEditLayouts tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testEditLayouts()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe6', contain: ['InvoicesItems']);

        $this->assertEquals(1, count($invoice->invoices_items));
        $this->assertEquals(290, $invoice->net_total);
        $this->assertEquals(353.8, $invoice->total);

        $data = [
            'id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6',
            'tpl_header_id' => 'a08d3c00-7443-40e0-ac62-0caca1747e24',
            'tpl_body_id' => '',
            'tpl_footer_id' => '',
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/invoices/edit/d0d59a31-6de7-4eb4-8230-ca09113a7fe6', $data);
        $this->assertRedirect(['action' => 'view', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6']);

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe6', contain: ['InvoicesItems']);

        $this->assertEquals(1, count($invoice->invoices_items));
        $this->assertEquals(290, $invoice->net_total);
        $this->assertEquals(353.8, $invoice->total);

        // received
        $data = [
            'id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5',
            'tpl_header_id' => 'a08d3c00-7443-40e0-ac62-0caca1747e24',
            'tpl_body_id' => '',
            'tpl_footer_id' => '',
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/invoices/edit/d0d59a31-6de7-4eb4-8230-ca09113a7fe5', $data);
        $this->assertRedirect(['action' => 'view', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5']);

        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $Invoices->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe5', contain: ['InvoicesTaxes']);

        $this->assertEquals(1, count($invoice->invoices_taxes));
        $this->assertEquals(1, $invoice->invoices_taxes[0]->id);
    }

    /**
     * Test delete method
     *
     * @return void
     */
    public function testDelete()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post('/documents/invoices/delete/d0d59a31-6de7-4eb4-8230-ca09113a7fe5');
        $this->assertRedirect(['action' => 'index', '?' => ['counter' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc88']]);
    }

    /**
     * Test import GET - shows the single upload form.
     *
     * @return void
     */
    public function testImportGet()
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/invoices/import?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89');
        $this->assertResponseOk();
        $this->assertResponseContains(h(__d('documents', 'Import Invoice')));
        $this->assertResponseContains('import_file');
    }

    /**
     * Test import without counter parameter redirects.
     *
     * @return void
     */
    public function testImportWithoutCounter()
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/invoices/import');
        $this->assertRedirect(['action' => 'index']);
    }

    /**
     * Test import POST without file shows error.
     *
     * @return void
     */
    public function testImportPostWithoutFile()
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/invoices/import?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', []);
        $this->assertResponseSuccess();
        $this->assertResponseContains(h(__d('documents', 'Please select an XML or PDF file to upload.')));
    }

    /**
     * Test import POST with valid XML whose client is missing shows the new-client prompt.
     *
     * @return void
     */
    public function testImportPostValidXmlMissingClient()
    {
        $this->login(USER_ADMIN);

        // The test XML buyer tax_no SI98765432 is not present in the Contacts
        // fixture, so the controller should render the "new client" prompt.
        $xmlPath = dirname(__DIR__) . DS . 'Controller' . DS . 'data' . DS . 'testInvoice_eslog20.xml';
        $this->assertFileExists($xmlPath, 'Test XML file should exist');

        $data = [
            'import_file' => new UploadedFile(
                $xmlPath,
                (int)filesize($xmlPath),
                UPLOAD_ERR_OK,
                'test_invoice.xml',
                'application/xml',
            ),
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/invoices/import?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);

        $this->assertResponseOk();
        $this->assertResponseContains(h(__d('documents', 'New Client Required')));
        $this->assertResponseContains('SI98765432');
    }

    /**
     * Test import POST with valid XML and an existing client redirects to edit.
     *
     * @return void
     */
    public function testImportPostValidXmlExistingClient()
    {
        $this->login(USER_ADMIN);

        // Insert a contact for the current company matching the XML buyer tax_no
        // so the import skips the new-client prompt and redirects straight to edit.
        $Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $contact = $Contacts->newEntity([
            'owner_id' => COMPANY_FIRST,
            'kind' => 'C',
            'title' => 'Test Client d.o.o.',
            'tax_no' => 'SI98765432',
            'tax_status' => 1,
        ], ['validate' => false]);
        $Contacts->saveOrFail($contact, ['checkRules' => false]);

        $xmlPath = dirname(__DIR__) . DS . 'Controller' . DS . 'data' . DS . 'testInvoice_eslog20.xml';

        $data = [
            'import_file' => new UploadedFile(
                $xmlPath,
                (int)filesize($xmlPath),
                UPLOAD_ERR_OK,
                'test_invoice.xml',
                'application/xml',
            ),
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/invoices/import?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);

        $this->assertRedirectContains('fc89&importFromEslog=');
    }

    /**
     * Test that edit() applies imported eSlog data to the document as proper entities.
     *
     * @return void
     */
    public function testEditAppliesImportedEslogData()
    {
        $this->login(USER_ADMIN);

        // Parse the sample invoice and seed the session as the import action would.
        $xmlPath = dirname(__DIR__) . DS . 'Controller' . DS . 'data' . DS . 'testInvoice_eslog20.xml';
        $xmlContent = file_get_contents($xmlPath);
        $this->assertNotFalse($xmlContent);
        $parsed = (new EslogImport())->parse($xmlContent);
        $this->assertNotNull($parsed);
        $this->seedImport($parsed, ['name' => 'Racun1.pdf']);

        $this->get('/documents/invoices/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89&importFromEslog=' . self::IMPORT_TOKEN);
        $this->assertResponseOk();

        // The pending PDF is shown by name with a remove option, not as an empty file input.
        $this->assertResponseContains('Racun1.pdf');
        $this->assertResponseContains('remove_import_pdf');
        $this->assertResponseNotContains('attachments[0][filename]');

        /** @var \Documents\Model\Entity\Invoice $document */
        $document = $this->viewVariable('document');
        $this->assertSame('TEST-2025-001', $document->no);
        $this->assertSame('Web development project', $document->title);

        // Items must be marshalled as entities so the edit template can read them as objects.
        $this->assertCount(2, $document->invoices_items);
        $this->assertInstanceOf(
            InvoicesItem::class,
            $document->invoices_items[0],
            'Imported items must be entities, not plain arrays',
        );
        $this->assertSame('Web development services', $document->invoices_items[0]->descript);
        $this->assertEquals(10.0, $document->invoices_items[0]->qty);
        $this->assertEquals(50.0, $document->invoices_items[0]->price);

        // Tax breakdown is grouped by VAT rate (both items are 22%).
        $this->assertCount(1, $document->invoices_taxes);
        $this->assertEquals(22.0, $document->invoices_taxes[0]->vat_percent);
        $this->assertEquals(600.0, $document->invoices_taxes[0]->base);
    }

    /**
     * Test that edit() links the imported buyer to an existing contact by tax number.
     *
     * @return void
     */
    public function testEditAppliesImportedEslogDataLinksExistingContactByTaxNo()
    {
        $this->login(USER_ADMIN);

        // Insert a contact for the current company matching the XML buyer tax_no.
        $Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $contact = $Contacts->newEntity([
            'owner_id' => COMPANY_FIRST,
            'kind' => 'C',
            'title' => 'Test Client d.o.o.',
            'tax_no' => 'SI98765432',
            'tax_status' => 1,
        ], ['validate' => false]);
        $Contacts->saveOrFail($contact, ['checkRules' => false]);

        $xmlPath = dirname(__DIR__) . DS . 'Controller' . DS . 'data' . DS . 'testInvoice_eslog20.xml';
        $xmlContent = file_get_contents($xmlPath);
        $this->assertNotFalse($xmlContent);
        $parsed = (new EslogImport())->parse($xmlContent);
        $this->assertNotNull($parsed);
        $this->seedImport($parsed);

        $this->get('/documents/invoices/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89&importFromEslog=' . self::IMPORT_TOKEN);
        $this->assertResponseOk();

        /** @var \Documents\Model\Entity\Invoice $document */
        $document = $this->viewVariable('document');

        // The XML buyer's tax number (SI98765432) matches the seeded contact above.
        $this->assertSame($contact->id, $document->buyer->contact_id);
        $this->assertSame($contact->id, $document->receiver->contact_id);

        // The XML issuer's tax number (SI55736645) matches the fixture's own company contact.
        $this->assertSame(COMPANY_FIRST, $document->issuer->contact_id);
    }

    /**
     * Test import with invalid XML (valid extension) shows validation errors.
     *
     * @return void
     */
    public function testImportPostInvalidXml()
    {
        $this->login(USER_ADMIN);

        // Create a temp file with invalid XML content
        $tmpFile = TMP . 'invalid_test.xml';
        file_put_contents($tmpFile, '<invalid xml content');

        try {
            $data = [
                'import_file' => [
                    'name' => 'invalid.xml',
                    'type' => 'application/xml',
                    'tmp_name' => $tmpFile,
                    'error' => UPLOAD_ERR_OK,
                    'size' => filesize($tmpFile),
                ],
            ];

            $this->enableSecurityToken();
            $this->enableCsrfToken();

            $this->post('/documents/invoices/import?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);

            $this->assertResponseSuccess();
            $this->assertResponseContains(h(__d('documents', 'The uploaded XML is not a valid eSlog 2.0 invoice.')));
        } finally {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    /**
     * Test import POST with an unsupported file type shows the extension error.
     *
     * @return void
     */
    public function testImportPostUnsupportedFile()
    {
        $this->login(USER_ADMIN);

        $tmpFile = TMP . 'test_document.txt';
        file_put_contents($tmpFile, 'just text, neither xml nor pdf');

        try {
            $data = [
                'import_file' => [
                    'name' => 'document.txt',
                    'type' => 'text/plain',
                    'tmp_name' => $tmpFile,
                    'error' => UPLOAD_ERR_OK,
                    'size' => filesize($tmpFile),
                ],
            ];

            $this->enableSecurityToken();
            $this->enableCsrfToken();

            $this->post('/documents/invoices/import?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);

            $this->assertResponseSuccess();
            $this->assertResponseContains(h(__d('documents', 'Please upload an eSlog XML or a PDF file.')));
        } finally {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    /**
     * Test that a PDF stashed by the import flow is attached to the invoice on its first save.
     *
     * @return void
     */
    public function testEditAttachesImportedPdf()
    {
        $this->login(USER_ADMIN);
        Configure::write('App.uploadFolder', TMP);

        // Seed a pending imported PDF, as the import form would.
        $importDir = TMP . 'import_pdf' . DS;
        if (!is_dir($importDir)) {
            mkdir($importDir, 0775, true);
        }
        $pdfPath = $importDir . 'ctrl_' . uniqid() . '.pdf';
        file_put_contents($pdfPath, '%PDF-1.4 imported invoice');
        $this->seedImport([], ['path' => $pdfPath, 'name' => 'racun.pdf']);

        $data = [
            'import_token' => self::IMPORT_TOKEN,
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89',
            'title' => 'Imported via PDF',
            'dat_issue' => '2026-06-28',
        ];
        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $dest = TMP . 'Invoice' . DS . 'racun.pdf';
        try {
            $this->post('/documents/invoices/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);
            $this->assertResponseSuccess();

            $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
            $invoice = $Invoices->find()
                ->where(['counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89', 'title' => 'Imported via PDF'])
                ->orderBy(['created DESC'])
                ->first();
            $this->assertNotNull($invoice, 'Invoice should have been saved');

            $Attachments = TableRegistry::getTableLocator()->get('Attachments');
            $attachment = $Attachments->find()
                ->where(['model' => 'Invoice', 'foreign_id' => $invoice->id])
                ->first();
            $this->assertNotNull($attachment, 'The imported PDF should be attached to the invoice');
            $this->assertSame('racun.pdf', $attachment->filename);
            $this->assertSame('application/pdf', $attachment->mimetype);

            // The temp file was moved into the upload folder.
            $this->assertFileExists($dest);
            $this->assertFileDoesNotExist($pdfPath);
        } finally {
            foreach ([$dest, $pdfPath] as $f) {
                if (file_exists($f)) {
                    unlink($f);
                }
            }
        }
    }

    /**
     * Test that checking "remove" discards the pending imported PDF instead of attaching it.
     *
     * @return void
     */
    public function testEditRemovesImportedPdf()
    {
        $this->login(USER_ADMIN);
        Configure::write('App.uploadFolder', TMP);

        $importDir = TMP . 'import_pdf' . DS;
        if (!is_dir($importDir)) {
            mkdir($importDir, 0775, true);
        }
        $pdfPath = $importDir . 'remove_' . uniqid() . '.pdf';
        file_put_contents($pdfPath, '%PDF-1.4 to be removed');
        $this->seedImport([], ['path' => $pdfPath, 'name' => 'racun.pdf']);

        $data = [
            'import_token' => self::IMPORT_TOKEN,
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89',
            'title' => 'Imported but PDF removed',
            'dat_issue' => '2026-06-28',
            'remove_import_pdf' => '1',
        ];
        $this->enableSecurityToken();
        $this->enableCsrfToken();

        try {
            $this->post('/documents/invoices/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $data);
            $this->assertResponseSuccess();

            $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
            $invoice = $Invoices->find()
                ->where(['counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89', 'title' => 'Imported but PDF removed'])
                ->orderBy(['created DESC'])
                ->first();
            $this->assertNotNull($invoice, 'Invoice should have been saved');

            $Attachments = TableRegistry::getTableLocator()->get('Attachments');
            $count = $Attachments->find()
                ->where(['model' => 'Invoice', 'foreign_id' => $invoice->id])
                ->count();
            $this->assertSame(0, $count, 'Removed PDF must not be attached');

            // The pending temp file is discarded.
            $this->assertFileDoesNotExist($pdfPath);
        } finally {
            if (file_exists($pdfPath)) {
                unlink($pdfPath);
            }
        }
    }

    /**
     * Test that payment reference fields are not edited on issued documents
     *
     * @return void
     */
    public function testEditPaymentReferenceFields()
    {
        $this->login(USER_ADMIN);
        $reverseChargeField = '~<legend>' . preg_quote(__d('documents', 'Payment'), '~') .
            '</legend>(?:(?!</fieldset>).)*<input[^>]*id="invoice-inversed-tax"~s';

        // a new issued document gets its reference from the counter on save
        $this->get('/documents/invoices/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89');
        $this->assertResponseOk();
        $this->assertResponseNotContains('name="pmt_type"');
        $this->assertMatchesRegularExpression($reverseChargeField, (string)$this->_response->getBody());
        $this->assertResponseNotContains('name="pmt_module"');
        $this->assertResponseNotContains('name="pmt_ref"');

        // a saved issued document shows the reference it has
        $this->get('/documents/invoices/edit/d0d59a31-6de7-4eb4-8230-ca09113a7fe6');
        $this->assertResponseOk();
        $this->assertResponseNotContains('name="pmt_ref"');
        $this->assertResponseContains('SI00 01');

        // a received document keeps the fields, its reference is the issuer\'s
        $this->get('/documents/invoices/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc88');
        $this->assertResponseOk();
        $this->assertMatchesRegularExpression($reverseChargeField, (string)$this->_response->getBody());
        $this->assertResponseContains('id="invoice-total"');
        $this->assertResponseContains('name="pmt_type"');
        $this->assertResponseContains('name="pmt_module"');
        $this->assertResponseContains('name="pmt_ref"');
    }

    /**
     * Test that the document view shows the payment reference
     *
     * @return void
     */
    public function testViewShowsPaymentReference()
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/invoices/view/d0d59a31-6de7-4eb4-8230-ca09113a7fe6');
        $this->assertResponseOk();
        $this->assertResponseContains('SI00 01');
    }

    /**
     * The view must not break when a linked invoice has no title.
     *
     * @return void
     */
    public function testViewWithLinkedInvoiceWithoutTitle()
    {
        $this->login(USER_ADMIN);

        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5';
        $otherId = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        TableRegistry::getTableLocator()->get('Documents.Invoices')
            ->updateAll(['title' => null, 'no' => 'LINK-001'], ['id' => $otherId]);
        $this->assertNotFalse(
            TableRegistry::getTableLocator()->get('Documents.DocumentsLinks')->two('Invoice', $id, 'Invoice', $otherId),
        );

        $this->get('/documents/invoices/view/' . $id);
        $this->assertResponseOk();
        $this->assertResponseContains('LINK-001');
    }

    /**
     * The view must not raise warnings when the linked document is not an invoice (or is gone).
     *
     * @return void
     */
    public function testViewWithLinkedNonInvoiceDocument()
    {
        $this->login(USER_ADMIN);

        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5';
        $this->assertNotFalse(
            TableRegistry::getTableLocator()->get('Documents.DocumentsLinks')
                ->two('Invoice', $id, 'Document', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6'),
        );

        $this->get('/documents/invoices/view/' . $id);
        $this->assertResponseOk();
    }

    /**
     * A signed invoice with linked documents must not be reported as modified right after signing.
     *
     * @return void
     */
    public function testCheckSignatureWithLinkedDocuments()
    {
        $this->login(USER_ADMIN);
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5';
        $otherId = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        TableRegistry::getTableLocator()->get('Documents.DocumentsLinks')->two('Invoice', $id, 'Invoice', $otherId);
        // the eSlog 1.6 template requires a street on every document client
        TableRegistry::getTableLocator()->get('Documents.DocumentsClients')
            ->updateAll(['street' => 'Testna ulica 1'], ['street IS' => null]);

        // sign through the real action; any certificate will do, the data digest is what is checked here
        preg_match(
            '#<ds:X509Certificate>([^<]+)</ds:X509Certificate>#',
            (string)file_get_contents(dirname(__DIR__) . DS . 'Lib' . DS . 'signedInvoice.xml'),
            $cert,
        );
        $this->post('/documents/invoices/sign/' . $id, [
            'dat_sign' => '2026-11-20 12:00:00',
            'sign_cert' => $cert[1],
            'sign_signature' => base64_encode('signature'),
            'sign_signature20' => base64_encode('signature20'),
        ]);
        $this->assertRedirect();

        $signed = TableRegistry::getTableLocator()->get('Documents.Invoices')->get($id);
        $this->assertNotEmpty($signed->signed);
        $this->assertNotEmpty($signed->signed_eslog20);

        $this->get('/documents/invoices/check-signature/' . $id);
        $this->assertResponseOk();
        $result = json_decode((string)$this->_response->getBody(), true);
        $this->assertNotSame('invaliddigest', $result['status'], json_encode($result));
    }

    /**
     * The downloaded eSlog 2.0 file carries the format suffix only once.
     *
     * @return void
     */
    public function testExportEslog20FilenameHasFormatSuffixOnce()
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/invoices/export/d0d59a31-6de7-4eb4-8230-ca09113a7fe5/RACUN-IMP-Izola.eslog20.xml?download=1');
        $this->assertResponseOk();
        $this->assertHeaderContains('Content-Disposition', 'filename="RACUN-IMP-Izola.eslog20.xml"');
    }

    /**
     * The autocomplete used by the "link documents" popup also finds documents by their number.
     *
     * @return void
     */
    public function testAutocompleteFindsDocumentByNumber()
    {
        $this->login(USER_ADMIN);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);

        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5';
        TableRegistry::getTableLocator()->get('Documents.Invoices')
            ->updateAll(['no' => 'ZZ-777-2026', 'title' => 'Something else'], ['id' => $id]);
        TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->updateAll(['active' => true], ['id IN' => TableRegistry::getTableLocator()
                ->get('Documents.Invoices')->find()->select(['counter_id'])->where(['id' => $id])]);

        $this->get('/documents/invoices/autocomplete?term=777-20');
        $this->assertResponseOk();
        $result = json_decode((string)$this->_response->getBody(), true);
        $this->assertCount(1, $result);
        $this->assertSame($id, $result[0]['id']);
        $this->assertSame('ZZ-777-2026', $result[0]['no']);
        $this->assertSame('Invoice', $result[0]['model']);
    }

    private const IMPORT_TOKEN = '324a3b8c-5660-4583-b353-313da599285f';

    private function seedImport(array $data, ?array $pdf = null): void
    {
        $this->session(['InvoiceImports' => [self::IMPORT_TOKEN => [
            'counter' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc89',
            'user' => USER_ADMIN, 'expires' => time() + 60, 'data' => $data, 'pdf' => $pdf,
        ]]]);
    }

    public function testDeleteRejectsNavigation(): void
    {
        $this->login(USER_ADMIN);
        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        $this->get('/documents/invoices/delete/' . $id);
        $this->assertResponseCode(405);
        $this->assertTrue(TableRegistry::getTableLocator()->get('Documents.Invoices')->exists(['id' => $id]));
    }

    public function testFailedImportedInvoicePreservesPdfForRetry(): void
    {
        $this->login(USER_ADMIN);
        $dir = TMP . 'import_pdf' . DS;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . Text::uuid() . '.pdf';
        file_put_contents($path, '%PDF-1.4 pending');
        $this->seedImport([], ['path' => $path, 'name' => 'retry.pdf']);
        $counter = '1d53bc5b-de2d-4e85-b13b-81b39a97fc89';
        try {
            $this->enableSecurityToken();
            $this->enableCsrfToken();
            $this->post('/documents/invoices/edit?counter=' . $counter, [
                'counter_id' => $counter, 'title' => '', 'dat_issue' => '2026-02-02',
                'import_token' => self::IMPORT_TOKEN,
            ]);
            $this->assertResponseOk();
            $this->assertResponseContains(self::IMPORT_TOKEN);
            $this->assertFileExists($path);
            $this->assertSession($path, 'InvoiceImports.' . self::IMPORT_TOKEN . '.pdf.path');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testLockedEditorAcceptsPrivateNotesOnly(): void
    {
        $this->login(USER_ADMIN);
        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $table->updateAll(['signed_eslog20' => '<signed/>'], ['id' => $id]);
        $before = $table->get($id);
        $url = '/documents/invoices/edit/' . $id;
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('name="internal_note"');
        $this->assertResponseNotContains('name="descript"');
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post($url, ['internal_note' => 'Call before filing', 'descript' => 'Changed']);
        $this->assertRedirect(['action' => 'view', $id]);
        $after = $table->get($id);
        $this->assertSame($before->descript, $after->descript);
        $this->assertSame('Call before filing', $after->internal_note);
        $this->assertArrayNotHasKey('internal_note', $after->toArray());
    }
}
