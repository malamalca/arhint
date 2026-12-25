<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Model\Table;

use Cake\Database\Connection;
use Cake\Database\Exception\QueryException;
use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Documents\Lib\RfReference;
use Documents\Lib\SiReference;
use Documents\Model\Entity\Invoice;
use Documents\Model\Table\DocumentsCountersTable;
use Documents\Model\Table\InvoicesTable;

class InvoicesTableTest extends TestCase
{
    private const COUNTER_ISSUED = '1d53bc5b-de2d-4e85-b13b-81b39a97fc89';
    private const COUNTER_RECEIVED = '1d53bc5b-de2d-4e85-b13b-81b39a97fc88';

    public array $fixtures = [
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.Invoices',
        'plugin.Documents.DocumentsClients',
        'plugin.Crm.Contacts',
    ];

    private InvoicesTable $Invoices;
    private DocumentsCountersTable $Counters;

    /**
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        // These unit tests run without the HTTP application and use real plugin fixtures.
        $this->loadPlugins([
            'Crm' => ['routes' => false, 'bootstrap' => false],
        ]);

        /** @var \Documents\Model\Table\InvoicesTable $invoices */
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $this->Invoices = $invoices;

        /** @var \Documents\Model\Table\DocumentsCountersTable $counters */
        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $this->Counters = $counters;
    }

    /**
     * New invoice of an issued counter: document no. ISU-02 and year 2026 give
     * the model 12 content 000000202602 + check digit.
     *
     * @return void
     */
    public function testGeneratedPaymentReference(): void
    {
        $invoice = $this->Invoices->newEmptyEntity();
        $invoice->counter_id = self::COUNTER_ISSUED;
        $invoice->dat_issue = new Date('2026-02-08');

        $invoice->owner_id = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->get($invoice->counter_id)->owner_id;
        $invoice->getNextCounterNo();

        $this->assertSame('ISU-02', $invoice->no);
        $this->assertSame('SI', $invoice->pmt_type);
        $this->assertSame('12', $invoice->pmt_module);
        $this->assertSame('0000002026023', $invoice->pmt_ref);
        $this->assertTrue(SiReference::isValid(
            SiReference::reference((string)$invoice->pmt_module, $invoice->pmt_ref),
        ));
    }

    /**
     * @return void
     */
    public function testGeneratedPaymentReferenceKeepsEnteredOne(): void
    {
        $invoice = $this->Invoices->newEmptyEntity();
        $invoice->counter_id = self::COUNTER_ISSUED;
        $invoice->dat_issue = new Date('2026-02-08');
        $invoice->pmt_type = 'SI';
        $invoice->pmt_module = '00';
        $invoice->pmt_ref = '1234';

        $invoice->owner_id = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->get($invoice->counter_id)->owner_id;
        $invoice->getNextCounterNo();

        $this->assertSame('00', $invoice->pmt_module);
        $this->assertSame('1234', $invoice->pmt_ref);
    }

    /**
     * Received documents keep the reference of the issuer.
     *
     * @return void
     */
    public function testGeneratedPaymentReferenceSkipsReceived(): void
    {
        $invoice = $this->Invoices->newEmptyEntity();
        $invoice->counter_id = self::COUNTER_RECEIVED;
        $invoice->dat_issue = new Date('2026-02-08');

        $invoice->owner_id = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->get($invoice->counter_id)->owner_id;
        $invoice->getNextCounterNo();

        $this->assertNull($invoice->pmt_type);
        $this->assertNull($invoice->pmt_ref);
    }

    /**
     * Model and content template of the counter are used when set.
     *
     * @return void
     */
    public function testGeneratedPaymentReferenceFromCounterTemplate(): void
    {
        $counter = $this->Counters->get(self::COUNTER_ISSUED);
        $counter->pmt_mod = '00';
        $counter->pmt_ref = '[[year]][[no]]';
        $this->Counters->saveOrFail($counter);

        $invoice = $this->Invoices->newEmptyEntity();
        $invoice->counter_id = self::COUNTER_ISSUED;
        $invoice->dat_issue = new Date('2026-02-08');

        $invoice->owner_id = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->get($invoice->counter_id)->owner_id;
        $invoice->getNextCounterNo();

        $this->assertSame('00', $invoice->pmt_module);
        $this->assertSame('202602', $invoice->pmt_ref);
    }

    /**
     * @return void
     */
    public function testValidationOfPaymentReference(): void
    {
        $invoice = $this->Invoices->newEntity($this->invoiceData(['pmt_ref' => '0000002026023']));
        $this->assertArrayNotHasKey('pmt_type', $invoice->getErrors());
        $this->assertArrayNotHasKey('pmt_module', $invoice->getErrors());
        $this->assertArrayNotHasKey('pmt_ref', $invoice->getErrors());

        // model 12 requires 13 digits including the check digit
        $invoice = $this->Invoices->newEntity($this->invoiceData(['pmt_ref' => '1234']));
        $this->assertArrayHasKey('pmt_ref', $invoice->getErrors());

        // wrong check digit
        $invoice = $this->Invoices->newEntity($this->invoiceData(['pmt_ref' => '0000002026020']));
        $this->assertArrayHasKey('pmt_ref', $invoice->getErrors());

        // unknown model
        $invoice = $this->Invoices->newEntity($this->invoiceData(['pmt_module' => '13']));
        $this->assertArrayHasKey('pmt_module', $invoice->getErrors());

        // payment purpose code does not belong to the reference type
        $invoice = $this->Invoices->newEntity($this->invoiceData(['pmt_type' => 'OTHR']));
        $this->assertArrayHasKey('pmt_type', $invoice->getErrors());

        // empty payment data is allowed
        $invoice = $this->Invoices->newEntity($this->invoiceData([
            'pmt_type' => '',
            'pmt_module' => '',
            'pmt_ref' => '',
        ]));
        $this->assertArrayNotHasKey('pmt_type', $invoice->getErrors());
        $this->assertArrayNotHasKey('pmt_module', $invoice->getErrors());
        $this->assertArrayNotHasKey('pmt_ref', $invoice->getErrors());

        // RF references are not checked against the SI rules
        $invoice = $this->Invoices->newEntity($this->invoiceData([
            'pmt_type' => 'RF',
            'pmt_module' => '71',
            'pmt_ref' => '2348231',
        ]));
        $this->assertArrayNotHasKey('pmt_ref', $invoice->getErrors());
    }

    /**
     * Counter with the model RF gets a creditor reference by ISO 11649, built from the
     * digits and the letters of the document no (ISU-02) and the year of issue.
     *
     * @return void
     */
    public function testGeneratedRfReference(): void
    {
        $counter = $this->Counters->get(self::COUNTER_ISSUED);
        $counter->pmt_mod = 'RF';
        $this->Counters->saveOrFail($counter);

        $invoice = $this->Invoices->newEmptyEntity();
        $invoice->counter_id = self::COUNTER_ISSUED;
        $invoice->dat_issue = new Date('2026-02-08');

        $invoice->owner_id = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->get($invoice->counter_id)->owner_id;
        $invoice->getNextCounterNo();

        $this->assertSame('RF', $invoice->pmt_type);
        $this->assertSame('02', $invoice->pmt_module);
        $this->assertSame('2026ISU02', $invoice->pmt_ref);
        $this->assertTrue(RfReference::isValid(
            $invoice->pmt_type . $invoice->pmt_module . $invoice->pmt_ref,
        ));
    }

    /**
     * @return void
     */
    public function testValidationOfRfReference(): void
    {
        $rf = ['pmt_type' => 'RF', 'pmt_module' => '71', 'pmt_ref' => '2348231'];

        $invoice = $this->Invoices->newEntity($this->invoiceData($rf));
        $this->assertArrayNotHasKey('pmt_type', $invoice->getErrors());
        $this->assertArrayNotHasKey('pmt_module', $invoice->getErrors());
        $this->assertArrayNotHasKey('pmt_ref', $invoice->getErrors());

        // wrong check digits
        $invoice = $this->Invoices->newEntity($this->invoiceData(['pmt_module' => '70'] + $rf));
        $this->assertArrayHasKey('pmt_ref', $invoice->getErrors());

        // check digits are two digits
        $invoice = $this->Invoices->newEntity($this->invoiceData(['pmt_module' => '7'] + $rf));
        $this->assertArrayHasKey('pmt_module', $invoice->getErrors());

        // hyphens are not allowed in an RF reference
        $invoice = $this->Invoices->newEntity($this->invoiceData(['pmt_ref' => '2348-231'] + $rf));
        $this->assertArrayHasKey('pmt_ref', $invoice->getErrors());

        // a received document keeps the reference of the issuer
        $invoice = $this->Invoices->patchEntity($this->receivedInvoice(), $this->invoiceData([
            'counter_id' => self::COUNTER_RECEIVED,
            'pmt_module' => '70',
        ] + $rf));
        $this->assertArrayNotHasKey('pmt_ref', $invoice->getErrors());
    }

    /**
     * A reference of a received document is the issuer's, so a wrong check digit does not
     * keep it from being recorded, while the general rules still apply.
     *
     * @return void
     */
    public function testValidationOfReceivedPaymentReference(): void
    {
        $invoice = $this->Invoices->patchEntity($this->receivedInvoice(), $this->invoiceData([
            'counter_id' => self::COUNTER_RECEIVED,
            'pmt_ref' => '0000002026020',
        ]));
        $this->assertArrayNotHasKey('pmt_ref', $invoice->getErrors());

        $invoice = $this->Invoices->patchEntity($this->receivedInvoice(), $this->invoiceData([
            'counter_id' => self::COUNTER_RECEIVED,
            'pmt_ref' => '12A',
        ]));
        $this->assertArrayHasKey('pmt_ref', $invoice->getErrors());
    }

    /**
     * Empty invoice of a counter of received documents.
     *
     * @return \Documents\Model\Entity\Invoice
     */
    private function receivedInvoice(): Invoice
    {
        $invoice = $this->Invoices->newEmptyEntity();
        $invoice->documents_counter = $this->Counters->get(self::COUNTER_RECEIVED);

        return $invoice;
    }

    /**
     * @return void
     */
    public function testPaymentReference(): void
    {
        $invoice = $this->Invoices->newEntity([
            'pmt_type' => 'SI',
            'pmt_module' => '12',
            'pmt_ref' => '0000002026023',
        ]);
        $this->assertSame('SI120000002026023', $invoice->paymentReference());
        $this->assertSame('SI12 0000002026023', $invoice->paymentReference(true));

        $invoice = $this->Invoices->newEntity([
            'pmt_type' => 'RF',
            'pmt_module' => '71',
            'pmt_ref' => '2348231',
        ]);
        $this->assertSame('RF712348231', $invoice->paymentReference());
        $this->assertSame('RF71 2348 231', $invoice->paymentReference(true));

        $invoice = $this->Invoices->newEmptyEntity();
        $this->assertSame('', $invoice->paymentReference());
        $this->assertSame('', $invoice->paymentReference(true));
    }

    /**
     * @param array<string, mixed> $payment Payment data of the invoice.
     * @return array<string, mixed>
     */
    private function invoiceData(array $payment = []): array
    {
        return $payment + [
            'counter_id' => self::COUNTER_ISSUED,
            'title' => 'Invoice with a reference',
            'dat_issue' => '2026-02-08',
            'dat_service' => '2026-02-08',
            'dat_expire' => '2026-02-16',
            'pmt_type' => 'SI',
            'pmt_module' => '12',
            'pmt_ref' => '0000002026023',
        ];
    }

    /**
     * The tax number finds the company's contact in any usual notation; a contact of another company is
     * never found.
     *
     * @return void
     */
    public function testFindContactIdByTaxNo(): void
    {
        /** @var \Documents\Model\Table\DocumentsClientsTable $Clients */
        $Clients = TableRegistry::getTableLocator()->get('Documents.DocumentsClients');

        foreach (['SI55736645', '55736645', 'SI 5573 6645', 'si55736645'] as $taxNo) {
            $this->assertSame(COMPANY_FIRST, $Clients->findContactIdByTaxNo(COMPANY_FIRST, $taxNo), $taxNo);
        }
        $this->assertNull($Clients->findContactIdByTaxNo(COMPANY_FIRST, 'SI55006787'));
        $this->assertNull($Clients->findContactIdByTaxNo(COMPANY_FIRST, ''));
        $this->assertNull($Clients->findContactIdByTaxNo(COMPANY_FIRST, null));
        $this->assertNull($Clients->findContactIdByTaxNo('', 'SI55736645'));

        // Two contacts with the same number in different notations: ambiguous, not linked.
        $Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $Contacts->updateAll(['tax_no' => '55736645'], ['id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a42']);
        $this->assertNull($Clients->findContactIdByTaxNo(COMPANY_FIRST, 'SI55736645'));
    }

    /**
     * A received invoice links its hand-written issuer to the CRM contact with the same tax number;
     * an issued invoice and an issuer picked from the CRM are left as they are.
     *
     * @return void
     */
    public function testReceivedInvoiceLinksIssuerByTaxNo(): void
    {
        $save = function (string $counterId, array $issuer): Invoice {
            $invoice = $this->Invoices->newEntity([
                'owner_id' => COMPANY_FIRST,
                'counter_id' => $counterId,
                'doc_type' => 'IV',
                'no' => 'T-' . uniqid(),
                'title' => 'Supplier invoice',
                'dat_issue' => '2026-11-24',
                'dat_service' => '2026-11-24',
                'dat_expire' => '2026-12-09',
                'issuer' => ['kind' => 'II', 'model' => 'Invoice', 'title' => 'Supplier d.o.o.'] + $issuer,
            ], ['associated' => ['Issuers']]);
            $this->assertNotFalse($this->Invoices->save($invoice), json_encode($invoice->getErrors()));

            return $this->Invoices->get($invoice->id, contain: ['Issuers']);
        };

        $received = $save(self::COUNTER_RECEIVED, ['tax_no' => 'SI 55736645']);
        $this->assertSame(COMPANY_FIRST, $received->issuer->contact_id);

        $picked = $save(self::COUNTER_RECEIVED, [
            'tax_no' => 'SI55736645',
            'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a45',
        ]);
        $this->assertSame('49a90cfe-fda4-49ca-b7ec-ca50783b5a45', $picked->issuer->contact_id);

        $unknown = $save(self::COUNTER_RECEIVED, ['tax_no' => 'SI55006787']);
        $this->assertNull($unknown->issuer->contact_id);

        $issued = $save(self::COUNTER_ISSUED, ['tax_no' => 'SI55736645']);
        $this->assertNull($issued->issuer->contact_id);
    }

    public function testAllocationLockLastsUntilOuterRollback(): void
    {
        $counter = $this->Counters->get(self::COUNTER_ISSUED);
        $db = $this->Counters->getConnection();
        $other = new Connection($db->config());
        $db->begin();
        try {
            $invoice = new Invoice(['counter_id' => $counter->id, 'owner_id' => $counter->owner_id]);
            $invoice->getNextCounterNo();
            $this->assertSame($counter->counter + 1, $invoice->counter);
            $other->execute('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $other->execute('SELECT counter FROM documents_counters WHERE id = ? FOR UPDATE', [$counter->id]);
                $this->fail('A second connection acquired the counter before the outer transaction ended.');
            } catch (QueryException $e) {
                $this->assertSame(1205, (int)($e->getPrevious()->errorInfo[1] ?? 0), $e->getMessage());
            }
        } finally {
            $db->rollback();
        }
        $this->assertSame($counter->counter, $this->Counters->get($counter->id)->counter);
        $other->getDriver()->disconnect();
    }

    public function testStaleCounterFormCannotResetAnIssuedSequence(): void
    {
        $counter = $this->Counters->get(self::COUNTER_ISSUED);
        $expected = $counter->counter;
        $this->Counters->updateAll(['counter' => $expected + 1], ['id' => $counter->id]);
        $counter->counter = 0;
        $this->assertFalse($this->Counters->save($counter, ['expectedCounter' => $expected]));
        $this->assertSame($expected + 1, $this->Counters->get($counter->id)->counter);
    }

    public function testDueDateTermsAtMonthEnd(): void
    {
        $counter = $this->Counters->get(self::COUNTER_ISSUED);
        $start = new Date('2026-01-31');
        foreach ([[null, '2026-02-08'], [0, '2026-01-31'], [7, '2026-02-07'], [30, '2026-03-02']] as [$days, $expected]) {
            $counter->pmt_days = $days;
            $this->assertSame($expected, $start->addDays($counter->paymentDays())->format('Y-m-d'));
        }
    }

    public function testLegacyCounterNamesAndArchivingAreReflectedForEveryReader(): void
    {
        $id = '1d53bc5b-de2d-4e85-b13b-81b39a97fc91';
        $this->Counters->updateAll(['kind' => 'travelorders'], ['id' => $id]);
        $visible = fn($user) => $this->Counters->rememberForUser($user, $this->Counters->find(), 'TravelOrders');
        $this->assertSame('TravelOrders', $visible(USER_COMMON)->first()->kind);
        $this->Counters->updateAll(['active' => false], ['id' => $id]);
        $this->assertTrue($visible(USER_ADMIN)->isEmpty());
        $this->assertTrue($visible(USER_COMMON)->isEmpty());
    }
}
