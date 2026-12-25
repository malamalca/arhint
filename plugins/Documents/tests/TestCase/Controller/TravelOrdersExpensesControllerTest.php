<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Controller;

use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Documents\Controller\TravelOrdersExpensesController Test Case
 */
class TravelOrdersExpensesControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    public array $fixtures = [
        'Users' => 'app.Users',
        'TravelOrders' => 'plugin.Documents.TravelOrders',
        'TravelOrdersExpenses' => 'plugin.Documents.TravelOrdersExpenses',
        'TravelOrdersMileages' => 'plugin.Documents.TravelOrdersMileages',
        'DocumentsCounters' => 'plugin.Documents.DocumentsCounters',
        'DocumentsClients' => 'plugin.Documents.DocumentsClients',
        'DocumentsLinks' => 'plugin.Documents.DocumentsLinks',
        'Attachments' => 'app.Attachments',
    ];

    /**
     * TravelOrder UUID from fixture
     */
    private const TRAVEL_ORDER_ID = 'a1b23456-7890-4bcd-8f12-345678901234';

    /**
     * TravelOrdersExpense UUID from fixture
     */
    private const EXPENSE_ID = 'c1d23456-7890-4bcd-8f12-345678901234';

    public function setUp(): void
    {
        parent::setUp();
        $this->configRequest([
            'environment' => [
                'SERVER_NAME' => 'localhost',
            ],
        ]);
    }

    /**
     * @return void
     */
    private function login(string $userId): void
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);
        $this->session(['Auth' => $user]);
    }

    /**
     * Test edit GET - new expense form
     *
     * @return void
     */
    public function testEditNew(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders-expenses/edit?travel_order_id=' . self::TRAVEL_ORDER_ID);
        $this->assertResponseOk();
        $this->assertResponseContains('value="2015-02-10T06:00"');
        $this->assertResponseContains('value="2015-02-10T20:00"');
        $this->assertResponseContains('value="EUR"');
        $this->assertResponseContains('data-expense-fields="daily"');
        $this->assertResponseContains('data-expense-fields="foreign"');
        $this->assertResponseContains('data-expense-fields="receipt"');
    }

    /**
     * Test edit GET - existing expense
     *
     * @return void
     */
    public function testEditExisting(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders-expenses/edit/' . self::EXPENSE_ID);
        $this->assertResponseOk();
    }

    /**
     * Test edit POST - save new expense
     *
     * @return void
     */
    public function testEditPost(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $data = [
            'id' => '',
            'travel_order_id' => self::TRAVEL_ORDER_ID,
            'type' => 'Parking',
            'category' => 'parking',
            'destination' => 'ZDA',
            'breakfast' => '1',
            'exchange_rate' => '1.23',
            'rate_source' => 'ECB',
            'rate_date' => '2015-02-10',
            'description' => 'Parking fee Zagreb',
            'quantity' => '1',
            'price' => '5.00',
            'currency' => 'EUR',
            'redirect' => '',
        ];

        $this->post('/documents/travel-orders-expenses/edit', $data);
        $this->assertRedirect();
        $saved = $this->fetchTable('Documents.TravelOrdersExpenses')->find()
            ->where(['description' => 'Parking fee Zagreb'])->firstOrFail();
        $this->assertNull($saved->destination);
        $this->assertFalse($saved->breakfast);
        $this->assertNull($saved->exchange_rate);
        $this->assertNull($saved->rate_source);
        $this->assertNull($saved->rate_date);
    }

    /**
     * Test edit POST - update existing expense
     *
     * @return void
     */
    public function testEditPostExisting(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $data = [
            'id' => self::EXPENSE_ID,
            'travel_order_id' => self::TRAVEL_ORDER_ID,
            'type' => 'Toll',
            'description' => 'Highway toll - updated',
            'quantity' => '1',
            'price' => '17.00',
            'currency' => 'EUR',
            'redirect' => '',
        ];

        $this->post('/documents/travel-orders-expenses/edit/' . self::EXPENSE_ID, $data);
        $this->assertRedirect();
    }

    /**
     * Test delete method
     *
     * @return void
     */
    public function testDelete(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post('/documents/travel-orders-expenses/delete/' . self::EXPENSE_ID);
        $this->assertRedirect();
    }
}
