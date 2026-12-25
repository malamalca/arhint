<?php
declare(strict_types=1);

namespace Payrolls\Test\TestCase\Controller;

use Cake\Chronos\Chronos;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use DOMDocument;
use Expenses\Lib\RekImport;
use Payrolls\Lib\PayrollService;
use Payrolls\Lib\Rates;
use Payrolls\Lib\RekExport;
use Payrolls\Lib\SalaryCalculator;
use Payrolls\Model\Entity\PayrollRun;
use RuntimeException;

/**
 * Payroll runs: create a month, edit a payslip, book, reopen.
 */
class PayrollRunsControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Payrolls.PayrollEmployees',
        'plugin.Payrolls.PayrollRuns',
        'plugin.Payrolls.PayrollSlips',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.Accounts',
        'plugin.Expenses.Partners',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsAccounts',
    ];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        // Synthetic rates for the tests that exercise employment anniversaries across years.
        Configure::write('Payrolls.rates', ['2027-01-01' => Rates::BLOCKS['2026-01-01']]);
        Configure::write('Pdf.pdfEngine', 'TCPDF');
        Configure::write('Pdf.TCPDF', []);
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN)]);
        $this->enableCsrfToken();
        $this->enableSecurityToken();
    }

    /**
     * Creates the November 2026 payroll through the form.
     *
     * @return \Payrolls\Model\Entity\PayrollRun
     */
    private function createNovember(): PayrollRun
    {
        $this->post('/payrolls/payroll-runs/add', ['period' => '2026-11', 'payment_date' => '2026-12-15']);
        $this->assertRedirectContains('/payrolls/payroll-runs/view/');

        /** @var \Payrolls\Model\Entity\PayrollRun $run */
        $run = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns')->find()
            ->contain(['PayrollSlips' => ['Employees']])
            ->firstOrFail();

        return $run;
    }

    /**
     * Slips for active employees; hours proportional to working time and days of employment.
     *
     * @return void
     */
    public function testCreate(): void
    {
        $run = $this->createNovember();
        $this->assertSame(__d('payrolls', 'Payroll {0}', '11/2026'), $run->title);
        $this->assertEquals(168, $run->fund_hours);
        $this->assertCount(2, $run->payroll_slips);

        $slips = collection($run->payroll_slips)->indexBy('employee_id')->toArray();
        $janez = $slips[PAYROLL_EMPLOYEE_1];
        $this->assertEquals(168, $janez->hours_worked);
        $this->assertEquals(2068.00, $janez->gross);
        $this->assertEquals(1413.90, $janez->net);
        $this->assertEquals(2110.26, $janez->payout);

        // Ana: half time from 16 November: 11 working days x 4 h
        $ana = $slips[PAYROLL_EMPLOYEE_2];
        $this->assertEquals(44, $ana->hours_worked);
        $this->assertEquals(11, $ana->meal_days);
        // 1600 / 84 h x 44 h
        $this->assertEquals(838.10, $ana->gross);

        $this->post('/payrolls/payroll-runs/add', ['period' => '2026-11', 'payment_date' => '2026-12-15']);
        $this->assertFlashMessage(__d('payrolls', 'The payroll of {0} already exists.', '11/2026'));
    }

    /**
     * Editing a payslip recalculates it.
     *
     * @return void
     */
    public function testEditSlip(): void
    {
        $run = $this->createNovember();
        $slip = collection($run->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_1]);

        $this->get('/payrolls/payroll-runs/slip/' . $run->id . '/' . $slip->id);
        $this->assertResponseOk();

        $this->post('/payrolls/payroll-runs/slip/' . $run->id . '/' . $slip->id, [
            'hours_worked' => '152', 'hours_vacation' => '16', 'hours_sick' => '', 'sick_pct' => '',
            'hours_holiday' => '0', 'hours_overtime' => '0', 'bonus' => '0', 'meal_days' => '19',
            'commute_days' => '19', 'deductions' => '20,50', 'deductions_descript' => 'Sindikat',
        ]);
        $this->assertRedirectContains('/payrolls/payroll-runs/view/' . $run->id);

        $saved = TableRegistry::getTableLocator()->get('Payrolls.PayrollSlips')->get($slip->id);
        $this->assertEquals(2068.00, $saved->gross, 'annual leave is paid at the same hourly rate');
        $this->assertEquals(1413.90, $saved->net);
        $this->assertEquals(round(1413.90 + 19 * 7.96 + 19 * 25.20 - 20.50, 2), (float)$saved->payout);

        $this->get('/payrolls/payroll-runs/view/' . $run->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Janez Novak');

        $this->get('/payrolls/payroll-runs/payslip/' . $run->id . '/' . $slip->id);
        $this->assertResponseOk();
        $this->assertResponseContains('?pdf=inline');
    }

    /**
     * Booking creates a balanced draft booking order and locks the run; reopening deletes the draft.
     *
     * @return void
     */
    public function testBookAndReopen(): void
    {
        $this->addAccounts();
        $run = $this->createNovember();

        $this->post('/payrolls/payroll-runs/book/' . $run->id);
        $this->assertRedirectContains('/expenses/booking-orders/view/');

        $Runs = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns');
        $run = $Runs->get($run->id);
        $this->assertSame(PayrollRun::STATUS_BOOKED, $run->status);

        $order = TableRegistry::getTableLocator()->get('Expenses.BookingOrders')
            ->get($run->booking_order_id, contain: ['BookingOrderEntries']);
        $debit = array_sum(array_map(fn($e) => (float)$e->debit, $order->booking_order_entries));
        $credit = array_sum(array_map(fn($e) => (float)$e->credit, $order->booking_order_entries));
        $this->assertEqualsWithDelta($debit, $credit, 0.001);
        $this->assertSame('2026-11-30', $order->date_created->format('Y-m-d'));

        // Booked payslips cannot change
        $slipId = TableRegistry::getTableLocator()->get('Payrolls.PayrollSlips')->find()->firstOrFail()->id;
        $this->post('/payrolls/payroll-runs/slip/' . $run->id . '/' . $slipId, ['hours_worked' => '1']);
        $this->assertFlashMessage(__d('payrolls', 'The payroll is booked; reopen it to change it.'));

        $this->post('/payrolls/payroll-runs/reopen/' . $run->id);
        $run = $Runs->get($run->id);
        $this->assertSame(PayrollRun::STATUS_DRAFT, $run->status);
        $this->assertNull($run->booking_order_id);
        $this->assertFalse(TableRegistry::getTableLocator()->get('Expenses.BookingOrders')->exists(['id' => $order->id]));
    }

    /**
     * Other users than admins have no access.
     *
     * @return void
     */
    public function testNonAdminForbidden(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get('048acacf-d87c-4088-a3a7-4bab30f6a041')]);
        $this->get('/payrolls/payroll-runs');
        $this->assertResponseCode(403);
    }

    /**
     * Index and employee pages render.
     *
     * @return void
     */
    public function testPagesRender(): void
    {
        $this->get('/payrolls');
        $this->assertResponseOk();
        $this->get('/payrolls/payroll-employees');
        $this->assertResponseOk();
        $this->assertResponseContains('Janez Novak');
        $this->get('/payrolls/payroll-employees/edit/' . PAYROLL_EMPLOYEE_1);
        $this->assertResponseOk();

        $this->post('/payrolls/payroll-employees/edit', [
            'name' => 'Nova Oseba', 'base_gross' => '1.900,00', 'tax_no' => '1234 5678', 'weekly_hours' => '',
            'active' => '1', 'increased_allowance' => '1',
        ]);
        $this->assertResponseOk('decimal with thousands separator is rejected');
        $this->post('/payrolls/payroll-employees/edit', [
            'name' => 'Nova Oseba', 'base_gross' => '1900,50', 'tax_no' => '1234 5678', 'weekly_hours' => '',
            'active' => '1', 'increased_allowance' => '1',
        ]);
        $this->assertRedirect(['plugin' => 'Payrolls', 'controller' => 'PayrollEmployees', 'action' => 'index']);
        $saved = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees')->find()
            ->where(['name' => 'Nova Oseba'])->firstOrFail();
        $this->assertSame(COMPANY_FIRST, $saved->owner_id);
        $this->assertSame('12345678', $saved->tax_no);
        $this->assertEquals(1900.50, $saved->base_gross);
        $this->assertEquals(40, $saved->weekly_hours);
    }

    /**
     * Winter allowance run: statutory amount by employee, payslip, payment orders and SEPA file
     * as sent to the bank (BONU, reference, purpose "Zimski regres DECEMBER 2026").
     *
     * @return void
     */
    public function testWinterAllowanceRun(): void
    {
        $this->post('/payrolls/payroll-runs/add', [
            'kind' => PayrollRun::KIND_OTHER, 'period' => '2026-12', 'payment_date' => '2026-12-15',
        ]);
        $this->assertRedirectContains('/payrolls/payroll-runs/view/');

        /** @var \Payrolls\Model\Entity\PayrollRun $run */
        $run = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns')->find()
            ->contain(['PayrollSlips'])
            ->where(['kind' => PayrollRun::KIND_OTHER])
            ->firstOrFail();
        $this->assertSame(__d('payrolls', 'Winter allowance {0}', 'DECEMBER 2026'), $run->title);
        $slips = collection($run->payroll_slips)->indexBy('employee_id')->toArray();
        $this->assertEquals(740.94, $slips[PAYROLL_EMPLOYEE_1]->winter_allowance);
        $this->assertEquals(740.94, $slips[PAYROLL_EMPLOYEE_1]->payout);
        // Half time, half of November and all of December.
        $this->assertEqualsWithDelta(46.31, (float)$slips[PAYROLL_EMPLOYEE_2]->winter_allowance, 0.011);

        // A salary run of the same month is still possible
        $this->post('/payrolls/payroll-runs/add', ['period' => '2026-12', 'payment_date' => '2027-01-15']);
        $this->assertRedirectContains('/payrolls/payroll-runs/view/');

        $this->get('/payrolls/payroll-runs/payslip/' . $run->id . '/' . $slips[PAYROLL_EMPLOYEE_1]->id);
        $this->assertResponseOk();
        $this->assertResponseContains('?pdf=inline');

        $this->get('/payrolls/payroll-runs/printpayslips/' . $run->id);
        $this->assertResponseOk();
        $this->assertResponseContains('?pdf=inline');

        // the properties are editable while the run is a draft
        $this->get('/payrolls/payroll-runs/edit/' . $run->id);
        $this->assertResponseOk();
        $this->assertResponseContains('name="payment_reference"');
        $this->post('/payrolls/payroll-runs/edit/' . $run->id, [
            'payment_date' => '2026-12-15', 'payment_reference' => str_repeat('9', 36),
        ]);
        $this->assertFlashMessage(__d('payrolls', 'The payment reference is too long.'));
        $this->post('/payrolls/payroll-runs/edit/' . $run->id, [
            'payment_date' => '2026-12-15', 'payment_reference' => ' SI00 2510 ',
        ]);
        $this->assertRedirectContains('/payrolls/payroll-runs/view/');
        $Runs = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns');
        $this->assertSame('SI00 2510', $Runs->get($run->id)->payment_reference);

        $this->get('/payrolls/payroll-runs/view/' . $run->id);
        $this->assertResponseContains('SI00 2510');

        $this->get('/payrolls/payroll-runs/payments/' . $run->id);
        $this->assertResponseOk();
        $this->assertResponseContains('?pdf=inline');

        $this->get('/payrolls/payroll-runs/payments/' . $run->id . '?sepa=1');
        $this->assertRedirectContains('/payrolls/payroll-runs/view/');
        $this->assertFlashMessage(__d('payrolls', 'The employee {0} has no IBAN.', 'Ana Kranjc'));

        $Employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees');
        $ana = $Employees->get(PAYROLL_EMPLOYEE_2);
        $ana->iban = 'SI56020100012345678';
        $Employees->saveOrFail($ana);
        $this->post('/payrolls/payroll-runs/recalculate/' . $run->id);

        $this->get('/payrolls/payroll-runs/payments/' . $run->id . '?sepa=1');
        $this->assertResponseOk();
        $this->assertContentType('application/xml');
        $xml = (string)$this->_response->getBody();
        $this->assertStringContainsString('<IBAN>SI56242039010691883</IBAN>', $xml);
        $this->assertStringContainsString('<Id>55736645</Id>', $xml);
        $this->assertStringContainsString('<Ref>SI002510</Ref>', $xml);
        $this->assertStringContainsString('<Cd>BONU</Cd>', $xml);
        $this->assertStringContainsString('<AddtlRmtInf>' . $run->title . '</AddtlRmtInf>', $xml);
        $this->assertStringContainsString('<ReqdExctnDt>2026-12-15</ReqdExctnDt>', $xml);
        $this->assertStringContainsString('<NbOfTxs>2</NbOfTxs>', $xml);

        $this->get('/payrolls/payroll-runs/signatures/' . $run->id);
        $this->assertResponseOk();
        $this->assertResponseContains('?pdf=inline');

        // a new run takes the payment reference of the last run
        $this->post('/payrolls/payroll-runs/add', ['period' => '2027-01', 'payment_date' => '2027-02-15']);
        $this->assertRedirectContains('/payrolls/payroll-runs/view/');
        $january = $Runs->find()->where(['period' => '2027-01-01'])->firstOrFail();
        $this->assertSame('SI00 2510', $january->get('payment_reference'));
    }

    /**
     * Without a fixed percentage the seniority allowance follows the completed years of service
     * at the end of the month: 20 years (10 %) in November 2026, 21 years (10.5 %) in May 2027.
     *
     * @return void
     */
    public function testAutomaticSeniority(): void
    {
        $run = $this->createNovember();
        $janez = collection($run->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_1]);
        $result = $janez->resultData();
        $this->assertEquals(10, $result['employee']['seniority_pct']);
        $this->assertTrue($result['employee']['seniority_auto']);
        $this->assertSame([20, 7, 9], $result['employee']['service']);

        $this->post('/payrolls/payroll-runs/add', ['period' => '2027-05', 'payment_date' => '2027-06-15']);
        $may = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns')->find()
            ->contain(['PayrollSlips'])
            ->where(['period' => '2027-05-01'])
            ->firstOrFail();
        $slip = collection($may->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_1]);
        $this->assertEquals(10.5, $slip->resultData()['employee']['seniority_pct']);
        // 1880 x 1.105 for a full month
        $this->assertEquals(2077.40, $slip->gross);

        // A fixed percentage overrides the calculation
        $Employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees');
        $employee = $Employees->get(PAYROLL_EMPLOYEE_1);
        $employee = $Employees->patchEntity($employee, ['seniority_pct' => '12']);
        $Employees->saveOrFail($employee);
        $this->post('/payrolls/payroll-runs/recalculate/' . $may->id);
        $slip = TableRegistry::getTableLocator()->get('Payrolls.PayrollSlips')->get($slip->id);
        $this->assertEquals(12, $slip->resultData()['employee']['seniority_pct']);
        $this->assertFalse($slip->resultData()['employee']['seniority_auto']);

        // Clearing it in the form returns to the automatic calculation
        $employee = $Employees->patchEntity($employee, ['seniority_pct' => '']);
        $this->assertNull($employee->seniority_pct);
    }

    /**
     * Validates XML against the eDavki REK-O schema.
     *
     * @param string $xml XML.
     * @return \DOMDocument
     */
    private function assertValidRek(string $xml): DOMDocument
    {
        $doc = new DOMDocument();
        $doc->loadXML($xml);
        libxml_use_internal_errors(true);
        $valid = $doc->schemaValidate(dirname(__DIR__, 2) . '/Fixture/Files/xsd/REK_O_1.xsd');
        $errors = array_map(fn($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        $this->assertTrue($valid, implode("\n", $errors));

        return $doc;
    }

    /**
     * Item values of an employee in the analytical data.
     *
     * @param \DOMDocument $doc REK-O.
     * @param string $taxNo Tax number.
     * @return array<string, string>
     */
    private function rekItem(DOMDocument $doc, string $taxNo): array
    {
        foreach ($doc->getElementsByTagNameNS(RekExport::NS_PODO, 'AnalyticalDataItem') as $item) {
            $values = [];
            foreach ($item->getElementsByTagNameNS(RekExport::NS_PODO, '*') as $node) {
                $values[$node->localName] ??= $node->firstElementChild === null ? $node->textContent : '';
            }
            if ($values['A001'] === $taxNo) {
                return $values;
            }
        }
        $this->fail('No item ' . $taxNo);
    }

    /**
     * REK-O of the salary run: valid by the eDavki schema, the same amounts as the sample form,
     * and read back by Expenses RekImport into the same booking amounts.
     *
     * @return void
     */
    public function testRekSalary(): void
    {
        $run = $this->createNovember();
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertResponseOk();
        $this->assertContentType('xml');
        $this->assertHeaderContains('Content-Disposition', 'REK-O_1001_2026-11.xml');
        $xml = (string)$this->_response->getBody();
        $doc = $this->assertValidRek($xml);

        $janez = $this->rekItem($doc, '87654321');
        $expected = [
            'A003' => 'Janez', 'A003a' => 'Novak', 'A051' => '1101', 'A052' => '2068.00', 'A071O' => '320.54',
            'A072O' => '131.52', 'A072aO' => '39.36', 'A072bO' => '20.68', 'A073O' => '2.07', 'A074O' => '2.90',
            'A075O' => '517.07', 'A081O' => '183.02', 'A082O' => '135.66', 'A082aO' => '20.68',
            'A083O' => '2.07', 'A084O' => '1.24', 'A085O' => '10.96', 'A086O' => '353.63', 'A093' => '137.03',
            'B04' => '167.16', 'B05' => '529.20', 'M01U' => '168', 'M01Z' => '2068.00', 'S03' => '1880.00',
            'S05' => '188.00', 'S07' => '0.00', 'S08' => '1413.90', 'S09' => '168', 'A028_11' => 'true',
        ];
        $this->assertEquals($expected, array_intersect_key($janez, $expected));
        $this->assertStringContainsString('<F010>1001</F010>', $xml);
        $this->assertStringContainsString('<F011Start>11.2026</F011Start>', $xml);
        $this->assertStringContainsString('<F012>2026-12-15</F012>', $xml);
        $this->assertStringContainsString('SI5601100-8881000030 SI19 55736645-40002', $xml);

        $import = RekImport::parse($xml);
        $run = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns')->get($run->id, contain: ['PayrollSlips']);
        $calculated = SalaryCalculator::bookingAmounts(
            collection($run->payroll_slips)->map(fn($slip) => $slip->resultData())->toList(),
        );
        $this->assertEquals($calculated, array_intersect_key($import['amounts'], $calculated));
        $this->assertSame([], $import['warnings']);
        $this->assertSame(2, $import['recipients']);
    }

    /**
     * Taxable commuting above the Uredba is income 1104 linked to B05, with M05.
     *
     * @return void
     */
    public function testRekTaxableCommute(): void
    {
        $Employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees');
        $Employees->updateAll(['commute_km' => 10], ['id' => PAYROLL_EMPLOYEE_1]);
        $run = $this->createNovember();
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $doc = $this->assertValidRek((string)$this->_response->getBody());
        $xml = (string)$this->_response->getBody();
        $this->assertStringContainsString('A051>1104</', $xml);
        $this->assertStringContainsString('A054a>B05</', $xml);
        $janez = $this->rekItem($doc, '87654321');
        $this->assertSame('140.00', $janez['B05']);
        $this->assertSame('389.20', $janez['M05Z']);
        $this->assertSame('2068.00', $janez['M01Z']);
        $this->assertSame('1880.00', $janez['S03']);
        $this->assertSame([], RekImport::parse($xml)['warnings']);
    }

    /**
     * REK-O of the winter allowance: income type 1151, A051 1112, no contributions or tax.
     *
     * @return void
     */
    public function testRekWinterAllowance(): void
    {
        $this->post('/payrolls/payroll-runs/add', [
            'kind' => PayrollRun::KIND_OTHER, 'period' => '2026-12', 'payment_date' => '2026-12-15',
        ]);
        $run = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns')->find()->firstOrFail();
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertResponseOk((string)$this->_response->getBody());
        $xml = (string)$this->_response->getBody();
        $doc = $this->assertValidRek($xml);
        $this->assertStringContainsString('<F010>1151</F010>', $xml);
        $this->assertStringContainsString('<F011Start>01.2026</F011Start>', $xml);
        $this->assertStringContainsString('<F011End>12.2026</F011End>', $xml);
        $janez = $this->rekItem($doc, '87654321');
        $this->assertSame('1112', $janez['A051']);
        $this->assertSame('740.94', $janez['A052']);
        $this->assertSame('0.00', $janez['A093']);
        $this->assertArrayNotHasKey('Contribution', $janez);
        $this->assertArrayNotHasKey('S08', $janez);
        $this->assertEquals(787.25, RekImport::parse($xml)['amounts']['benefits']);
    }

    /**
     * Reject inconsistent results before export.
     *
     * @return void
     */
    public function testCorruptedSnapshotCannotBeExported(): void
    {
        $run = $this->createNovember();
        TableRegistry::getTableLocator()->get('Payrolls.PayrollSlips')->updateAll(
            ['result' => (string)json_encode(['gross' => 100, 'employee' => ['name' => 'X', 'tax_no' => null]])],
            ['payroll_run_id' => $run->id],
        );
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertRedirectContains('/payrolls/payroll-runs/view/' . $run->id);
        $this->assertFlashMessage(__d('payrolls', 'Inconsistent payroll totals. Recalculate the payroll.'));
    }

    /**
     * The form for a new payroll is a page, a bare form for the popup, and is opened from the
     * main menu of every page.
     *
     * @return void
     */
    public function testAddFormPopup(): void
    {
        $this->get('/payrolls/payroll-runs/add');
        $this->assertResponseOk();
        $this->assertResponseContains('name="payment_date"');
        $this->assertResponseContains('<html');

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/payrolls/payroll-runs/add');
        $this->assertResponseOk();
        $this->assertResponseContains('name="period"');
        $this->assertResponseNotContains('<html');

        $this->configRequest(['headers' => []]);
        $this->get('/payrolls');
        $this->assertResponseOk();
        $this->assertResponseContains('href="/payrolls/payroll-runs/add"');
        $this->assertResponseContains('modalPopup');
        $this->assertResponseNotContains('name="payment_date"');
        // In the top menu (rendered twice: desktop and its mobile copy), not in the sidebar
        $this->assertSame(2, substr_count((string)$this->_response->getBody(), 'href="/payrolls/payroll-runs/add"'));
    }

    private function addAccounts(): void
    {
        $accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        foreach (['470', '471', '472', '473', '4740', '4741', '250', '251', '252', '253', '262', '269'] as $code) {
            $accounts->saveOrFail($accounts->newEntity(['code' => $code, 'name' => 'Account ' . $code]));
        }
    }

    public function testStaleRunCannotBookTwiceEditOrDelete(): void
    {
        $this->addAccounts();
        $service = new PayrollService(COMPANY_FIRST, USER_ADMIN);
        $run = $this->createNovember();
        $stale = $service->get($run->id);
        $order = $service->book($run);
        $orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $count = $orders->find()->count();
        foreach (
            [
            fn() => $service->book($stale),
            fn() => $service->delete($stale),
            fn() => $service->updateRun($stale, ['title' => 'Changed']),
            fn() => $service->updateSlip($stale, $stale->payroll_slips[0]->id, ['bonus' => 100]),
            fn() => $service->recalculate($stale),
            ] as $action
        ) {
            try {
                $action();
                $this->fail('A stale draft changed a booked payroll.');
            } catch (RuntimeException $e) {
                $this->assertSame(__d('payrolls', 'The payroll is booked; reopen it to change it.'), $e->getMessage());
            }
        }
        $this->assertSame($order->id, $service->get($run->id)->booking_order_id);
        $this->assertSame($count, $orders->find()->count());
    }

    public function testEditRecalculatesAndRollsBackInvalidChanges(): void
    {
        $run = $this->createNovember();
        $service = new PayrollService(COMPANY_FIRST, USER_ADMIN);
        $url = '/payrolls/payroll-runs/edit/' . $run->id;
        $this->post($url, ['payment_date' => '2026-12-18', 'fund_hours' => '176']);
        $this->assertRedirectContains('/view/');
        $updated = $service->get($run->id);
        foreach ($updated->payroll_slips as $slip) {
            $result = $slip->resultData();
            $this->assertSame('2026-12-18', $result['rates_date']);
            $this->assertEquals(176 * $slip->employee->weekly_hours / 40, $result['input']['fund_hours']);
        }
        $service->assertReady($updated);
        foreach (
            [
            ['kind' => 'other'], ['fund_hours' => '0'], ['holiday_hours' => '-1'], ['fund_hours' => '160'],
            ['fund_hours' => '170x'], ['holiday_hours' => '200'], ['title' => str_repeat('T', 201)],
            ] as $invalid
        ) {
            $this->post($url, $invalid + ['payment_date' => '2026-12-20']);
            $this->assertRedirectContains('/view/');
            $saved = $service->get($run->id);
            $this->assertSame('salary', $saved->kind);
            $this->assertSame('2026-12-18', $saved->payment_date->format('Y-m-d'));
            $this->assertEquals(176, $saved->fund_hours);
            $this->assertSame($updated->payroll_slips[0]->result, $saved->payroll_slips[0]->result);
        }
    }

    public function testRekLowestBaseAndPartialEmployment(): void
    {
        $employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees');
        $employees->updateAll(['base_gross' => 1500, 'seniority_pct' => 0], ['id' => PAYROLL_EMPLOYEE_1]);
        $run = $this->createNovember();
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertResponseOk();
        $xml = (string)$this->_response->getBody();
        $doc = $this->assertValidRek($xml);
        $this->assertStringContainsString('A061>P02<', $xml);
        $janez = $this->rekItem($doc, '87654321');
        $this->assertSame('21.62', $janez['M08Z']);
        $this->assertSame(651.05, round((float)$janez['A075P'] + (float)$janez['A086P'], 2));
        $this->assertSame('2026-11-16', $this->rekItem($doc, '12345670')['M01OD']);
        $this->assertSame('2026-11-30', $this->rekItem($doc, '12345670')['M01DO']);
        $tags = ['F201P', 'F202P', 'F202aP', 'F202bP', 'F203P', 'F204P',
            'F301P', 'F302P', 'F302aP', 'F303P', 'F304P', 'F305P'];
        $sum = 0.0;
        foreach ($tags as $tag) {
            $sum += (float)$doc->getElementsByTagNameNS(RekExport::NS, $tag)->item(0)->textContent;
        }
        $expected = 0.0;
        foreach ($run->payroll_slips as $slip) {
            $expected += $slip->resultData()['employee_total'] + $slip->resultData()['employer_total'];
        }
        $this->assertEqualsWithDelta($expected, $sum, 0.001);
        $import = RekImport::parse($xml);
        $this->assertSame([], $import['warnings']);
        $this->assertEquals(SalaryCalculator::bookingAmounts(
            collection($run->payroll_slips)->map(fn($slip) => $slip->resultData())->toList(),
        ), $import['amounts']);
    }

    public function testRekWinterExcessNeedsConfirmationAndUsesCalculatedSplit(): void
    {
        $service = new PayrollService(COMPANY_FIRST, USER_ADMIN);
        $run = $service->create(new Date('2026-12-01'), new Date('2026-12-15'), null, 'other');
        $id = collection($run->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_1])->id;
        $service->updateSlip($run, $id, ['winter_allowance' => 1000]);
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertRedirectContains('/view/');
        $service->updateSlip($run, $id, ['performance_eligible' => true]);
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertResponseOk();
        $xml = (string)$this->_response->getBody();
        $this->assertValidRek($xml);
        $this->assertStringContainsString('A052>740.94<', $xml);
        $this->assertStringContainsString('A051>1111<', $xml);
        $this->assertStringContainsString('A052>259.06<', $xml);
        $this->assertStringContainsString('A061>P04<', $xml);
        $this->assertStringContainsString('A062>259.06<', $xml);
    }

    public function testFormerEmployeesAndWinterPaymentHistory(): void
    {
        $this->addAccounts();
        $employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees');
        $employees->updateAll(['date_end' => '2026-06-30'], ['id' => PAYROLL_EMPLOYEE_3]);
        $employees->updateAll(['full_winter_allowance' => true], ['id' => PAYROLL_EMPLOYEE_2]);
        $service = new PayrollService(COMPANY_FIRST, USER_ADMIN);
        $later = $service->create(new Date('2026-12-01'), new Date('2026-12-15'), null, 'other');
        $slips = collection($later->payroll_slips)->indexBy('employee_id')->toArray();
        $this->assertEquals(370.47, $slips[PAYROLL_EMPLOYEE_3]->payout);
        $this->assertEquals(92.62, $slips[PAYROLL_EMPLOYEE_2]->payout);
        $prior = $service->create(new Date('2026-11-01'), new Date('2026-11-20'), null, 'other');
        $first = collection($prior->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_1]);
        $this->assertEquals(0, $first->resultData()['input']['used_tax_free']);
        $service->updateSlip($prior, $first->id, ['winter_allowance' => 500]);
        $service->book($prior);
        $later = $service->recalculate($later);
        $second = collection($later->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_1]);
        $this->assertEquals(0, $second->resultData()['input']['used_winter']);
        $this->get('/payrolls/payroll-runs/rek/' . $later->id);
        $this->assertRedirectContains('/view/');
        $this->assertFlashMessage(__d('payrolls', 'Check payment order. Confirm earlier payments or reopen later bookings first.'));
        $now = Chronos::getTestNow();
        try {
            Chronos::setTestNow('2026-12-25 12:00:00');
            $this->post('/payrolls/payroll-runs/confirm-payment/' . $prior->id);
        } finally {
            Chronos::setTestNow($now);
        }
        $this->assertRedirectContains('/view/');
        $this->assertTrue($service->get($prior->id)->paid);
        $later = $service->recalculate($later);
        $second = collection($later->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_1]);
        $this->assertEquals(500, $second->resultData()['input']['used_tax_free']);
        $this->assertEquals(240.94, $second->resultData()['winter_exempt']);
        $this->assertEquals(500, $second->resultData()['performance_total']);
        $this->expectException(RuntimeException::class);
        $service->reopen($prior);
    }

    public function testMissingTaxNumberStillPreventsRek(): void
    {
        TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees')
            ->updateAll(['tax_no' => null], ['id' => PAYROLL_EMPLOYEE_1]);
        $run = $this->createNovember();
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertRedirectContains('/view/');
        $this->assertFlashMessage(__d('payrolls', '{0}: the tax number is missing.', 'Janez Novak'));
    }

    public function testPdfAuthorizationAndDownload(): void
    {
        $run = $this->createNovember();
        $url = '/payrolls/payroll-runs/payslip/' . $run->id . '/' . $run->payroll_slips[0]->id;
        $this->get($url . '?pdf=inline');
        $this->assertResponseOk();
        $this->assertContentType('application/pdf');
        $this->assertHeaderContains('Cache-Control', 'no-store');
        $this->assertStringStartsWith('%PDF-', (string)$this->_response->getBody());
        foreach (['printpayslips', 'signatures', 'payments'] as $action) {
            $this->get('/payrolls/payroll-runs/' . $action . '/' . $run->id . '?pdf=download');
            $this->assertResponseOk();
            $this->assertHeaderContains('Content-Disposition', 'attachment');
            $this->assertStringStartsWith('%PDF-', (string)$this->_response->getBody());
        }
        $users = TableRegistry::getTableLocator()->get('Users');
        $this->session(['Auth' => $users->get(USER_COMMON)]);
        $this->get($url . '?pdf=inline');
        $this->assertResponseCode(403);
        $admin = $users->get(USER_ADMIN);
        $admin->company_id = '00000000-0000-0000-0000-000000000099';
        $this->session(['Auth' => $admin]);
        $this->get($url . '?pdf=download');
        $this->assertResponseCode(404);
    }

    public function testGetCannotDeleteAndPostStillWorks(): void
    {
        $run = $this->createNovember();
        $employeeUrl = '/payrolls/payroll-employees/delete/' . PAYROLL_EMPLOYEE_3;
        $runUrl = '/payrolls/payroll-runs/delete/' . $run->id;
        $this->get($employeeUrl);
        $this->assertResponseCode(405);
        $this->get($runUrl);
        $this->assertResponseCode(405);
        $employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees');
        $runs = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns');
        $this->assertTrue($employees->exists(['id' => PAYROLL_EMPLOYEE_3]));
        $this->assertTrue($runs->exists(['id' => $run->id]));
        $this->post($employeeUrl);
        $this->assertFalse($employees->exists(['id' => PAYROLL_EMPLOYEE_3]));
        $this->post($runUrl);
        $this->assertFalse($runs->exists(['id' => $run->id]));
    }

    public function testInvalidDatesHoursAndReimbursements(): void
    {
        $employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees');
        $employee = $employees->get(PAYROLL_EMPLOYEE_2);
        $employee->date_end = new Date('2026-11-15');
        $this->assertFalse($employees->save($employee));
        $this->assertNotEmpty($employee->getError('date_end'));
        $run = $this->createNovember();
        $service = new PayrollService(COMPANY_FIRST, USER_ADMIN);
        $slip = collection($run->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_2]);
        foreach (['hours_vacation' => 1, 'meal_days' => 12, 'commute_days' => 12] as $field => $value) {
            try {
                $service->updateSlip($run, $slip->id, [$field => $value]);
                $this->fail('Invalid partial-month input accepted.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Ana Kranjc', $e->getMessage());
            }
        }
        $this->assertEquals(11, $service->get($run->id)->payroll_slips[0]->meal_days);
    }

    public function testNegativePaymentBlocksSepaAndBooking(): void
    {
        $run = $this->createNovember();
        $service = new PayrollService(COMPANY_FIRST, USER_ADMIN);
        $slip = collection($run->payroll_slips)->firstMatch(['employee_id' => PAYROLL_EMPLOYEE_2]);
        $service->updateSlip($run, $slip->id, ['deductions' => 1000]);
        $this->get('/payrolls/payroll-runs/payments/' . $run->id . '?sepa=1');
        $this->assertRedirectContains('/view/');
        $this->assertFlashMessage(__d('payrolls', 'The deductions exceed the pay.'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(__d('payrolls', 'The deductions exceed the pay.'));
        $service->book($run);
    }

    public function testCancelledSaveReportsFailure(): void
    {
        $run = $this->createNovember();
        $table = TableRegistry::getTableLocator()->get('Payrolls.PayrollSlips');
        $cancel = static function (EventInterface $event): void {
            $event->setResult(false);
            $event->stopPropagation();
        };
        $table->getEventManager()->on('Model.beforeSave', $cancel);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(__d('payrolls', 'The payslip could not be saved. Please, try again.'));
            (new PayrollService(COMPANY_FIRST, USER_ADMIN))->updateSlip($run, $run->payroll_slips[0]->id, ['bonus' => 20]);
        } finally {
            $table->getEventManager()->off('Model.beforeSave', $cancel);
        }
    }

    public function testStaleDraftIsRefusedAndBookedSnapshotStaysFrozen(): void
    {
        $this->addAccounts();
        $run = $this->createNovember();
        $employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees');
        $employees->updateAll(['base_gross' => 2100], ['id' => PAYROLL_EMPLOYEE_1]);
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertRedirectContains('/view/');
        $this->post('/payrolls/payroll-runs/book/' . $run->id);
        $this->assertRedirectContains('/view/');
        $service = new PayrollService(COMPANY_FIRST, USER_ADMIN);
        $this->assertTrue($service->get($run->id)->isEditable());
        $updated = $service->recalculate($run);
        $service->book($updated);
        $employees->updateAll(['base_gross' => 3000], ['id' => PAYROLL_EMPLOYEE_1]);
        $this->get('/payrolls/payroll-runs/rek/' . $run->id);
        $this->assertResponseOk();
        $doc = $this->assertValidRek((string)$this->_response->getBody());
        $this->assertSame('2310.00', $this->rekItem($doc, '87654321')['A052']);
    }

    public function testEmptySepaIsNotDownloaded(): void
    {
        $service = new PayrollService(COMPANY_FIRST, USER_ADMIN);
        $run = $service->create(new Date('2026-12-01'), new Date('2026-12-15'), null, 'other');
        foreach ($run->payroll_slips as $slip) {
            $service->updateSlip($run, $slip->id, ['winter_allowance' => 0]);
        }
        $this->get('/payrolls/payroll-runs/payments/' . $run->id . '?sepa=1');
        $this->assertRedirectContains('/view/');
        $this->assertFlashMessage(__d('payrolls', 'There are no positive payments.'));
    }

    public function testOlderRunsCanBeFoundByPageOrYear(): void
    {
        $runs = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns');
        for ($i = 0; $i < 37; $i++) {
            $date = (new Date('2023-01-01'))->addMonths($i);
            $runs->saveOrFail(new PayrollRun([
                'owner_id' => COMPANY_FIRST,
                'period' => $date,
                'payment_date' => $date,
                'kind' => 'salary',
                'title' => 'Archive' . $date->format('Ym'),
            ]));
        }
        $this->get('/payrolls/payroll-runs?page=2');
        $this->assertResponseOk();
        $this->assertResponseContains('Archive202301');
        $this->get('/payrolls/payroll-runs?year=2023');
        $this->assertResponseOk();
        $this->assertResponseContains('Archive202301');
        $this->assertResponseNotContains('Archive202401');
    }
}
