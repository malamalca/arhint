<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\CalendarUtils;
use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * App\Controller\EventsController Test Case
 *
 * @uses \App\Controller\EventsController
 */
class EventsControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    protected array $fixtures = [
        'app.Users',
        'app.Events',
        'plugin.Documents.DocumentsCounters',
    ];

    /**
     * Login method
     *
     * @var string $userId User id
     * @return void
     */
    private function login($userId)
    {
        $usersTable = TableRegistry::getTableLocator()->get('Users', ['className' => 'App\Model\Table\UsersTable']);
        $user = $usersTable->get($userId);

        $this->session(['Auth' => $user]);
    }

    /**
     * Test index method
     *
     * @return void
     * @uses \App\Controller\EventsController::index()
     */
    public function testIndex(): void
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/events/index');
        $this->assertResponseOk();
    }

    /**
     * Test view method
     *
     * @return void
     * @uses \App\Controller\EventsController::view()
     */
    public function testView(): void
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/events/view/185383a4-38c8-4194-9516-52c9069bc3bf');
        $this->assertResponseOk();
    }

    /**
     * Test edit method
     *
     * @return void
     * @uses \App\Controller\EventsController::edit()
     */
    public function testEdit(): void
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/events/edit/185383a4-38c8-4194-9516-52c9069bc3bf');
        $this->assertResponseOk();

        $this->get('/events/edit');
        $this->assertResponseOk();

        // Set session data
        $this->login(USER_ADMIN);

        $data = [
            'id' => '185383a4-38c8-4194-9516-52c9069bc3bf',
            'owner_id' => COMPANY_FIRST,
            'calendar_id' => USER_ADMIN,
            'title' => 'Edited Title',
            'location' => 'Ljubljana',
            'body' => 'This is an event description.',
            'all_day' => 0,
            'dat_start' => '2022-01-27 12:49:26',
            'dat_end' => '2022-01-27 13:49:26',
            'reminder' => 0,
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/events/edit/185383a4-38c8-4194-9516-52c9069bc3bf', $data);
        $this->assertRedirect(['action' => 'index']);
    }

    /**
     * Test delete method
     *
     * @return void
     * @uses \App\Controller\EventsController::delete()
     */
    public function testDelete(): void
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/events/delete/185383a4-38c8-4194-9516-52c9069bc3bf');
        $this->assertRedirect();
    }

    /**
     * Test the calendar card of the dashboard: upcoming events only, all day events of today included.
     *
     * @return void
     * @uses \App\Event\CalendarEvents::dashboardPanels()
     */
    public function testDashboardCard(): void
    {
        $this->login(USER_ADMIN);

        $events = $this->getTableLocator()->get('Events');
        $today = Date::today();
        $rows = [
            'Upcoming Meeting' => [$today->addDays(1)->format('Y-m-d') . ' 10:00:00', $today->addDays(1)->format('Y-m-d') . ' 11:00:00', false],
            'All Day Today' => [$today->format('Y-m-d') . ' 00:00:00', $today->format('Y-m-d') . ' 00:00:00', true],
            'Far Away Event' => [$today->addDays(30)->format('Y-m-d') . ' 10:00:00', $today->addDays(30)->format('Y-m-d') . ' 11:00:00', false],
        ];
        foreach ($rows as $title => [$start, $end, $allDay]) {
            $events->saveOrFail($events->newEntity([
                'calendar_id' => USER_ADMIN,
                'title' => $title,
                'all_day' => $allDay,
                'dat_start' => $start,
                'dat_end' => $end,
            ]));
        }

        $this->get('/');
        $this->assertResponseOk();
        $sidebarUrls = array_column($this->viewVariable('sidebar'), 'url');
        $this->assertNotContains('Events', array_column($sidebarUrls, 'controller'));
        $this->assertResponseContains('id="dashboard-calendar"');
        $this->assertResponseContains('aria-controls="calendar-links"');
        $this->assertResponseContains('<dialog id="calendar-links"');
        $this->assertResponseContains('/dav/calendars/admin/default?export');
        $this->assertResponseContains('/dav/calendars/admin/default/');
        $this->assertResponseContains('/dav/calendars/admin/company?export');
        $this->assertResponseContains('/dav/calendars/admin/company/');
        $this->assertResponseContains('class="input-field calendar-link-row"');
        $this->assertSame(4, substr_count((string)$this->_response->getBody(), '://admin:&lt;geslo&gt;@'));
        $this->assertResponseRegExp('/filter_list.*?info_outline.*?open_in_new/s');
        $this->assertResponseContains('Upcoming Meeting');
        $this->assertResponseContains('All Day Today');
        $this->assertResponseNotContains('Far Away Event');
        // the fixture event is in the past
        $this->assertResponseNotContains('Meeting About Arhint');
    }

    /**
     * Test the filter of the calendar card: one day and the mini month grid with marked days.
     *
     * @return void
     * @uses \App\Controller\EventsController::card()
     * @uses \App\Controller\EventsController::month()
     */
    public function testCardFilter(): void
    {
        $this->login(USER_ADMIN);

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/events/card?apply=1&date=2022-01-27');
        $this->assertResponseOk();
        $this->assertResponseContains('Meeting About Arhint');
        $this->assertResponseContains('calendar-filter-toggle is-active');
        $this->assertResponseContains('/dav/calendars/admin/default?export');
        $this->assertResponseContains('data-month="2022-01"');
        $this->assertSession(['range' => 'friday', 'date' => '2022-01-27', 'kind' => ''], 'Calendar.dashboardFilter');

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/events/card?apply=1&date=2022-01-28');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Meeting About Arhint');

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/events/month?month=2022-01');
        $this->assertResponseOk();
        $this->assertResponseRegExp('/calendar-mini-day has-events" data-date="2022-01-27"/');
        $this->assertResponseNotContains('has-events" data-date="2022-01-26"');
    }

    public function testCompanyCalendarIsReadOnly(): void
    {
        $this->login(USER_ADMIN);
        $id = '185383a4-38c8-4194-9516-52c9069bc3bf';
        $this->getTableLocator()->get('Events')->updateAll(['calendar_id' => COMPANY_FIRST], ['id' => $id]);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/events/card?apply=1&date=2022-01-27&kind=public');
        $this->assertResponseContains('/events/view/' . $id);
        $this->assertResponseNotContains('/events/edit/' . $id);
        $this->get('/events/view/' . $id);
        $this->assertResponseOk();
        $this->assertResponseContains('Meeting About Arhint');
        $this->get('/events/edit/' . $id);
        $this->assertResponseCode(403);
    }

    public function testOldCalendarLinksKeepQueryAndId(): void
    {
        $this->login(USER_ADMIN);
        $this->get('/calendar/events/index?month=2022-01');
        $this->assertRedirect(['controller' => 'Events', 'action' => 'index', '?' => ['month' => '2022-01']]);
        $id = '185383a4-38c8-4194-9516-52c9069bc3bf';
        $this->get('/calendar/events/edit/' . $id);
        $this->assertRedirect(['controller' => 'Events', 'action' => 'edit', $id]);
    }

    public function testOwnershipAndPeriodBoundaries(): void
    {
        $events = $this->getTableLocator()->get('Events');
        $id = '185383a4-38c8-4194-9516-52c9069bc3bf';
        $this->assertTrue($events->isOwnedBy($id, USER_ADMIN));
        $this->assertFalse($events->isOwnedBy($id, USER_COMMON));
        $this->assertSame(USER_ADMIN, $events->get($id, contain: ['Users'])->user->id);
        $filter = ['month' => '2022-02'];
        $conditions = $events->filter($filter)['conditions'];
        $events->updateAll(['dat_end' => '2022-02-01 00:00:00'], ['id' => $id]);
        $this->assertFalse($events->exists($conditions));
        $events->updateAll(['all_day' => true], ['id' => $id]);
        $this->assertTrue($events->exists($conditions));
        $events->updateAll(['dat_start' => '2022-03-01 00:00:00', 'dat_end' => '2022-03-01 00:00:00'], ['id' => $id]);
        $this->assertFalse($events->exists($conditions));
        [$from, $to] = CalendarUtils::period(['date' => '', 'range' => '30days', 'kind' => '']);
        $this->assertEquals($from->addDays(29), $to);
    }
}
