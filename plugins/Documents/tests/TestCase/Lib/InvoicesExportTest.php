<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Lib;

use Cake\Http\ServerRequest;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\TestSuite\TestCase;
use Documents\Lib\DocumentsSigner;
use Documents\Lib\EslogImport;
use Documents\Lib\InvoicesExport;
use Documents\Model\Entity\Invoice;
use Documents\Model\Entity\InvoicesItem;
use DOMDocument;
use DOMXPath;

/**
 * Documents\Lib\InvoicesExport Test Case
 */
class InvoicesExportTest extends TestCase
{
    private const INVOICE_ISSUED = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';

    protected array $fixtures = [
        'app.Attachments',
        'plugin.Documents.Invoices',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.DocumentsLinks',
        'plugin.Documents.InvoicesItems',
        'plugin.Documents.InvoicesTaxes',
        'plugin.Documents.DocumentsClients',
        'plugin.Documents.DocumentsTemplates',
        'plugin.Documents.Vats',
    ];

    /**
     * Invoice with the associations the export needs.
     *
     * @param string $id Invoice id.
     * @return \Documents\Model\Entity\Invoice
     */
    private function invoice(string $id): Invoice
    {
        /** @var \Documents\Model\Table\InvoicesTable $invoices */
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');

        $invoice = $invoices->get($id, contain: [
            'InvoicesItems',
            'DocumentsCounters',
            'InvoicesTaxes',
            'Receivers',
            'Buyers',
            'Issuers',
            'Attachments',
            'DocumentsLinks' => ['Invoices'],
            'TplHeaders',
            'TplBodies',
            'TplFooters',
        ]);

        // the fixture clients carry a title only, the eSlog template needs an address too
        foreach ([$invoice->issuer, $invoice->receiver, $invoice->buyer] as $client) {
            $client->street = 'Testna ulica 1';
            $client->city = 'Ljubljana';
            $client->zip = '1000';
            $client->iban = 'SI56020170014356205';
            $client->bic = 'LJBASI2X';
        }

        return $invoice;
    }

