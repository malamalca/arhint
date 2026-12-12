<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Controller;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Expenses\Lib\Ledger;

/**
 * Ledger reports.
 *
 * Fixture data: BOOKING_ORDER_1 (draft, 2026-01-15) has two entries on account 1
 * (100 debit / 100 credit, first with PARTNER_1). BOOKING_ORDER_2 is posted with no entries.
 */
class LedgerControllerTest extends TestCase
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
     * @param string $userId User id.
     * @return void
     */
    private function login(string $userId): void
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);
        $this->session(['Auth' => $user]);
    }

    /**
     * Posts BOOKING_ORDER_1 so its entries count in the ledger.
     *
     * @return void
     */
    private function postFirstOrder(): void
    {
        TableRegistry::getTableLocator()->get('Expenses.BookingOrders')
            ->updateAll(['status' => 'posted', 'no' => 'BO-2026-001'], ['id' => BOOKING_ORDER_1]);
    }

    /**
     * @return void
     */
    public function testDraftsAreNotInLedger(): void
    {
        $ledger = new Ledger(COMPANY_FIRST);
        $entries = $ledger->journal(Date::create(2026, 1, 1), Date::create(2026, 12, 31));
        $this->assertSame([], $entries);
    }

    /**
     * @return void
     */
    public function testLedgerQueries(): void
    {
        $this->postFirstOrder();
        $ledger = new Ledger(COMPANY_FIRST);
        $from = Date::create(2026, 1, 1);
        $to = Date::create(2026, 12, 31);

        $this->assertCount(2, $ledger->journal($from, $to));

        $trial = $ledger->trialBalance($from, $to);
        $byId = array_column(array_map(fn($r) => ['id' => $r['account']->id] + $r, $trial), null, 'id');
        $this->assertEquals(100.0, $byId[1]['debit']);
        $this->assertEquals(100.0, $byId[1]['credit']);

        $card = $ledger->card(1, null, Date::create(2026, 2, 1), $to);
        $this->assertSame([], $card['lines']);
        $this->assertEquals(['debit' => 100.0, 'credit' => 100.0], $card['opening']);

        $partners = $ledger->partnerBalances(null, $from, $to);
        $this->assertCount(1, $partners);
        $this->assertSame(PARTNER_1, $partners[0]['partner']->id);
        $this->assertEquals(100.0, $partners[0]['debit']);

        $otherCompany = new Ledger(USER_ADMIN);
        $this->assertSame([], $otherCompany->journal($from, $to));
    }

    /**
     * @return void
     */
    public function testPagesRender(): void
    {
        $this->postFirstOrder();
        $this->login(USER_ADMIN);
        $q = '?from=2026-01-01&to=2026-12-31';

        $this->get('/expenses/ledger/journal' . $q);
        $this->assertResponseOk();
        $this->assertResponseContains('BO-2026-001');

        $this->get('/expenses/ledger/trial-balance' . $q);
        $this->assertResponseOk();
        $this->assertResponseContains('100,00');

        $this->get('/expenses/ledger/card' . $q . '&account=1');
        $this->assertResponseOk();
        $this->assertResponseContains('First entry');

        $this->get('/expenses/ledger/card' . $q . '&partner=' . PARTNER_1);
        $this->assertResponseOk();

        $this->get('/expenses/ledger/partners' . $q . '&open=0');
        $this->assertResponseOk();
    }

    /**
     * Open items group the entries of a partner by document.
     *
     * @return void
     */
    public function testOpenItems(): void
    {
        $this->postFirstOrder();
        TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries')->updateAll(
            ['doc_no' => 'IR-77', 'date_due' => '2026-01-31'],
            ['id' => BOOKING_ORDER_ENTRY_1],
        );

        $groups = (new Ledger(COMPANY_FIRST))->openItems(null, Date::create(2026, 12, 31));
        $this->assertCount(1, $groups);
        $this->assertSame(PARTNER_1, $groups[0]['partner']->id);
        $this->assertSame('IR-77', $groups[0]['items'][0]['doc_no']);
        $this->assertEquals(100.0, $groups[0]['open']);

        $this->login(USER_ADMIN);
        $this->get('/expenses/ledger/open-items?to=2026-12-31');
        $this->assertResponseOk();
        $this->assertResponseContains('IR-77');
        $this->assertResponseContains('31.01.2026');
    }

    /**
     * @return void
     */
    public function testInvalidPeriodFallsBack(): void
    {
        $this->login(USER_ADMIN);
        $this->get('/expenses/ledger/journal?from=garbage&to=2026-02-31');
        $this->assertResponseOk();
    }
}
