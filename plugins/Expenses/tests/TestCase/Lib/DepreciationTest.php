<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Expenses\Lib\Depreciation;
use Expenses\Model\Entity\FixedAsset;
use RuntimeException;

/**
 * Fixed assets and depreciation.
 */
class DepreciationTest extends TestCase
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
        'plugin.Expenses.BookingRuleAccountEntries',
        'plugin.Expenses.FixedAssets',
        'plugin.Crm.Contacts',
    ];

    /**
     * Account ids by code.
     *
     * @var array<string, int>
     */
    private array $ids = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        foreach (['040', '050', '432'] as $code) {
            $this->ids[$code] = $Accounts->saveOrFail($Accounts->newEntity(['code' => $code, 'name' => 'Account ' . $code]))->id;
        }
    }

    /**
     * Saves a computer: cost 1200, 20 % (240 a year), in use since 15.3.2026.
     *
     * @param array<string, mixed> $data Overrides.
     * @return \Expenses\Model\Entity\FixedAsset
     */
    private function computer(array $data = []): FixedAsset
    {
        $Assets = TableRegistry::getTableLocator()->get('Expenses.FixedAssets');
        $asset = $Assets->newEntity($data + [
            'no' => '001',
            'title' => 'Computer',
            'account_id' => $this->ids['040'],
            'date_in_use' => '2026-03-15',
            'cost' => '1200.00',
            'rate' => '20',
            'opening_depreciation' => '',
        ]);
        $asset->owner_id = COMPANY_FIRST;
        $Assets->saveOrFail($asset);

        /** @var \Expenses\Model\Entity\FixedAsset $saved */
        $saved = $Assets->get($asset->id);

        return $saved;
    }

    /**
     * @return void
     */
    public function testDefaultAccountsAndMonths(): void
    {
        $asset = $this->computer();
        $this->assertSame($this->ids['050'], $asset->correction_account_id);
        $this->assertSame($this->ids['432'], $asset->expense_account_id);

        $this->assertSame(0, Depreciation::months($asset, Date::create(2026, 3, 31)));
        $this->assertSame(9, Depreciation::months($asset, Date::create(2026, 12, 31)));
        $this->assertSame(180.0, Depreciation::accumulated($asset, Date::create(2026, 12, 31)));
        $this->assertSame(1200.0, Depreciation::accumulated($asset, Date::create(2040, 12, 31)), 'capped at cost');

        $asset->date_disposed = Date::create(2026, 10, 10);
        $this->assertSame(6, Depreciation::months($asset, Date::create(2026, 12, 31)), 'until the month before disposal');
    }

    /**
     * @return void
     */
    public function testCumulativeBooking(): void
    {
        $asset = $this->computer();
        $depreciation = new Depreciation(COMPANY_FIRST, USER_ADMIN);
        $Orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $Entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');

        $q2 = $depreciation->createBooking(2026, 'Q2');
        $this->assertSame('depreciation', $q2->kind);
        $lines = $Entries->find()->where(['booking_order_id' => $q2->id])->orderBy(['no'])->all()->toList();
        $this->assertCount(2, $lines);
        $this->assertSame($this->ids['432'], $lines[0]->account_id);
        $this->assertEquals(60, $lines[0]->debit);
        $this->assertSame($this->ids['050'], $lines[1]->account_id);
        $this->assertEquals(60, $lines[1]->credit);
        $this->assertSame($asset->id, $lines[1]->foreign_id);

        $order = $Orders->get($q2->id);
        $order->status = 'posted';
        $this->assertNotFalse($Orders->save($order));

        $year = $depreciation->createBooking(2026, 'Y');
        $this->assertEquals(120, $Entries->find()->where(['booking_order_id' => $year->id, 'no' => 1])->first()->debit);
        $this->assertSame(60.0, $depreciation->booked([$asset], null, true)[$asset->id], 'posted only');

        // Recreating the draft does not count its own entries.
        $again = $depreciation->createBooking(2026, 'Y');
        $this->assertSame($year->id, $again->id);
        $this->assertEquals(120, $Entries->find()->where(['booking_order_id' => $year->id, 'no' => 1])->first()->debit);

        // The asset cannot be deleted once depreciation is booked.
        $Assets = TableRegistry::getTableLocator()->get('Expenses.FixedAssets');
        $this->assertFalse($Assets->delete($asset));
    }

    /**
     * @return void
     */
    public function testOpeningDepreciationAndNothingToBook(): void
    {
        $this->computer(['date_in_use' => '2020-01-10', 'opening_depreciation' => '1200.00']);
        $this->expectException(RuntimeException::class);
        (new Depreciation(COMPANY_FIRST, USER_ADMIN))->createBooking(2026, 'Y');
    }

    /**
     * @return void
     */
    public function testPages(): void
    {
        $this->computer();
        $Users = TableRegistry::getTableLocator()->get('Users');
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->session(['Auth' => $Users->get(USER_COMMON)]);
        $this->get('/expenses/fixed-assets?year=2026&period=Y');
        $this->assertResponseOk();
        $this->assertResponseContains('Computer');
        $this->get('/expenses/fixed-assets/edit');
        $this->assertResponseCode(403);

        $this->session(['Auth' => $Users->get(USER_ADMIN)]);
        $this->get('/expenses/fixed-assets/edit');
        $this->assertResponseOk();
        $this->post('/expenses/fixed-assets/edit', [
            'title' => 'Car',
            'account_id' => $this->ids['040'],
            'date_in_use' => '2026-06-01',
            'cost' => '20000',
            'rate' => '12.5',
        ]);
        $this->assertRedirect(['plugin' => 'Expenses', 'controller' => 'FixedAssets', 'action' => 'index']);

        $this->post('/expenses/fixed-assets/depreciate', ['year' => 2026, 'period' => 'Y']);
        $this->assertRedirectContains('/expenses/booking-orders/view/');
    }
}
