<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\ORM\Entity;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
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
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.DocumentsClients',
    ];

    /**
     * Builds an in-memory invoice.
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

        return new Entity([
            'documents_counter' => new Entity(['direction' => $direction]),
            'invoices_taxes' => array_map(fn($t) => new Entity(['vat_percent' => $t[0], 'base' => $t[1]]), $taxes),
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
     * @return void
     */
    public function testCreditNoteAndRounding(): void
    {
        $lines = InvoiceBooking::propose($this->invoice('received', [[22, -10.01]], -12.22));
        $this->assertSame(10.01, $lines[0]['credit']);
        $this->assertSame(12.22, $lines[2]['debit']);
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