    public function testReverseChargeExports(): void
    {
        $invoice = $this->invoice(self::INVOICE_ISSUED);
        $invoice->issuer->tax_no = 'SI12345678';
        $invoice->buyer->tax_no = 'SI87654321';
        foreach (['buyer', 'issuer', 'receiver'] as $field) {
            $invoice->setDirty($field);
        }
        $invoice->inversed_tax = true;
        $invoice->invoices_items = [
            new InvoicesItem(['descript' => 'A', 'price' => 100, 'qty' => 2, 'unit' => 'm', 'discount' => 10,
                'vat_percent' => 22, 'vat_id' => '3e55df84-9fba-4ea7-ba9e-3e6a3f83da0c']),
            new InvoicesItem(['descript' => 'B', 'price' => 50, 'qty' => 1, 'unit' => 'm', 'discount' => 0,
                'vat_percent' => 9.5, 'vat_id' => 'e0ef11f0-0d75-4731-a147-9efaf4462e93']),
        ];
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $table->saveOrFail($invoice);
        $invoice = $table->get($invoice->id, contain: [
            'DocumentsCounters', 'InvoicesItems', 'Buyers', 'Issuers', 'Receivers',
        ]);
        $this->assertTrue($invoice->inversed_tax);
        $this->assertEquals(230, $invoice->total);
        $this->assertEquals(230, $invoice->net_total);
        $export = new InvoicesExport();
        $html = $export->export('html', [$invoice]);
        $this->assertStringContainsString(Invoice::REVERSE_CHARGE_NOTICE, $html);
        foreach (['39,60', '4,75', '230,00', 'SI12345678', 'SI87654321'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertStringNotContainsString('274,35', $html);
        $invoice->tpl_body = (object)['body' => '<xsl:stylesheet version="1.0" ' .
            'xmlns:xsl="http://www.w3.org/1999/XSL/Transform"><xsl:template match="/">' .
            '<html><body>Custom</body></html></xsl:template></xsl:stylesheet>'];
        $custom = $export->export('html', [$invoice]);
        $this->assertStringContainsString('Custom', $custom);
        $this->assertStringContainsString(Invoice::REVERSE_CHARGE_NOTICE, $custom);
        $this->assertStringContainsString('39,60', $custom);
        $this->assertStringContainsString('Za plačilo 230,00', $custom);
        $this->assertStringContainsString(Invoice::REVERSE_CHARGE_NOTICE . '<br>ID za DDV izdajatelja SI12345678', $custom);
        unset($invoice->tpl_body);

        $legacy = new DOMDocument();
        $legacy->loadXML($export->export('eslog', [$invoice]));
        $legacyPath = new DOMXPath($legacy);
        foreach ([176 => 0, 86 => 230, 9 => 230] as $code => $amount) {
            $this->assertEquals($amount, $legacyPath->evaluate(
                "number(//ZneskiRacuna[VrstaZneska=$code]/ZnesekRacuna)",
            ));
        }

        $xml = $export->exportEslog20($invoice);
        $doc = new DOMDocument();
        $doc->loadXML($xml);
        $this->assertTrue($doc->schemaValidate(dirname(__DIR__, 3) . '/webroot/schema/eSLOG20_INVOIC_v200.xsd'));
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('e', 'urn:eslog:2.00');
        $this->assertSame(2, $xpath->query('//e:G_SG26/e:G_SG34/e:S_TAX[e:D_5305="AE" and e:C_C243/e:D_5278=0]')->length);
        $this->assertSame(1, $xpath->query('//e:G_SG52[e:S_TAX/e:D_5305="AE"]')->length);
        $this->assertSame(2, $xpath->query('//e:G_SG52[e:S_TAX/e:C_C241/e:D_5153="OTH"]')->length);
        $this->assertStringContainsString(Invoice::REVERSE_CHARGE_NOTICE, $xml);
        foreach ([79 => 230, 389 => 230, 388 => 230, 9 => 230, 176 => 0] as $code => $amount) {
            $this->assertEquals($amount, $xpath->evaluate("number(//e:G_SG50//e:C_C516[e:D_5025=$code]/e:D_5004)"));
        }
        $this->assertEquals(44.35, $xpath->evaluate('sum(//e:G_SG52//e:C_C516[e:D_5025=124]/e:D_5004)'));
        $parsed = (new EslogImport())->parse($xml);
        $this->assertTrue($parsed['invoice']['inversed_tax']);
        $this->assertEquals([22 => 180, '9.5' => 50], $parsed['reverse_charge_bases']);
        $this->assertEqualsCanonicalizing([22, 9.5], array_column($parsed['items'], 'vat_percent'));
        $this->assertEqualsCanonicalizing([10, 0], array_column($parsed['items'], 'discount'));
        $this->assertEqualsCanonicalizing([100, 50], array_column($parsed['items'], 'price'));
        $this->assertEquals(230, array_sum(array_map(
            static fn($line) => (new InvoicesItem($line))->net_total,
            $parsed['items'],
        )));
        $invoice->inversed_tax = false;
        $table->saveOrFail($invoice);
        $this->assertEquals(274.35, $invoice->total);
    }

    public function testIssuerVatIdSharesTheCustomReverseChargeNoticeStyle(): void
    {
        $invoice = $this->invoice(self::INVOICE_ISSUED);
        $invoice->inversed_tax = true;
        $invoice->issuer->tax_no = 'SI12345678';
        $invoice->buyer->tax_no = 'SI87654321';
        $invoice->tpl_body = (object)['body' => <<<'XSL'
            <xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
                <xsl:template match="/">
                    <html><body>
                        <table>
                            <xsl:for-each select="//PoljubnoBesedilo/Besedilo[Tekst1='DAVCNI_TEKST']">
                                <tr><td colspan="5"><b><xsl:value-of select="concat(Tekst2, Tekst3)"/></b></td></tr>
                            </xsl:for-each>
                        </table>
                        <p>Fakturist</p>
                    </body></html>
                </xsl:template>
            </xsl:stylesheet>
            XSL];

        $html = (new InvoicesExport())->export('html', [$invoice]);
        $this->assertStringContainsString(
            '<b>' . Invoice::REVERSE_CHARGE_NOTICE . '<br>ID za DDV izdajatelja SI12345678</b>',
            $html,
        );
        $this->assertSame(1, substr_count($html, 'SI12345678'));
    }

    public function testReceivedReverseChargeSepa(): void
    {
        $invoice = $this->invoice('d0d59a31-6de7-4eb4-8230-ca09113a7fe5');
        $invoice->inversed_tax = true;
        $table = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $this->assertFalse($table->save($invoice));
        $this->assertNotEmpty($invoice->getError('inversed_tax'));
        $invoice = $this->invoice($invoice->id);
        $invoice->inversed_tax = true;
        $invoice->issuer->tax_no = 'SI12345678';
        $invoice->buyer->tax_no = 'SI87654321';
        $table->saveOrFail($invoice);
        $this->assertEquals(100, $invoice->total);
        $request = Router::getRequest();
        Router::setRequest((new ServerRequest())->withAttribute('identity', (object)['id' => '1', 'name' => 'Test']));
        try {
            $xml = (new InvoicesExport())->export('sepa', [$invoice, $this->invoice(self::INVOICE_ISSUED)]);
            $this->assertStringContainsString('<InstdAmt Ccy="EUR">100.00</InstdAmt>', $xml);
            $this->assertStringContainsString('<CtrlSum>453.80</CtrlSum>', $xml);
            $doc = new DOMDocument();
            $doc->loadXML($xml);
            $this->assertTrue($doc->schemaValidate(dirname(__DIR__, 3) . '/webroot/schema/pain.001.001.03.xsd'));
        } finally {
            Router::setRequest($request ?? new ServerRequest());
        }
    }

    /**
     * @return void
     */
    public function testEditorPageBreakInInvoiceDescription(): void
    {
        $invoice = $this->invoice(self::INVOICE_ISSUED);
        $invoice->descript = '<p>Prva</p><!-- pagebreak --><p>Druga</p>';

        $html = (new InvoicesExport())->export('html', [$invoice]);
        $this->assertStringContainsString('page-break-before:always', $html);
    }

    /**
     * The printed invoice carries the payment reference, so the payer can use it.
     *
     * @return void
     */
    public function testHtmlExportContainsPaymentReference(): void
    {
        $invoice = $this->invoice(self::INVOICE_ISSUED);
        $this->assertSame('SI0001', $invoice->paymentReference());

        $html = (new InvoicesExport())->export('html', [$invoice]);
        $this->assertIsString($html);

        $this->assertStringContainsString('Sklic', $html);
        // the default stylesheet separates the type and the model from the content
        $this->assertStringContainsString('SI00 - 01', $html);
    }

    /**
     * The reference goes into the eSlog XML as the payment reference (PQ).
     *
     * @return void
     */
    public function testEslogExportContainsPaymentReference(): void
    {
        $xml = (new InvoicesExport())->export('eslog', [$this->invoice(self::INVOICE_ISSUED)]);
        $this->assertIsString($xml);

        $this->assertStringContainsString('<StevilkaSklica>SI0001</StevilkaSklica>', $xml);
    }

    /**
     * Partners without an e-mail address get no contact block (no empty D_3148 element).
     *
     * @return void
     */
    public function testEslog20OmitsEmptyContactEmail(): void
    {
        $invoice = $this->invoice(self::INVOICE_ISSUED);
        $invoice->buyer->email = '';
        $invoice->issuer->email = null;

        $xml = (new InvoicesExport())->export('eslog20', [$invoice]);
        $this->assertIsString($xml);
        $this->assertStringNotContainsString('<D_3148></D_3148>', $xml);
        $this->assertStringNotContainsString('<D_3148/>', $xml);
    }

    /**
     * The eSlog 2.0 export carries the registration number (0199) of both partners and the
     * buyer's bank account (BB); each is left out when the data is missing.
     *
     * @return void
     */
    public function testEslog20PartnerRegistrationAndBuyerAccount(): void
    {
        $invoice = $this->invoice(self::INVOICE_ISSUED);
        $invoice->buyer->mat_no = '1111111000';
        $invoice->buyer->iban = 'SI56020170014356205';
        $invoice->issuer->mat_no = '2222222000';

        $xml = (string)(new InvoicesExport())->export('eslog20', [$invoice]);
        $this->assertStringContainsString('<D_1153>0199</D_1153>', $xml);
        $this->assertStringContainsString('<D_1154>1111111000</D_1154>', $xml);
        $this->assertStringContainsString('<D_1154>2222222000</D_1154>', $xml);
        $this->assertStringContainsString('<D_3035>BB</D_3035>', $xml);

        $invoice->buyer->mat_no = null;
        $invoice->buyer->iban = '';
        $xml = (string)(new InvoicesExport())->export('eslog20', [$invoice]);
        $this->assertStringNotContainsString('<D_1154>1111111000</D_1154>', $xml);
        $this->assertStringNotContainsString('<D_3035>BB</D_3035>', $xml);
        $this->assertStringNotContainsString('<D_1154></D_1154>', $xml);
        $this->assertStringNotContainsString('<D_3194></D_3194>', $xml);
    }

    /**
     * A signed eSlog 2.0 document is exported with its signature while the data is unchanged;
     * after the invoice changes the stale signature is dropped.
     *
     * @return void
     */
    public function testEslog20ExportIncludesSignature(): void
    {
        $Exporter = new InvoicesExport();
        // same read path as the signer, so that the digests are comparable
        $invoice = $Exporter->find(['id' => self::INVOICE_ISSUED])->first();

        $unsigned = $Exporter->exportEslog20($invoice);
        $this->assertStringNotContainsString('Signature', $unsigned);

        $signer = new DocumentsSigner(self::INVOICE_ISSUED, 'Invoices', 'eslog20');
        $signedXml = $signer->getXml();
        $this->assertStringContainsString('<ds:Signature', $signedXml);
        $this->assertStringContainsString('URI="#data"', $signedXml);
        $this->assertStringContainsString('urn:eslog:2.00#Invoice', $signedXml);
        $this->assertStringContainsString('http://www.w3.org/2001/04/xmldsig-more#rsa-sha256', $signedXml);

        $invoice->signed_eslog20 = $signedXml;
        $exported = (string)$Exporter->export('eslog20', [$invoice]);
        $this->assertStringContainsString('<ds:Signature', $exported);
        $this->assertSame($signedXml, $exported);

        // the signing itself must not pick up an already signed copy
        $this->assertSame(1, substr_count($exported, '<ds:Signature '));

        // document changed after signing -> signature no longer covers it
        $invoice->no = 'CHANGED-001';
        $changed = $Exporter->exportEslog20($invoice);
        $this->assertStringNotContainsString('<ds:Signature', $changed);
    }

    /**
     * Linked documents are exported as ON references carrying the number of the linked document.
     *
     * @return void
     */
    public function testEslog20ExportsLinkedDocumentsAsOrderReferences(): void
    {
        $Exporter = new InvoicesExport();
        $invoice = $Exporter->find(['id' => self::INVOICE_ISSUED])->first();
        $this->assertStringNotContainsString('<D_1153>ON</D_1153>', $Exporter->exportEslog20($invoice));

        /** @var \Documents\Model\Table\InvoicesTable $Invoices */
        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $other = $Invoices->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe5');
        $other->no = 'PO-4711';
        $Invoices->saveOrFail($other);

        /** @var \Documents\Model\Table\DocumentsLinksTable $Links */
        $Links = TableRegistry::getTableLocator()->get('Documents.DocumentsLinks');
        $this->assertNotFalse($Links->two('Invoice', self::INVOICE_ISSUED, 'Invoice', $other->id));

        $xml = $Exporter->exportEslog20($invoice);
        $this->assertStringContainsString('<D_1153>ON</D_1153>', $xml);
        $this->assertStringContainsString('<D_1154>PO-4711</D_1154>', $xml);
        // the invoice's own number is not exported as a reference to itself
        $this->assertSame(1, substr_count($xml, '<D_1153>ON</D_1153>'));
        // the payment reference stays
        $this->assertStringContainsString('<D_1153>PQ</D_1153>', $xml);
        $this->assertSame(2, substr_count($xml, '<G_SG1>'));

        // and it is seen from the other side as well
        $otherXml = $Exporter->exportEslog20($Exporter->find(['id' => $other->id])->first());
        $this->assertStringContainsString('<D_1154>' . $invoice->no . '</D_1154>', $otherXml);
    }
}
