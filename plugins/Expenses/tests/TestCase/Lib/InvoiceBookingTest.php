<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\ORM\Entity;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Documents\Model\Entity\InvoicesItem;
use Expenses\Lib\InvoiceBooking;
use Expenses\Model\Entity\BookingRule;
use Expenses\Model\Entity\BookingRuleAccountEntry;
use Expenses\Service\BookingRuleMatcher;

/**
 * Booking proposals for invoices.
 */
class InvoiceBookingTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Expenses.Accounts',
        'plugin.Expenses.Partners',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.BookingRules',
        'plugin.Expenses.BookingRuleFilters',
        'plugin.Expenses.BookingRuleAccountEntries',
        'plugin.Crm.Contacts',
        'plugin.Documents.Invoices',
        'plugin.Documents.InvoicesTaxes',
        'plugin.Documents.InvoicesItems',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.DocumentsClients',
    ];

    /**
     * Builds an in-memory invoice: a received one with a tax breakdown, an issued one with line items
     * (its invoices_taxes stay empty, as in the application).
     *
     * @param string $direction received|issued
     * @param array<array{0: float, 1: float}> $taxes [percent, base] pairs
     * @param float $total Invoice total
     * @param string $country Counterparty country code
     * @return \Cake\ORM\Entity
     */
    private function invoice(string $direction, array $taxes, float $total, string $country = 'SI'): Entity
    {
        $client = new Entity(['country_code' => $country, 'title' => 'Client']);
        $received = $direction === 'received';

        return new Entity([
            'documents_counter' => new Entity(['direction' => $direction]),
            'invoices_taxes' => $received
                ? array_map(fn($t) => new Entity(['vat_percent' => $t[0], 'base' => $t[1]]), $taxes)
                : [],
            'invoices_items' => $received
                ? []
                : array_map(fn($t) => new InvoicesItem(
                    ['qty' => 1, 'price' => $t[1], 'discount' => 0, 'vat_percent' => $t[0]],
                ), $taxes),
            'net_total' => array_sum(array_column($taxes, 1)),
            'total' => $total,
            'issuer' => $client,
            'receiver' => $client,
        ]);
    }

    /**
     * @param array<array{account_id: int|null, debit: float, credit: float}> $lines Lines.
     * @return void
     */
    private function assertBalanced(array $lines): void
    {
        $this->assertEqualsWithDelta(
            array_sum(array_column($lines, 'debit')),
            array_sum(array_column($lines, 'credit')),
            0.001,
        );
    }

    /**
     * @return void
     */
    public function testReceivedInvoiceWithTwoRates(): void
    {
        $invoice = $this->invoice('received', [[22, 100], [9.5, 50]], 176.75);

        $amounts = InvoiceBooking::amounts($invoice);
        $this->assertSame(22.0, $amounts['vat_22']);
        $this->assertSame(4.75, $amounts['vat_9_5']);
        $this->assertSame(26.75, $amounts['vat_total']);

        $lines = InvoiceBooking::propose($invoice);
        $this->assertCount(5, $lines);
        $this->assertSame(100.0, $lines[0]['debit']);
        $this->assertNull($lines[0]['account_id'], 'cost account is chosen by the user');
        $this->assertSame(22.0, $lines[1]['debit']);
        $this->assertSame(176.75, $lines[4]['credit']);
        $this->assertBalanced($lines);
    }

    /**
     * A received invoice from the EU without VAT gets self-assessed input and output VAT (22 %).
     *
     * @return void
     */
    public function testReverseChargeOnReceivedEuInvoice(): void
    {
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        $input = $Accounts->saveOrFail($Accounts->newEntity(['code' => '1605', 'name' => 'Vstopni DDV EU']));
        $output = $Accounts->saveOrFail($Accounts->newEntity(['code' => '2605', 'name' => 'Obračunani DDV EU']));

        $invoice = $this->invoice('received', [[0, 200]], 200.0, 'DE');
        $this->assertSame(['base' => 200.0, 'vat' => 44.0], InvoiceBooking::reverseCharge($invoice));

        $lines = InvoiceBooking::propose($invoice);
        $this->assertCount(4, $lines);
        $this->assertSame([$input->id, 44.0, 0.0], [$lines[2]['account_id'], $lines[2]['debit'], $lines[2]['credit']]);
        $this->assertSame([$output->id, 0.0, 44.0], [$lines[3]['account_id'], $lines[3]['debit'], $lines[3]['credit']]);
        $this->assertBalanced($lines);

        // Domestic invoices and foreign ones with VAT are not self-assessed.
        $this->assertSame(0.0, InvoiceBooking::reverseCharge($this->invoice('received', [[0, 200]], 200.0))['vat']);
        $this->assertSame(0.0, InvoiceBooking::reverseCharge($this->invoice('received', [[22, 100]], 122.0, 'AT'))['vat']);
        $this->assertSame(0.0, InvoiceBooking::reverseCharge($this->invoice('issued', [[0, 200]], 200.0, 'DE'))['vat']);
    }

    /**
     * @return void
     */
    public function testIssuedInvoiceToEu(): void
    {
        $lines = InvoiceBooking::propose($this->invoice('issued', [[0, 500]], 500.0, 'DE'));

        $this->assertCount(2, $lines);
        $this->assertSame(500.0, $lines[0]['debit']);
        $this->assertSame(500.0, $lines[1]['credit']);
    }

    /**
     * An issued invoice made of line items has no tax breakdown: rates come from the items.
     *
     * @return void
     */
    public function testIssuedInvoiceWithItemsOnly(): void
    {
        $client = new Entity(['country_code' => 'SI', 'title' => 'Client']);
        $invoice = new Entity([
            'documents_counter' => new Entity(['direction' => 'issued']),
            'invoices_taxes' => [],
            'invoices_items' => [
                new InvoicesItem(['qty' => 1, 'price' => 180, 'discount' => 0, 'vat_percent' => 22]),
                new InvoicesItem(['qty' => 3, 'price' => 33.33, 'discount' => 10, 'vat_percent' => 22]),
                new InvoicesItem(['qty' => 2, 'price' => 50, 'discount' => 0, 'vat_percent' => 9.5]),
            ],
            'net_total' => 369.99,
            'total' => 438.89,
            'issuer' => $client,
            'receiver' => $client,
        ]);

        // 180 + round(99.99 - 9.999, 2) = 269.99; VAT 39.60 + round(19.7978, 2) = 59.40; total 438.89.
        $this->assertSame([
            '22' => ['percent' => 22.0, 'base' => 269.99, 'vat' => 59.4],
            '9_5' => ['percent' => 9.5, 'base' => 100.0, 'vat' => 9.5],
        ], InvoiceBooking::rates($invoice));

        $lines = InvoiceBooking::propose($invoice);
        $this->assertCount(5, $lines);
        $this->assertSame(438.89, $lines[0]['debit']);
        $this->assertSame(269.99, $lines[1]['credit']);
        $this->assertSame(59.4, $lines[2]['credit']);
        $this->assertBalanced($lines);
    }

    /**
     * @return void
     */
    public function testCreditNoteAndRounding(): void
    {
        $lines = InvoiceBooking::propose($this->invoice('received', [[22, -10.01]], -12.22));
        $this->assertSame(10.01, $lines[0]['credit']);
        $this->assertSame(12.22, $lines[2]['debit']);
        $this->assertBalanced($lines);

        // Issued credit note: VAT from the negative line item.
        $lines = InvoiceBooking::propose($this->invoice('issued', [[22, -100]], -122.0));
        $this->assertCount(3, $lines);
        $this->assertSame(122.0, $lines[0]['credit']);
        $this->assertSame(100.0, $lines[1]['debit']);
        $this->assertSame(22.0, $lines[2]['debit']);
        $this->assertBalanced($lines);
    }

    /**
     * @return void
     */
    public function testRuleCanUseNegatedInvoiceAmounts(): void
    {
        $invoice = $this->invoice('received', [[22, 100]], 122.0);
        InvoiceBooking::applyAmounts($invoice);

        $rule = new BookingRule(['booking_rule_account_entries' => [
            new BookingRuleAccountEntry(['account_id' => 1, 'value' => 'net_total']),
            new BookingRuleAccountEntry(['account_id' => 2, 'value' => 'vat_22']),
            new BookingRuleAccountEntry(['account_id' => 1, 'value' => '-total']),
        ]]);
        $proposed = (new BookingRuleMatcher())->buildProposedEntries($rule, $invoice);

        $this->assertSame('100.00', $proposed[0]['debit']);
        $this->assertSame('22.00', $proposed[1]['debit']);
        $this->assertSame('122.00', $proposed[2]['credit']);
    }

    /**
     * @return void
     */
    public function testLinksPageProposesInvoiceBooking(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN)]);

        $this->get('/expenses/booking-orders/links?model=Invoice&foreignid=d0d59a31-6de7-4eb4-8230-ca09113a7fe5'
            . '&bookingid=' . BOOKING_ORDER_1);

        $this->assertResponseOk();
        $this->assertResponseContains('122.00');
        $this->assertResponseContains('22.00');
    }
}
