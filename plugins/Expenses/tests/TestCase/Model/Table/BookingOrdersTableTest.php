<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Model\Table;

use AccountsSeed;
use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Expenses\Model\Table\BookingOrderEntriesTable;
use Expenses\Model\Table\BookingOrdersTable;
use ReflectionClassConstant;

/**
 * Posting rules: balance, immutability of posted orders, numbering and account deletion.
 */
class BookingOrdersTableTest extends TestCase
{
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
        'plugin.Expenses.BookingRules',
        'plugin.Expenses.BookingRuleAccountEntries',
    ];

    protected BookingOrdersTable $BookingOrders;

    protected BookingOrderEntriesTable $Entries;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        /** @var \Expenses\Model\Table\BookingOrdersTable $orders */
        $orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $this->BookingOrders = $orders;
        /** @var \Expenses\Model\Table\BookingOrderEntriesTable $entries */
        $entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
        $this->Entries = $entries;
    }

    /**
     * @return void
     */
    public function testPostBalancedOrder(): void
    {
        $order = $this->BookingOrders->get(BOOKING_ORDER_1);
        $order->status = 'posted';
        $this->assertNotFalse($this->BookingOrders->save($order));
    }

    /**
     * @return void
     */
    public function testPostUnbalancedOrderFails(): void
    {
        $entry = $this->Entries->get(BOOKING_ORDER_ENTRY_2);
        $entry->credit = '90.00';
        $this->Entries->saveOrFail($entry);

        $order = $this->BookingOrders->get(BOOKING_ORDER_1);
        $order->status = 'posted';
        $this->assertFalse($this->BookingOrders->save($order));
        $this->assertArrayHasKey('balanced', $order->getError('status'));
    }

    /**
     * @return void
     */
    public function testPostOrderWithoutEntriesFails(): void
    {
        $this->Entries->deleteAll(['booking_order_id' => BOOKING_ORDER_1]);

        $order = $this->BookingOrders->get(BOOKING_ORDER_1);
        $order->status = 'posted';
        $this->assertFalse($this->BookingOrders->save($order));
    }

    /**
     * @return void
     */
    public function testPostedOrderIsImmutable(): void
    {
        $order = $this->BookingOrders->get(BOOKING_ORDER_2);
        $order->title = 'Changed';
        $this->assertFalse($this->BookingOrders->save($order));
        $this->assertArrayHasKey('postedIsImmutable', $order->getError('status'));
    }

    /**
     * @return void
     */
    public function testStatusTransitions(): void
    {
        $order = $this->BookingOrders->get(BOOKING_ORDER_1);
        $order->status = 'locked';
        $this->assertFalse($this->BookingOrders->save($order), 'draft -> locked is not allowed');

        $order = $this->BookingOrders->get(BOOKING_ORDER_2);
        $order->status = 'draft';
        $this->assertNotFalse($this->BookingOrders->save($order), 'posted -> draft is allowed');

        $this->BookingOrders->updateAll(['status' => 'locked'], ['id' => BOOKING_ORDER_2]);
        $order = $this->BookingOrders->get(BOOKING_ORDER_2);
        $order->status = 'draft';
        $this->assertFalse($this->BookingOrders->save($order), 'locked is final');
    }

    /**
     * @return void
     */
    public function testDeleteOnlyDraft(): void
    {
        $this->assertFalse($this->BookingOrders->delete($this->BookingOrders->get(BOOKING_ORDER_2)));
        $this->assertTrue($this->BookingOrders->delete($this->BookingOrders->get(BOOKING_ORDER_1)));
    }

    /**
     * @return void
     */
    public function testEntriesOfPostedOrderAreProtected(): void
    {
        $entry = $this->Entries->newEntity([
            'booking_order_id' => BOOKING_ORDER_2,
            'account_id' => 1,
            'no' => 1,
            'debit' => '10.00',
            'credit' => '0.00',
        ]);
        $this->assertFalse($this->Entries->save($entry));

        $this->BookingOrders->updateAll(['status' => 'posted'], ['id' => BOOKING_ORDER_1]);
        $entry = $this->Entries->get(BOOKING_ORDER_ENTRY_1);
        $this->assertFalse($this->Entries->delete($entry));
        $entry->debit = '50.00';
        $this->assertFalse($this->Entries->save($entry));
    }

    /**
     * @return void
     */
    public function testAutomaticNumbering(): void
    {
        $data = [
            'owner_id' => COMPANY_FIRST,
            'opener_id' => USER_ADMIN,
            'title' => 'Auto',
            'date_created' => '2027-03-01',
            'status' => 'draft',
        ];
        $draft = function () use ($data) {
            $order = $this->BookingOrders->saveOrFail($this->BookingOrders->newEntity($data));
            foreach (['debit', 'credit'] as $i => $side) {
                $this->Entries->saveOrFail($this->Entries->newEntity([
                    'booking_order_id' => $order->id, 'no' => $i + 1, 'account_id' => 2, $side => '10.00',
                ]));
            }

            return $order;
        };
        $first = $draft();
        $deleted = $draft();
        $second = $draft();
        $this->assertNull($first->no, 'drafts have no number');

        // A deleted draft leaves no gap; numbers follow the order of posting.
        $this->BookingOrders->deleteOrFail($deleted);
        $second->status = 'posted';
        $this->BookingOrders->saveOrFail($second);
        $first->status = 'posted';
        $this->BookingOrders->saveOrFail($first);
        $this->assertSame('2027-0001', $second->no);
        $this->assertSame('2027-0002', $first->no);

        // Unposted, the order keeps its number: it cannot be deleted nor moved to another year.
        $first->status = 'draft';
        $this->BookingOrders->saveOrFail($first);
        $this->assertSame('2027-0002', $first->no);
        $this->assertFalse($this->BookingOrders->delete($first));
        $first = $this->BookingOrders->get($first->id);
        $first->date_created = new Date('2028-01-05');
        $this->assertFalse($this->BookingOrders->save($first));
        $this->assertArrayHasKey('numberYear', $first->getError('date_created'));

        $duplicate = $this->BookingOrders->newEntity(['no' => '2027-0001'] + $data);
        $this->assertFalse($this->BookingOrders->save($duplicate));
    }

    /**
     * @return void
     */
    public function testNewOrderMustBeDraft(): void
    {
        $order = $this->BookingOrders->newEntity([
            'owner_id' => COMPANY_FIRST,
            'opener_id' => USER_ADMIN,
            'title' => 'Posted right away',
            'date_created' => '2027-03-01',
            'status' => 'posted',
        ]);
        $this->assertFalse($this->BookingOrders->save($order));
    }

    /**
     * @return void
     */
    public function testUsedAccountCannotBeDeleted(): void
    {
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        $this->assertFalse($Accounts->delete($Accounts->get(1)));
    }

    /**
     * @return void
     */
    public function testChartOfAccountsSeedTree(): void
    {
        require_once dirname(__DIR__, 4) . DS . 'config' . DS . 'Seeds' . DS . 'AccountsSeed.php';
        $chart = (string)(new ReflectionClassConstant(AccountsSeed::class, 'CHART'))->getValue();
        $rows = AccountsSeed::buildRows($chart);
        $byCode = array_column($rows, null, 'code');

        $this->assertSame(2 * count($rows), max(array_column($rows, 'rght')));
        $this->assertSame($byCode['16']['id'], $byCode['160']['parent_id']);
        $this->assertSame($byCode['160']['id'], $byCode['1600']['parent_id']);
        $this->assertSame(3, $byCode['2600']['level']);
        $this->assertNull($byCode['7']['parent_id']);
    }

    /**
     * Entry rules: analytic account, partner on receivables and payables, one side, known document model.
     *
     * @return void
     */
    public function testEntryRules(): void
    {
        $entry = $this->Entries->get(BOOKING_ORDER_ENTRY_2);

        // Account 1 is a group (it has account 100 below it).
        $this->Entries->patchEntity($entry, ['account_id' => 1]);
        $this->assertFalse($this->Entries->save($entry));
        $this->assertArrayHasKey('analyticAccount', $entry->getError('account_id'));

        // A receivable needs a partner.
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        $receivable = $Accounts->saveOrFail($Accounts->newEntity(['code' => '120', 'name' => 'Customers']));
        $entry = $this->Entries->get(BOOKING_ORDER_ENTRY_2);
        $this->Entries->patchEntity($entry, ['account_id' => $receivable->id, 'partner_id' => null]);
        $this->assertFalse($this->Entries->save($entry));
        $this->assertArrayHasKey('partnerRequired', $entry->getError('partner_id'));
        $this->Entries->patchEntity($entry, ['partner_id' => PARTNER_1]);
        $this->assertNotFalse($this->Entries->save($entry));

        // A partial patch cannot leave both sides non-zero.
        $entry = $this->Entries->get(BOOKING_ORDER_ENTRY_2);
        $side = (float)$entry->debit > 0 ? 'credit' : 'debit';
        $this->Entries->patchEntity($entry, [$side => '10.00']);
        $this->assertFalse($this->Entries->save($entry));
        $this->assertArrayHasKey('oneSide', $entry->getError('debit'));

        // Linked documents use entity names; old table names are refused.
        $entry = $this->Entries->get(BOOKING_ORDER_ENTRY_2);
        $this->Entries->patchEntity($entry, ['model' => 'Invoices', 'foreign_id' => BOOKING_ORDER_1]);
        $this->assertFalse($this->Entries->save($entry));
        $this->assertArrayHasKey('foreignIdExists', $entry->getError('foreign_id'));
    }
}
