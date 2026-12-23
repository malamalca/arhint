<?php
declare(strict_types=1);

namespace App\Test\TestCase\Lib;

use App\Lib\ActiveSyncCalendar;
use App\Lib\SabreDAVSyncCalendars;
use App\Model\Table\EventsTable;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use DateTime;
use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Projects\Event\KnowledgeBaseCalendarEvents;
use Sabre\DAV\Exception\Forbidden;
use SimpleXMLElement;
use Syncroton_Backend_IContent;
use Syncroton_Data_Factory;
use Syncroton_Exception_AccessDenied;
use Syncroton_Exception_NotFound;
use Syncroton_Exception_Status_ItemOperations as ItemError;
use Syncroton_Exception_Status_MoveItems as MoveError;
use Syncroton_Exception_UnexpectedValue;
use Syncroton_Model_Device;
use Syncroton_Model_Event;
use Syncroton_Model_Folder;
use Syncroton_Model_SyncCollection;
use Syncroton_Model_SyncState;
use Syncroton_Registry;

class ActiveSyncCalendarTest extends TestCase
{
    protected array $fixtures = ['app.Users', 'app.Events', 'plugin.Projects.ProjectsKbCalendarLinks'];

    private const ID = '185383a4-38c8-4194-9516-52c9069bc3bf';

    private ActiveSyncCalendar $sync;
    private EventsTable $events;
    private Syncroton_Model_Device $device;
    private Syncroton_Model_SyncCollection $collection;
    private Syncroton_Registry $registry;

    public function setUp(): void
    {
        parent::setUp();
        Configure::write('App.defaultTimezone', 'Europe/Ljubljana');
        $this->events = $this->getTableLocator()->get('Events');
        $this->registry = Syncroton_Registry::getInstance();
        Syncroton_Registry::_unsetInstance();
        Syncroton_Registry::set('user', $this->getTableLocator()->get('Users')->get(USER_ADMIN));
        Syncroton_Registry::setCalendarDataClass(ActiveSyncCalendar::class);
        $this->device = new Syncroton_Model_Device(['id' => 'test', 'acsversion' => '14.1', 'devicetype' => 'iphone']);
        $this->sync = Syncroton_Data_Factory::factory('Calendar', $this->device, new DateTime('2026-07-12T10:00:00Z'));
        $this->collection = new Syncroton_Model_SyncCollection(['collectionId' => 'calendar']);
    }

    public function tearDown(): void
    {
        Syncroton_Registry::_unsetInstance();
        Syncroton_Registry::setInstance($this->registry);
        parent::tearDown();
    }

    private function add(string $start, string $end, bool $allDay): string
    {
        $entry = new Syncroton_Model_Event(new SimpleXMLElement(
            '<ApplicationData xmlns:c="uri:Calendar"><c:Subject>Test</c:Subject>' .
            '<c:StartTime>' . $start . '</c:StartTime><c:EndTime>' . $end . '</c:EndTime>' .
            '<c:AllDayEvent>' . (int)$allDay . '</c:AllDayEvent></ApplicationData>',
        ));

        return $this->sync->createEntry($this->sync->getFolder('calendar'), $entry);
    }

    private function assertWireDates(string $id, string $start, string $end): void
    {
        $doc = new DOMDocument();
        $root = $doc->createElementNS('uri:AirSync', 'ApplicationData');
        $doc->appendChild($root);
        $this->sync->getEntry($this->collection, $id)->appendXML($root, $this->device);
        $this->assertSame($start, $doc->getElementsByTagNameNS('uri:Calendar', 'StartTime')->item(0)->textContent);
        $this->assertSame($end, $doc->getElementsByTagNameNS('uri:Calendar', 'EndTime')->item(0)->textContent);
    }

    public function testTimedEventWithoutBodyAndDelete(): void
    {
        $id = $this->add('20260712T100000Z', '20260712T110000Z', false);
        $event = $this->events->get($id);
        $this->assertSame(USER_ADMIN, $event->calendar_id);
        $this->assertSame('2026-07-12 12:00', $event->dat_start->format('Y-m-d H:i'));
        $this->assertWireDates($id, '20260712T100000Z', '20260712T110000Z');
        $this->assertTrue($this->sync->deleteEntry('calendar', $id, []));
        $this->expectException(Syncroton_Exception_NotFound::class);
        $this->sync->getEntry($this->collection, $id);
    }

    public function testPartialUpdate(): void
    {
        $this->sync->updateEntry('calendar', self::ID, new Syncroton_Model_Event(['subject' => 'New title']));
        $event = $this->sync->getEntry($this->collection, self::ID);
        $this->assertSame('New title', $event->subject);
        $this->assertSame('Ljubljana', $event->location);
        $this->assertSame('This is an event description.', $event->body->data);
        $this->assertSame(0, $event->reminder);
        $this->assertWireDates(self::ID, '20220127T114926Z', '20220127T124926Z');
    }

    public function testAllDayRoundTripAcrossDaylightSaving(): void
    {
        $id = $this->add('20260329T000000Z', '20260330T000000Z', true);
        $event = $this->events->get($id);
        $this->assertSame('2026-03-29 00:00', $event->dat_start->format('Y-m-d H:i'));
        $this->assertEquals($event->dat_start, $event->dat_end);
        $this->assertWireDates($id, '20260329T000000Z', '20260330T000000Z');
        $id = $this->add('20260328T230000Z', '20260330T220000Z', true);
        $this->assertSame('2026-03-30', $this->events->get($id)->dat_end->format('Y-m-d'));
        $this->assertWireDates($id, '20260329T000000Z', '20260331T000000Z');
    }

