<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Controller\Api;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Documents\Lib\EslogImport;
use Documents\Lib\FursClient;
use Documents\Lib\InvoicesExport;
use Documents\Model\Entity\Invoice;
use Documents\Model\Table\TaxCertificatesTable;
use Documents\Test\TestCase\FakeFursClient;
use Documents\Test\TestCase\FursTestCertificateTrait;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * POST /documents/api/invoices
 */
class InvoicesApiControllerTest extends TestCase
{
    use FursTestCertificateTrait;
    use IntegrationTestTrait;

    private const URL = '/documents/api/invoices';
    private const COUNTER_ISSUED = '1d53bc5b-de2d-4e85-b13b-81b39a97fc89';
    private const COUNTER_RECEIVED = '1d53bc5b-de2d-4e85-b13b-81b39a97fc88';

    public array $fixtures = [
        'Users' => 'app.Users',
        'Attachments' => 'app.Attachments',
        'Contacts' => 'plugin.Crm.Contacts',
        'ContactsAddresses' => 'plugin.Crm.ContactsAddresses',
        'ContactsAccounts' => 'plugin.Crm.ContactsAccounts',
        'plugin.Documents.Invoices',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.DocumentsLinks',
        'plugin.Documents.InvoicesItems',
        'plugin.Documents.InvoicesTaxes',
        'plugin.Documents.DocumentsClients',
        'plugin.Documents.DocumentsTemplates',
        'plugin.Documents.Vats',
        'plugin.Documents.TaxPremises',
        'plugin.Documents.TaxCertificates',
        'plugin.Documents.InvoicesTaxConfirmations',
        'plugin.Documents.ApiRequests',
    ];

    public function setUp(): void
    {
        parent::setUp();

        $this->configRequest(['environment' => ['SERVER_NAME' => 'localhost']]);

        // TCPDF renders deterministically in tests; wkhtmltopdf is used in production
        Configure::write('Pdf.pdfEngine', 'TCPDF');
        Configure::write('Pdf.TCPDF', []);

        // the fixture's issued counter belongs to another company
        TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->updateAll(['owner_id' => COMPANY_FIRST], ['id' => self::COUNTER_ISSUED]);
    }

    private function auth(string $user = 'admin', string $password = 'pass', ?string $idempotencyKey = null): void
    {
        // PHP populates PHP_AUTH_USER / PHP_AUTH_PW from the Basic Authorization header. Environment values
        // survive between requests of one test, headers do not.
        $environment = ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => $password];
        if ($idempotencyKey !== null) {
            $environment['HTTP_IDEMPOTENCY_KEY'] = $idempotencyKey;
        }

