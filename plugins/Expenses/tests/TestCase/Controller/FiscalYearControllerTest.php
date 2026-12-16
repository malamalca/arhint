<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Controller;

use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Fiscal year page with the year-end closing and the DDPO estimate.
 */
class FiscalYearControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.Accounts',
        'plugin.Expenses.Partners',
        'plugin.Crm.Contacts',
    ];

    /**
     * The page renders, keeps the entered adjustments and prefills the tax.
     *
     * @return void
     */
    public function testIndexWithDdpo(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN)]);

        $this->get('/expenses/fiscal-year?closing_year=2025&non_deductible=1000&rate=20');

        $this->assertResponseOk();
        $this->assertResponseContains('name="non_deductible"');
        $this->assertResponseContains('value="1000"');
        // Fixture has no posted results in 2025: tax base 1000, tax 20 % = 200.
        $this->assertResponseContains('name="tax"');
        $this->assertResponseContains('value="200.00"');
    }
}
