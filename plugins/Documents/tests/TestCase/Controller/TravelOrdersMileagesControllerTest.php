<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Documents\Controller\TravelOrdersMileagesController Test Case
 */
class TravelOrdersMileagesControllerTest extends TestCase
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
     * TravelOrdersMileage UUID from fixture
     */
    private const MILEAGE_ID = 'b1c23456-7890-4bcd-8f12-345678901234';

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
     * Test edit GET - new mileage form
     *
     * @return void
     */
    public function testEditNew(): void
    {
        $this->login(USER_ADMIN);
        $this->fetchTable('Documents.TravelOrders')->updateAll([
            'departure' => '2026-03-10 06:15:00',
            'arrival' => '2026-03-11 20:45:00',
            'descript' => "Ljubljana - Koper - Ljubljana\nBusiness meeting",
        ], ['id' => self::TRAVEL_ORDER_ID]);
        $this->get('/documents/travel-orders-mileages/edit?travel_order_id=' . self::TRAVEL_ORDER_ID);
        $this->assertResponseOk();
        $this->assertResponseContains('value="2026-03-10T06:15"');
        $this->assertResponseContains('value="2026-03-11T20:45"');
        $this->assertResponseContains('value="0.43"');
        $this->assertResponseContains('value="Ljubljana - Koper - Ljubljana"');
        $this->assertResponseNotContains('Business meeting');
    }

    public function testRouteConfigurationAndInvalidInput(): void
    {
        $this->login(USER_ADMIN);
        $previous = Configure::read('ORS_API_KEY');
        try {
            Configure::write('ORS_API_KEY', 'test-server-side-key');
            $this->get('/documents/travel-orders-mileages/edit?travel_order_id=' . self::TRAVEL_ORDER_ID);
            $this->assertResponseOk();
            $this->assertResponseContains('id="calculate-route"');
            $this->assertResponseNotContains('test-server-side-key');
            $this->enableSecurityToken();
            $this->enableCsrfToken();
            $url = '/documents/travel-orders-mileages/distance/' . self::TRAVEL_ORDER_ID;
            $this->post($url, ['route' => 'Ljubljana']);
            $this->assertResponseCode(422);
            Configure::write('ORS_API_KEY', '');
            $this->post($url, ['route' => 'Ljubljana - Koper']);
            $this->assertResponseCode(503);
        } finally {
            if ($previous === null) {
                Configure::delete('ORS_API_KEY');
            } else {
                Configure::write('ORS_API_KEY', $previous);
            }
        }
    }

    /**
     * Test edit GET - existing mileage
     *
     * @return void
     */
    public function testEditExisting(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders-mileages/edit/' . self::MILEAGE_ID);
        $this->assertResponseOk();
    }

    /**
     * Test edit POST - save new mileage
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
            'start_time' => '2015-02-11 08:00:00',
            'end_time' => '2015-02-11 12:00:00',
            'road_description' => 'Ljubljana - Maribor',
            'distance_km' => '130',
            'price_per_km' => '0.21',
            'redirect' => '',
        ];

        $this->post('/documents/travel-orders-mileages/edit', $data);
        $this->assertRedirect();
    }

    /**
     * Test edit POST - update existing mileage
     *
     * @return void
     */
    public function testEditPostExisting(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $data = [
            'id' => self::MILEAGE_ID,
            'travel_order_id' => self::TRAVEL_ORDER_ID,
            'road_description' => 'Ljubljana - Zagreb - updated',
            'distance_km' => '145',
            'price_per_km' => '0.21',
            'redirect' => '',
        ];

        $this->post('/documents/travel-orders-mileages/edit/' . self::MILEAGE_ID, $data);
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
        $this->post('/documents/travel-orders-mileages/delete/' . self::MILEAGE_ID);
        $this->assertRedirect();
    }
}