        $this->configRequest([
            'environment' => $environment,
            'headers' => ['Content-Type' => 'application/xml'],
        ]);
    }

    private function xml(): string
    {
        return (string)file_get_contents(dirname(__DIR__) . '/data/testInvoice_eslog20.xml');
    }

    private function invoicesCount(): int
    {
        return TableRegistry::getTableLocator()->get('Documents.Invoices')->find()->count();
    }

    private function counterValue(): int
    {
        return (int)TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->get(self::COUNTER_ISSUED)->counter;
    }

    private function enableTaxConfirmation(): void
    {
        $premise = TableRegistry::getTableLocator()->get('Documents.TaxPremises')->newEntity([
            'no' => 'PP1', 'kind' => 'MO', 'mo_type' => 'B', 'validity_date' => '2026-10-01', 'sw_taxno' => '10039953',
        ]);
        $premise->owner_id = COMPANY_FIRST;
        TableRegistry::getTableLocator()->get('Documents.TaxPremises')->saveOrFail($premise);

        TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')->updateAll(
            ['tax_confirmation' => true, 'tax_premise_id' => $premise->id, 'device_no' => 'BLAG1'],
            ['id' => self::COUNTER_ISSUED],
        );
        // issuer data is copied from the company contact
        TableRegistry::getTableLocator()->get('Crm.Contacts')
            ->updateAll(['tax_no' => 'SI10039953'], ['id' => COMPANY_FIRST]);
    }

    private function fakeCertificate(FakeFursClient $client): void
    {
        $certificates = new class (['alias' => 'TaxCertificates', 'table' => 'documents_tax_certificates']) extends TaxCertificatesTable {
            public ?FursClient $client = null;

            public function clientForUser(string $userId): ?FursClient
            {
                return $this->client;
            }
        };
        $certificates->client = $client;
        TableRegistry::getTableLocator()->set('Documents.TaxCertificates', $certificates);
    }

    public function testRequiresAuthentication(): void
    {
        $this->configRequest(['headers' => ['Content-Type' => 'application/xml']]);

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(401);
        $this->assertHeader('WWW-Authenticate', 'Basic realm="arhint"');
        $this->assertSame(2, $this->invoicesCount());
    }

    public function testWrongPassword(): void
    {
        $this->auth('admin', 'wrong');

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(401);
    }

    public function testOnlyPost(): void
    {
        $this->auth();

        $this->get(self::URL . '?counter=' . self::COUNTER_ISSUED);

        $this->assertResponseCode(404);
    }

    public function testUnknownCounter(): void
    {
        $this->auth();

        $this->post(self::URL . '?counter=00000000-0000-0000-0000-000000000000', $this->xml());

        $this->assertResponseCode(404);
        $this->assertSame('counter_not_found', json_decode((string)$this->_response->getBody(), true)['error']);
    }

    public function testCounterOfReceivedInvoicesIsRefused(): void
    {
        $this->auth();

        $this->post(self::URL . '?counter=' . self::COUNTER_RECEIVED, $this->xml());

        $this->assertResponseCode(422);
        $this->assertSame('invalid_counter', json_decode((string)$this->_response->getBody(), true)['error']);
    }

    public function testInvalidXml(): void
    {
        $this->auth();

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, '<nonsense');

        $this->assertResponseCode(400);
        $this->assertSame('invalid_xml', json_decode((string)$this->_response->getBody(), true)['error']);
        $this->assertSame(2, $this->invoicesCount());
    }

    public function testCreatesInvoiceAndReturnsPdf(): void
    {
        $this->auth();
        $counter = $this->counterValue();

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(201);
        $this->assertContentType('application/pdf');
        $this->assertStringStartsWith('%PDF', (string)$this->_response->getBody());
        $this->assertSame(3, $this->invoicesCount());
        $this->assertSame($counter + 1, $this->counterValue());

        $invoice = TableRegistry::getTableLocator()->get('Documents.Invoices')
            ->get($this->_response->getHeaderLine('X-Invoice-Id'), contain: ['Issuers', 'InvoicesItems']);
        $this->assertSame(COMPANY_FIRST, $invoice->owner_id);
        $this->assertSame(self::COUNTER_ISSUED, $invoice->counter_id);
        $this->assertNotEmpty($invoice->invoices_items);
    }

    /**
     * The test document with a prepaid amount (MOA 113) and amount due 0.
     */
    private function paidXml(string $paid): string
    {
        $moa = static fn(string $code, string $amount): string => sprintf(
            '<G_SG50><S_MOA><C_C516><D_5025>%s</D_5025><D_5004>%s</D_5004></C_C516></S_MOA></G_SG50>',
            $code,
            $amount,
        );

        return str_replace('<!-- Tax Summary -->', $moa('113', $paid) . '<!-- Tax Summary -->', $this->xml());
    }

    public function testPrepaidInvoiceIsMarkedAsPaid(): void
    {
        $this->auth();

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->paidXml('732.00'));

        $this->assertResponseCode(201);
        $this->assertNotNull($this->_response);
        $invoice = TableRegistry::getTableLocator()->get('Documents.Invoices')
            ->get($this->_response->getHeaderLine('X-Invoice-Id'));
        $this->assertSame(732.0, (float)$invoice->total);
        $this->assertSame(Invoice::PMT_KIND_PAID, $invoice->pmt_kind);
    }

    public function testPartlyPrepaidInvoiceMustBePaid(): void
    {
        $this->auth();

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->paidXml('100.00'));

        $this->assertResponseCode(201);
        $this->assertNotNull($this->_response);
        $invoice = TableRegistry::getTableLocator()->get('Documents.Invoices')
            ->get($this->_response->getHeaderLine('X-Invoice-Id'));
        $this->assertEmpty($invoice->pmt_kind);
    }

    public function testTaxConfirmedInvoiceReturnsZoiAndEor(): void
    {
        $this->enableTaxConfirmation();
        $client = new FakeFursClient($this->createP12(), self::P12_PASSWORD);
        $client->responses = ['<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" ' .
            'xmlns:fu="http://www.fu.gov.si/"><soapenv:Body><fu:InvoiceResponse><fu:UniqueInvoiceID>eor-api-1' .
            '</fu:UniqueInvoiceID></fu:InvoiceResponse></soapenv:Body></soapenv:Envelope>'];
        $this->fakeCertificate($client);
        $this->auth();

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(201);
        $this->assertHeader('X-Tax-Eor', 'eor-api-1');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $this->_response->getHeaderLine('X-Tax-Zoi'));
        $this->assertSame(1, $client->sent);
    }

    public function testFursRejectionRetainsTheInvoiceAndCounter(): void
    {
        $this->enableTaxConfirmation();
        $client = new FakeFursClient($this->createP12(), self::P12_PASSWORD);
        $client->responses = ['<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" ' .
            'xmlns:fu="http://www.fu.gov.si/"><soapenv:Body><fu:InvoiceResponse><fu:Error><fu:ErrorCode>s005' .
            '</fu:ErrorCode><fu:ErrorMessage>Bad tax number</fu:ErrorMessage></fu:Error></fu:InvoiceResponse>' .
            '</soapenv:Body></soapenv:Envelope>'];
        $this->fakeCertificate($client);
        $this->auth();
        $counter = $this->counterValue();

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(502);
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('tax_confirmation_failed', $body['error']);
        $this->assertStringContainsString('Bad tax number', $body['message']);
        $this->assertNotEmpty($body['invoice_id']);
        $this->assertSame(3, $this->invoicesCount());
        $this->assertSame($counter + 1, $this->counterValue());
        $this->assertSame(1, TableRegistry::getTableLocator()->get('Documents.InvoicesTaxConfirmations')->find()->count());
    }

    public function testMissingCertificateIsReportedAsConfigurationError(): void
    {
        $this->enableTaxConfirmation();
        $this->auth();

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(422);
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('tax_confirmation_failed', $body['error']);
        $this->assertSame('CONFIRMATION_ERROR_NO_CERTIFICATE', $body['tax_error_code']);
        $this->assertSame(2, $this->invoicesCount());
    }

    private function okFursResponse(string $eor): string
    {
        return '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" ' .
            'xmlns:fu="http://www.fu.gov.si/"><soapenv:Body><fu:InvoiceResponse><fu:UniqueInvoiceID>' . $eor .
            '</fu:UniqueInvoiceID></fu:InvoiceResponse></soapenv:Body></soapenv:Envelope>';
    }

    public function testSameIdempotencyKeyReturnsTheSameInvoiceAgain(): void
    {
        $this->enableTaxConfirmation();
        $client = new FakeFursClient($this->createP12(), self::P12_PASSWORD);
        $client->responses = [$this->okFursResponse('eor-idem-1')];
        $this->fakeCertificate($client);
        $this->auth('admin', 'pass', 'order-1001');
        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());
        $this->assertResponseCode(201);
        $invoiceId = $this->_response->getHeaderLine('X-Invoice-Id');
        $this->assertSame('', $this->_response->getHeaderLine('Idempotent-Replayed'));
        $this->assertSame(3, $this->invoicesCount());

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(200);
        $this->assertHeader('Idempotent-Replayed', 'true');
        $this->assertHeader('X-Invoice-Id', $invoiceId);
        $this->assertHeader('X-Tax-Eor', 'eor-idem-1');
        $this->assertStringStartsWith('%PDF', (string)$this->_response->getBody());
        $this->assertSame(3, $this->invoicesCount());
        $this->assertSame(1, $client->sent);
    }

    public function testIdempotencyKeyWithDifferentRequestIsRefused(): void
    {
        $this->auth('admin', 'pass', 'order-1002');
        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());
        $this->assertResponseCode(201);

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, str_replace('Web development project', 'Other', $this->xml()));

        $this->assertResponseCode(422);
        $this->assertSame('idempotency_key_reused', json_decode((string)$this->_response->getBody(), true)['error']);
        $this->assertSame(3, $this->invoicesCount());
    }

    public function testTimeoutReplaysTheExactRequest(): void
    {
        $this->enableTaxConfirmation();
        $client = new FakeFursClient($this->createP12(), self::P12_PASSWORD);
        $client->responses = ['throw:CODECURL: timeout', $this->okFursResponse('eor-idem-2')];
        $this->fakeCertificate($client);
        $this->auth('admin', 'pass', 'order-1003');
        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());
        $this->assertResponseCode(502);
        $this->assertSame(3, $this->invoicesCount());
        $xml = $client->lastRequest;
        $id = json_decode((string)$this->_response->getBody(), true)['invoice_id'];

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(200);
        $this->assertHeader('X-Invoice-Id', $id);
        $this->assertSame(2, $client->sent);
        $this->assertSame($xml, $client->lastRequest);
        $this->assertHeader('X-Tax-Eor', 'eor-idem-2');
        $this->assertSame(3, $this->invoicesCount());
    }

    public function testRequestInProgressIsRefused(): void
    {
        $ApiRequests = TableRegistry::getTableLocator()->get('Documents.ApiRequests');
        [$status] = $ApiRequests->claim(
            USER_ADMIN,
            'order-1004',
            hash('sha256', self::COUNTER_ISSUED . "\n" . $this->xml()),
        );
        $this->assertSame('claimed', $status);
        $this->auth('admin', 'pass', 'order-1004');

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(409);
        $this->assertHeader('Retry-After', '5');
        $this->assertSame(2, $this->invoicesCount());
    }

    public function testInvalidIdempotencyKey(): void
    {
        $this->auth('admin', 'pass', str_repeat('a', 256));

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $this->xml());

        $this->assertResponseCode(400);
        $this->assertSame('invalid_idempotency_key', json_decode((string)$this->_response->getBody(), true)['error']);
    }

    public function testUnknownVatRateIsRefused(): void
    {
        $this->auth();

        $xml = new SimpleXMLElement($this->xml());
        $xml->registerXPathNamespace('eslog', 'urn:eslog:2.00');
        $rates = $xml->xpath('//eslog:D_5278');
        $this->assertNotEmpty($rates);
        foreach ($rates as $rate) {
            $rate[0] = '13.0';
        }

        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $xml->asXML());

        $this->assertResponseCode(422);
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('invalid_invoice', $body['error']);
        $this->assertStringContainsString('13', $body['message']);
        $this->assertSame(2, $this->invoicesCount());
    }

    private const ISSUED_ID = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';

    public function testStaleTakeover(): void
    {
        $table = TableRegistry::getTableLocator()->get('Documents.ApiRequests');
        [, $record] = $table->claim(USER_ADMIN, 'review-stale', 'hash');
        $table->updateAll(['modified' => new DateTime('-10 minutes')], ['id' => $record->id]);
        [$first, $newOwner] = $table->claim(USER_ADMIN, 'review-stale', 'hash');
        $this->assertSame($table::CLAIMED, $first);
        $this->assertNotSame($record->id, $newOwner->id);
        $table->release($record);
        [$second] = $table->claim(USER_ADMIN, 'review-stale', 'hash');
        $this->assertSame($table::IN_PROGRESS, $second);
    }

    public function testExplicitZeroQuantitySurvivesImport(): void
    {
        $xml = str_replace('<D_6060>10.00</D_6060>', '<D_6060>0</D_6060>', $this->xml());
        $this->assertEquals(0, (new EslogImport())->parse($xml)['items'][0]['qty']);
    }

    public function testPaidInvoiceHasNoAmountDue(): void
    {
        $export = new InvoicesExport();
        $invoice = $export->find(['id' => self::ISSUED_ID])->first();
        $invoice->pmt_kind = Invoice::PMT_KIND_PAID;
        $xml = $export->exportEslog20($invoice);
        $dom = new DOMDocument();
        $dom->loadXML($xml);
        $due = (new DOMXPath($dom))->evaluate('string(//*[local-name()="C_C516"][*[local-name()="D_5025"]="9"]/*[local-name()="D_5004"])');
        $this->assertNotSame('', $due);
        $this->assertEquals(0, $due);
    }

    public function testReviewInUseCounter(): void
    {
        $table = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $id = TableRegistry::getTableLocator()->get('Documents.Invoices')->get(self::ISSUED_ID)->counter_id;
        $this->assertFalse($table->delete($table->get($id)));
    }

    public function testInvalidPaymentReferenceIsRejected(): void
    {
        $this->auth();
        $xml = str_replace('SI00123456789', 'SI00INVALID', $this->xml());
        $this->post('/documents/api/invoices?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89', $xml);
        $this->assertSame(422, $this->_response->getStatusCode());
    }

    public function testDiscountedAmountRoundTrips(): void
    {
        $export = new InvoicesExport();
        $invoice = $export->find(['id' => self::ISSUED_ID])->first();
        $line = $invoice->invoices_items[0];
        $line->price = 100;
        $line->discount = 10;
        $line->qty = 2;
        $xml = $export->exportEslog20($invoice);
        $imported = (new EslogImport())->parse($xml)['items'][0];
        $this->assertEquals($line->net_total, round($imported['qty'] * $imported['price'] * (1 - $imported['discount'] / 100), 2));
    }

    public function testReviewLinkedReference(): void
    {
        $export = new InvoicesExport();
        $invoice = $export->find(['id' => self::ISSUED_ID])->first();
        TableRegistry::getTableLocator()->get('Documents.DocumentsLinks')->two('Invoice', self::ISSUED_ID, 'Invoice', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5');
        $xml = $export->exportEslog20($invoice);
        $this->assertSame(2, substr_count($xml, '<G_SG1>'));
        $this->assertSame($invoice->pmt_ref, (new EslogImport())->parse($xml)['invoice']['pmt_ref'] ?? null);
    }

    public function testBatchContainsSeparateXmlFiles(): void
    {
        $export = new InvoicesExport();
        $invoice = $export->find(['id' => self::ISSUED_ID])->first();
        $xml = $export->export('eslog20', [$invoice, $invoice]);
        $path = tempnam(TMP, 'batch');
        file_put_contents($path, $xml);
        $zip = new ZipArchive();
        try {
            $this->assertTrue($zip->open($path));
            $this->assertSame(2, $zip->numFiles);
            foreach ([0, 1] as $i) {
                $this->assertTrue((new DOMDocument())->loadXML($zip->getFromIndex($i)));
            }
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    public function testDeleteCascadesToItems(): void
    {
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $this->assertTrue($table->delete($table->get(self::ISSUED_ID)));
        $this->assertSame(0, $table->InvoicesItems->find()->where(['invoice_id' => self::ISSUED_ID])->count());
    }

    public function testExportSearchFindsTitle(): void
    {
        $this->assertCount(1, (new InvoicesExport())->find(['search' => 'First issued'])->toArray());
    }

    public function testReceivedExportPreservesGross(): void
    {
        $export = new InvoicesExport();
        $invoice = $export->find(['id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5'])->first();
        $xml = $export->exportEslog20($invoice);
        $this->assertEquals($invoice->total, (new EslogImport())->parse($xml)['invoice']['total']);
    }

    public function testSignedInvoiceAndItsDependentsAreFrozen(): void
    {
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice = $table->get(self::ISSUED_ID, contain: ['InvoicesItems', 'Issuers']);
        $table->updateAll(['signed_eslog20' => '<signed/>'], ['id' => self::ISSUED_ID]);
        $invoice->total = 1;
        $this->assertFalse($table->save($invoice));
        $line = $invoice->invoices_items[0];
        $line->qty = 999;
        $this->assertFalse($table->InvoicesItems->save($line));
        $this->assertFalse($table->InvoicesItems->delete($line));
        $invoice->issuer->title = 'Changed';
        $this->assertFalse($table->Issuers->save($invoice->issuer));
        $this->assertFalse($table->delete($table->get(self::ISSUED_ID)));
        $this->assertFalse($table->DocumentsLinks->two(
            'Invoice',
            self::ISSUED_ID,
            'Invoice',
            'd0d59a31-6de7-4eb4-8230-ca09113a7fe5',
        ));
        $this->assertSame('<signed/>', (new InvoicesExport())->exportEslog20($table->get(self::ISSUED_ID)));
        $saved = $table->get(self::ISSUED_ID);
        $saved->descript = 'Change printed text';
        $this->assertFalse($table->save($saved));
        $saved = $table->get(self::ISSUED_ID);
        $before = $saved->internal_note;
        $saved->internal_note = 'Internal note';
        $table->saveOrFail($saved, ['actor' => USER_ADMIN]);
        $entry = $table->getConnection()->execute(
            "SELECT snapshot FROM invoice_history WHERE invoice_id = ? AND event = 'metadata' ORDER BY id DESC",
            [self::ISSUED_ID],
        )->fetch('assoc');
        $history = json_decode($entry['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($before, $history['before']['internal_note']);
        $this->assertSame('Internal note', $history['after']['internal_note']);
    }

    public function testPartialPrepaymentRoundTrip(): void
    {
        $export = new InvoicesExport();
        $invoice = $export->find(['id' => self::ISSUED_ID])->firstOrFail();
        $invoice->prepaid = 90;
        $xml = $export->exportEslog20($invoice);
        $parsed = (new EslogImport())->parse($xml);
        $this->assertEquals(90, $parsed['invoice']['paid_amount']);
        $this->assertEquals(200, $invoice->outstanding(290));
        $invoice->pmt_kind = Invoice::PMT_KIND_PAID;
        $this->assertFalse($export->export('sepa', [$invoice]));
    }

    public function testWrongKindAndInactiveCountersCannotAllocate(): void
    {
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $counter = $table->DocumentsCounters->get(self::COUNTER_ISSUED);
        foreach ([['kind' => 'TravelOrders'], ['kind' => 'Invoices', 'active' => false]] as $changes) {
            $table->DocumentsCounters->updateAll($changes, ['id' => $counter->id]);
            $invoice = $table->newEmptyEntity();
            $invoice->counter_id = $counter->id;
            $invoice->owner_id = COMPANY_FIRST;
            $this->assertFalse($table->saveNumbered($invoice));
            $this->assertNotEmpty($invoice->getError('counter_id'));
            $this->assertSame($counter->counter, $table->DocumentsCounters->get($counter->id)->counter);
        }
    }

    public function testConflictingReferencesAndMalformedQuantitiesAreRejected(): void
    {
        $importer = new EslogImport();
        $xml = $this->xml();
        $this->assertNull($importer->parse(str_replace('<D_6060>10.00', '<D_6060>junk', $xml)));
        $this->assertEquals(-2, $importer->parse(str_replace('<D_6060>10.00', '<D_6060>-2', $xml))['items'][0]['qty']);
        $other = '<G_SG1><S_RFF><C_C506><D_1153>PQ</D_1153><D_1154>SI001</D_1154></C_C506></S_RFF></G_SG1>';
        $this->assertNull($importer->parse(str_replace('</G_SG1>', '</G_SG1>' . $other, $xml)));
    }

    public function testLeaseLossRollsBackAnAllocatedNumber(): void
    {
        $locator = TableRegistry::getTableLocator();
        $requests = $locator->get('Documents.ApiRequests');
        [, $previous] = $requests->claim(USER_ADMIN, 'lease', 'hash');
        $requests->updateAll(['modified' => new DateTime('-10 minutes')], ['id' => $previous->id]);
        [$status] = $requests->claim(USER_ADMIN, 'lease', 'hash');
        $this->assertSame('claimed', $status);
        $counter = $this->counterValue();
        $db = $requests->getConnection();
        try {
            $db->transactional(function () use ($previous, $requests): void {
                $invoice = new Invoice(['counter_id' => self::COUNTER_ISSUED, 'owner_id' => COMPANY_FIRST]);
                $invoice->getNextCounterNo();
                $requests->complete($previous, self::ISSUED_ID);
            });
            $this->fail('The previous worker retained its lease');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('lease lost', $error->getMessage());
        }
        $this->assertSame($counter, $this->counterValue());
    }

    private function submitOrder(string $xml, int $status = 201): ?Invoice
    {
        $this->post(self::URL . '?counter=' . self::COUNTER_ISSUED, $xml);
        $this->assertResponseCode($status);
        if ($status >= 400) {
            return null;
        }
        $this->assertStringStartsWith('%PDF', (string)$this->_response->getBody());

        return TableRegistry::getTableLocator()->get('Documents.Invoices')
            ->get($this->_response->getHeaderLine('X-Invoice-Id'));
    }

    public function testUnkeyedTimeoutRecoversOnceThenAllowsTheNextIdenticalOrder(): void
    {
        $this->enableTaxConfirmation();
        $client = new FakeFursClient($this->createP12(), self::P12_PASSWORD);
        $client->responses = [
            'throw:CODECURL: timeout',
            $this->okFursResponse('eor-recovered'),
            $this->okFursResponse('eor-next'),
        ];
        $this->fakeCertificate($client);
        $this->auth();
        $this->submitOrder($this->xml(), 502);
        $id = json_decode((string)$this->_response->getBody(), true)['invoice_id'];
        $original = $client->lastRequest;
        $again = $this->submitOrder($this->xml());
        $this->assertSame($id, $again->id);
        $this->assertSame($original, $client->lastRequest);
        $this->assertSame(2, $this->counterValue());
        $next = $this->submitOrder($this->xml());
        $this->assertNotSame($id, $next->id);
        $this->assertSame(3, $this->counterValue());
    }

    public function testOldCompletedKeyPrecedesNewReferenceValidation(): void
    {
        $this->auth('admin', 'pass', 'legacy');
        $invoice = $this->submitOrder($this->xml());
        $xml = str_replace('SI00123456789', 'SI00INVALID', $this->xml());
        // Seed the exact request digest recorded by an older API version.
        $requests = TableRegistry::getTableLocator()->get('Documents.ApiRequests');
        $requests->updateAll(
            ['request_hash' => hash('sha256', self::COUNTER_ISSUED . "\n" . $xml)],
            ['invoice_id' => $invoice->id],
        );
        $this->assertSame($invoice->id, $this->submitOrder($xml, 200)->id);
        $this->submitOrder($xml . "\n", 422);
        $this->assertSame(3, $this->invoicesCount());
    }

    public function testLegacyOrderWithoutStreetOrDueDate(): void
    {
        TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->updateAll(['pmt_days' => 0], ['id' => self::COUNTER_ISSUED]);
        $this->auth('admin', 'pass', 'minimal');
        $xml = preg_replace(['~<G_SG8>.*?</G_SG8>~s', '~<D_3042>.*?</D_3042>~'], '', $this->xml());
        $first = $this->submitOrder($xml);
        $this->assertSame('2025-06-23', $first->dat_expire->format('Y-m-d'));
        $this->assertSame($first->id, $this->submitOrder($xml, 200)->id);
        TableRegistry::getTableLocator()->get('Documents.Invoices')->deleteOrFail($first);
        $this->submitOrder($xml, 410);
    }

    public function testExplicitReferenceZeroNoReferenceAndLegacyNumericReference(): void
    {
        $this->auth();
        foreach (['SI000' => 'SI000', 'SI99' => 'SI99', '123456789' => 'SI00123456789', 'SI00 123' => 'SI00123'] as $input => $expected) {
            $invoice = $this->submitOrder(str_replace('SI00123456789', (string)$input, $this->xml()));
            $this->assertSame($expected, $invoice->pmt_type . $invoice->pmt_module . $invoice->pmt_ref);
        }
        $this->submitOrder(str_replace('SI00123456789', 'SI00', $this->xml()), 422);
    }

    public function testLegacyDiscountedLineAndNativeUnitPriceRemainDistinct(): void
    {
        $this->auth();
        $xml = preg_replace(
            '~</G_SG29>~',
            '$0<G_SG29><S_PRI><C_C509><D_5125>AAB</D_5125><D_5118>450.00</D_5118></C_C509></S_PRI></G_SG29>',
            $this->xml(),
            1,
        );
        $xml = str_replace(['>600.00<', '>732.00<', '>132.00<'], ['>550.00<', '>671.00<', '>121.00<'], $xml);
        $invoice = $this->submitOrder($xml);
        $this->assertEquals(671, $invoice->total);
        $this->assertEquals(550, $invoice->net_total);
        $export = new InvoicesExport();
        $native = $export->exportEslog20($export->find(['id' => $invoice->id])->firstOrFail());
        $this->assertEquals(671, $this->submitOrder($native)->total);
        $this->submitOrder(str_replace('>550.00<', '>560.00<', $xml), 400);
    }

    public function testPrecisionMatchesStorageBeforePaymentStatusIsChosen(): void
    {
        $this->auth();
        $xml = str_replace(['>50.00<', '>10.00<'], ['>0.12345<', '>10000<'], $this->paidXml('1628.09'));
        $invoice = $this->submitOrder($xml);
        $this->assertEquals(1628.70, $invoice->total);
        $this->assertEquals(1628.09, $invoice->prepaid);
        $this->assertSame(0.61, $invoice->outstanding());
        $this->assertNotEquals(Invoice::PMT_KIND_PAID, $invoice->pmt_kind);
    }

    public function testMalformedRatesAndPrepaymentsCannotBecomeZero(): void
    {
        $this->auth();
        $this->submitOrder(str_replace('>22.0<', '>invalid<', $this->xml()), 400);
        $this->submitOrder(str_replace('<D_5278>22.0</D_5278>', '', $this->xml()), 400);
        $this->submitOrder($this->paidXml('bad-amount'), 400);
        $this->assertSame(1, $this->counterValue());
        $this->assertEquals(600, $this->submitOrder(str_replace('>22.0<', '>0<', $this->xml()))->total);
    }

    public function testWaiverDoesNotTurnIntoADebtOrAPrepayment(): void
    {
        $this->auth();
        $invoice = $this->submitOrder($this->xml());
        $export = new InvoicesExport();
        $invoice = $export->find(['id' => $invoice->id])->firstOrFail();
        $invoice->pmt_kind = Invoice::PMT_KIND_WAIVED;
        $again = $this->submitOrder($export->exportEslog20($invoice));
        $this->assertEquals(732, $again->total);
        $this->assertEquals(0, $again->prepaid);
        $this->assertSame(Invoice::PMT_KIND_WAIVED, $again->pmt_kind);
        $this->assertSame(0.0, $again->outstanding());
    }

    public function testFailedPreparationDoesNotMakeRejectedRequestReplayable(): void
    {
        $this->enableTaxConfirmation();
        $client = new FakeFursClient($this->createP12(), self::P12_PASSWORD);
        $client->responses = [
            '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" ' .
            'xmlns:fu="http://www.fu.gov.si/"><soapenv:Body><fu:InvoiceResponse><fu:Error><fu:ErrorCode>s005' .
            '</fu:ErrorCode><fu:ErrorMessage>Bad tax number</fu:ErrorMessage></fu:Error></fu:InvoiceResponse>' .
            '</soapenv:Body></soapenv:Envelope>',
            $this->okFursResponse('eor-repaired'),
        ];
        $this->fakeCertificate($client);
        $this->auth('admin', 'pass', 's005');
        $this->submitOrder($this->xml(), 502);
        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $premise = $counters->get(self::COUNTER_ISSUED)->tax_premise_id;
        $counters->updateAll(['tax_premise_id' => null], ['id' => self::COUNTER_ISSUED]);
        $this->submitOrder($this->xml(), 502);
        $this->submitOrder($this->xml(), 502);
        $this->assertSame(1, $client->sent);
        $counters->updateAll(['tax_premise_id' => $premise], ['id' => self::COUNTER_ISSUED]);
        $this->submitOrder($this->xml(), 200);
        $this->assertStringContainsString('SubsequentSubmit', $client->lastRequest);
        $this->assertSame(3, $this->invoicesCount());
    }

    public function testCounterCannotRewindOverLegacyOrNewAllocationsOrChangePurpose(): void
    {
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $table->updateAll(['dat_issue' => date('Y-m-d')], ['id' => self::ISSUED_ID]);
        $counters = $table->DocumentsCounters;
        foreach (['counter' => 0, 'direction' => 'received', 'kind' => 'Documents'] as $field => $value) {
            $counter = $counters->get(self::COUNTER_ISSUED);
            $counter->$field = $value;
            $this->assertFalse($counters->save($counter, ['expectedCounter' => 1]));
            $this->assertNotEmpty($counter->getError($field));
        }
        $this->auth();
        $this->assertSame('ISU-02', $this->submitOrder($this->xml())->no);
        $counter = $counters->get(self::COUNTER_ISSUED);
        $counter->counter = 1;
        $this->assertFalse($counters->save($counter, ['expectedCounter' => 2]));
        $this->assertSame('ISU-03', $this->submitOrder($this->xml())->no);
    }

    public function testTaxConfirmedInvoiceAllowsOnlyFirstSignatureAndPrivateNotes(): void
    {
        $this->enableTaxConfirmation();
        $client = new FakeFursClient($this->createP12(), self::P12_PASSWORD);
        $client->responses = [$this->okFursResponse('eor-signed')];
        $this->fakeCertificate($client);
        $this->auth('admin', 'pass', 'signed');
        $invoice = $this->submitOrder($this->xml());
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoice->internal_note = 'PrivateRemark';
        $table->saveOrFail($invoice);
        $export = new InvoicesExport();
        $rendered = $export->find(['id' => $invoice->id])->firstOrFail();
        $this->assertStringNotContainsString('PrivateRemark', $export->export('html', [$rendered]));
        $this->assertStringNotContainsString('PrivateRemark', $export->export('xml', [$rendered]));
        $invoice->signed = '<signed/>';
        $invoice->signed_eslog20 = '<signed20/>';
        $table->saveOrFail($invoice, ['signDocument' => true]);
        $invoice->signed = '<replacement/>';
        $this->assertFalse($table->save($invoice, ['signDocument' => true]));
        $this->assertSame('<signed/>', $table->get($invoice->id)->signed);
        $this->assertSame(1, $client->sent);
    }

    public function testReceivedLegacyAndModernExportsAgreeWithStoredBalance(): void
    {
        $export = new InvoicesExport();
        $invoice = $export->find(['id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5'])->firstOrFail();
        $invoice->total = 122.01;
        $invoice->prepaid = 10;
        foreach ([$invoice->invoices_taxes, []] as $rows) {
            $invoice->invoices_taxes = $rows;
            foreach (['xml' => ['VrstaZneska', 'ZnesekRacuna'], 'eslog20' => ['D_5025', 'D_5004']] as $type => [$code, $field]) {
                $doc = new DOMDocument();
                $this->assertTrue($doc->loadXML($export->export($type, [$invoice])));
                $due = (new DOMXPath($doc))->evaluate(
                    'string(//*[local-name()="' . $code . '" and text()="9"]/../*[local-name()="' . $field . '"])',
                );
                $this->assertSame('112.01', $due);
            }
        }
    }

    public function testStandalonePriceEditRecalculatesThePersistedBalance(): void
    {
        $this->auth();
        $invoice = $this->submitOrder($this->paidXml('732.00'));
        $this->assertSame(0.0, $invoice->outstanding());
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $item = $table->InvoicesItems->find()->where(['invoice_id' => $invoice->id, 'qty' => 10])->firstOrFail();
        $item->price = 60;
        $table->InvoicesItems->saveOrFail($item);
        $reloaded = $table->get($invoice->id);
        $this->assertEquals(854, $reloaded->total);
        $this->assertSame(122.0, $reloaded->outstanding());
    }

    public function testPartyWithSameIdBelongingToDocumentSurvivesInvoiceDelete(): void
    {
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $clients = TableRegistry::getTableLocator()->get('Documents.DocumentsClients');
        $this->assertSame('Invoice', $table->get(self::ISSUED_ID, contain: ['Issuers'])->issuer->model);
        $table->deleteOrFail($table->get(self::ISSUED_ID));
        $this->assertSame(2, $clients->find()->where(['document_id' => self::ISSUED_ID, 'model' => 'Document'])->count());
        $this->assertFalse($clients->exists(['document_id' => self::ISSUED_ID, 'model' => 'Invoice']));
    }

    public function testSelfLinkCannotUseAlternateUuidCase(): void
    {
        $links = TableRegistry::getTableLocator()->get('Documents.DocumentsLinks');
        $this->assertFalse($links->two('Invoice', self::ISSUED_ID, 'Invoice', strtoupper(self::ISSUED_ID)));
        $this->assertSame(0, $links->find()->count());
    }

    public function testUnkeyedFailedPdfRecoversOriginalInvoice(): void
    {
        $this->auth();
        Configure::write('Pdf.pdfEngine', 'NonexistentRenderer');
        try {
            $this->submitOrder($this->xml(), 500);
            $error = json_decode((string)$this->_response->getBody(), true);
            $this->assertSame('pdf_failed', $error['error']);
        } finally {
            Configure::write('Pdf.pdfEngine', 'TCPDF');
        }
        $this->assertSame($error['invoice_id'], $this->submitOrder($this->xml())->id);
        $this->assertSame(2, $this->counterValue());
    }
}