    public function testCountAndTimeWindow(): void
    {
        $folder = $this->sync->getFolder('calendar');
        $backend = $this->createStub(Syncroton_Backend_IContent::class);
        $backend->method('getFolderState')->willReturn([]);
        $state = new Syncroton_Model_SyncState(['lastsync' => new DateTime('2020-01-01')]);
        $this->assertSame(1, $this->sync->getCountOfChanges($backend, $folder, $state));
        $end = new DateTime('2022-01-27T11:49:26Z');
        $this->assertSame([self::ID], $this->sync->getChangedEntries($folder, $state->lastsync, $end));
        $this->assertSame([], $this->sync->getChangedEntries($folder, $end));
        $this->assertSame([], $this->sync->getChangedEntries($folder, $state->lastsync, null, 5));
        $id = $this->add('20260510T100000Z', '20260714T110000Z', false);
        $this->assertSame([$id], $this->sync->getServerEntries($folder, 5));
    }

    public function testDisabledCalendar(): void
    {
        $user = $this->getTableLocator()->get('Users')->get(USER_COMMON);
        $user->access = 0;
        Syncroton_Registry::set('user', $user);
        $this->expectException(Syncroton_Exception_AccessDenied::class);
        new ActiveSyncCalendar($this->device, new DateTime());
    }

    public static function deniedActions(): array
    {
        return [
            ['read', Syncroton_Exception_NotFound::class],
            ['update', Syncroton_Exception_NotFound::class],
            ['delete', Syncroton_Exception_NotFound::class],
            ['folder', Syncroton_Exception_NotFound::class],
            ['createFolder', Syncroton_Exception_AccessDenied::class],
            ['updateFolder', Syncroton_Exception_NotFound::class],
            ['deleteFolder', Syncroton_Exception_NotFound::class],
            ['empty', ItemError::class],
            ['move', MoveError::class],
        ];
    }

    #[DataProvider('deniedActions')]
    public function testDeniedActions(string $action, string $exception): void
    {
        $this->events->updateAll(['calendar_id' => USER_COMMON], ['id' => self::ID]);
        $this->assertSame([], $this->sync->getServerEntries('calendar', 0));
        $this->assertSame(['calendar'], array_keys($this->sync->getAllFolders()));
        $this->assertSame([], $this->sync->getChangedFolders(new DateTime('-1 day'), new DateTime()));
        $folder = $this->sync->getFolder('calendar');
        $this->expectException($exception);
        match ($action) {
            'read' => $this->sync->getEntry($this->collection, self::ID),
            'update' => $this->sync->updateEntry('calendar', self::ID, new Syncroton_Model_Event(['subject' => 'X'])),
            'delete' => $this->sync->deleteEntry('calendar', self::ID, []),
            'folder' => $this->sync->getServerEntries('other', 0),
            'createFolder' => $this->sync->createFolder(new Syncroton_Model_Folder(['type' => 13])),
            'updateFolder' => $this->sync->updateFolder($folder),
            'deleteFolder' => $this->sync->deleteFolder($folder),
            'empty' => $this->sync->emptyFolderContents($folder, []),
            'move' => $this->sync->moveItem('calendar', self::ID, 'other'),
        };
    }

    public function testInvalidRangeRejected(): void
    {
        $this->expectException(Syncroton_Exception_UnexpectedValue::class);
        $this->add('20260712T110000Z', '20260712T100000Z', false);
    }

    public function testCalDavAndActiveSyncShareTheSameEvent(): void
    {
        $dav = new SabreDAVSyncCalendars();
        $dav->createCalendarObject(USER_ADMIN, 'appointment.ics', implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'BEGIN:VEVENT', 'UID:from-dav@example.org',
            'DTSTART;VALUE=DATE:20261025', 'DTEND;VALUE=DATE:20261026', 'SUMMARY:Meeting',
            'END:VEVENT', 'END:VCALENDAR', '',
        ]));
        $id = $dav->getCalendarObject(USER_ADMIN, 'appointment.ics')['id'];
        $this->assertWireDates($id, '20261025T000000Z', '20261026T000000Z');
        $this->sync->updateEntry('calendar', $id, new Syncroton_Model_Event(['subject' => 'Updated']));
        $data = $dav->getCalendarObject(USER_ADMIN, 'appointment.ics')['calendardata'];
        $this->assertStringContainsString('SUMMARY:Updated', $data);
        $this->assertStringContainsString('UID:from-dav@example.org', $data);
        $this->assertStringContainsString('DTEND;VALUE=DATE:20261026', $data);
    }

    private function protectDeadline(): void
    {
        $links = $this->getTableLocator()->get('Projects.ProjectsKbCalendarLinks');
        $link = $links->newEmptyEntity();
        $link->project_id = '4dd53305-9715-4be4-b169-20defe113d2a';
        $link->item_id = 'deadline';
        $link->calendar_id = USER_ADMIN;
        $link->event_id = self::ID;
        $links->saveOrFail($link);
        $this->events->getEventManager()->on(new KnowledgeBaseCalendarEvents());
    }

    public function testProtectedWriteFails(): void
    {
        $this->protectDeadline();
        $this->expectException(Syncroton_Exception_AccessDenied::class);
        $this->sync->updateEntry('calendar', self::ID, new Syncroton_Model_Event(['subject' => 'X']));
    }

    public function testProtectedDeleteFails(): void
    {
        $this->protectDeadline();
        $this->expectException(Syncroton_Exception_AccessDenied::class);
        $this->sync->deleteEntry('calendar', self::ID, []);
    }

    public function testProtectedDavDeleteFails(): void
    {
        $this->protectDeadline();
        $this->expectException(Forbidden::class);
        (new SabreDAVSyncCalendars())->deleteCalendarObject(USER_ADMIN, self::ID . '.ics');
    }
}
