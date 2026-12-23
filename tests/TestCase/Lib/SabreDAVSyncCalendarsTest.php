<?php
declare(strict_types=1);

namespace App\Test\TestCase\Lib;

use App\Lib\DAV\ArhintBasicAuth;
use App\Lib\DAV\ArhintPrincipalBackend;
use App\Lib\SabreDAVSyncCalendars;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Sabre\CalDAV;
use Sabre\DAV;
use Sabre\DAVACL;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;

/**
 * App\Lib\SabreDAVSyncCalendars Test Case
 *
 * @uses \App\Lib\SabreDAVSyncCalendars
 */
class SabreDAVSyncCalendarsTest extends TestCase
{
    private const TEST_PASSWORD = 'sample@:/ ?#%';

    protected array $fixtures = [
        'app.Users',
        'app.Events',
    ];

    protected SabreDAVSyncCalendars $backend;

    public function setUp(): void
    {
        parent::setUp();
        $this->backend = new SabreDAVSyncCalendars();
    }

    public function tearDown(): void
    {
        unset($this->backend);
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // getCalendarsForUser
    // -------------------------------------------------------------------------

    /**
     * Returns personal and read-only company calendars for a known user.
     *
     * @return void
     */
    public function testGetCalendarsForUserReturnsCalendar(): void
    {
        $calendars = $this->backend->getCalendarsForUser('principals/admin');

        $this->assertCount(2, $calendars);
        $this->assertSame('company', $calendars[1]['uri']);
        $this->assertSame(COMPANY_FIRST, $calendars[1]['id']);
        $this->assertTrue($calendars[1]['{http://sabredav.org/ns}read-only']);
        $this->assertSame('default', $calendars[0]['uri']);
        $this->assertSame('principals/admin', $calendars[0]['principaluri']);
        $this->assertSame(USER_ADMIN, $calendars[0]['id']);
    }

    /**
     * Returns an empty array for an unknown principal.
     *
     * @return void
     */
    public function testGetCalendarsForUserUnknownPrincipal(): void
    {
        $calendars = $this->backend->getCalendarsForUser('principals/nobody');
        $this->assertSame([], $calendars);
    }

    // -------------------------------------------------------------------------
    // getCalendarObjects
    // -------------------------------------------------------------------------

    /**
     * Returns objects for the calendar owner.
     *
     * @return void
     */
    public function testGetCalendarObjectsReturnsRows(): void
    {
        $objects = $this->backend->getCalendarObjects(USER_ADMIN);

        $this->assertNotEmpty($objects);
        $obj = $objects[0];
        $this->assertArrayHasKey('id', $obj);
        $this->assertArrayHasKey('uri', $obj);
        $this->assertArrayHasKey('etag', $obj);
        $this->assertArrayHasKey('size', $obj);
        $this->assertArrayHasKey('lastmodified', $obj);
        $this->assertStringEndsWith('.ics', $obj['uri']);
        $this->assertSame('vevent', $obj['component']);
        // calendardata is NOT required for list responses
        $this->assertArrayNotHasKey('calendardata', $obj);
    }

    /**
     * Returns an empty array for a calendar with no events.
     *
     * @return void
     */
    public function testGetCalendarObjectsEmptyCalendar(): void
    {
        $objects = $this->backend->getCalendarObjects('00000000-0000-0000-0000-000000000000');
        $this->assertSame([], $objects);
    }

    // -------------------------------------------------------------------------
    // getCalendarObject
    // -------------------------------------------------------------------------

    /**
     * Returns full iCal data for a known event.
     *
     * @return void
     */
    public function testGetCalendarObjectReturnsIcalData(): void
    {
        $uri = '185383a4-38c8-4194-9516-52c9069bc3bf.ics';
        $obj = $this->backend->getCalendarObject(USER_ADMIN, $uri);

        $this->assertNotNull($obj);
        $this->assertArrayHasKey('calendardata', $obj);
        $this->assertStringContainsString('BEGIN:VCALENDAR', $obj['calendardata']);
        $this->assertStringContainsString('BEGIN:VEVENT', $obj['calendardata']);
        $this->assertStringContainsString('185383a4-38c8-4194-9516-52c9069bc3bf', $obj['calendardata']);
        $this->assertSame('vevent', $obj['component']);
    }

    /**
     * Returns null for a non-existent object URI.
     *
     * @return void
     */
    public function testGetCalendarObjectReturnsNullWhenMissing(): void
    {
        $obj = $this->backend->getCalendarObject(USER_ADMIN, 'nonexistent.ics');
        $this->assertNull($obj);
    }

    // -------------------------------------------------------------------------
    // getMultipleCalendarObjects
    // -------------------------------------------------------------------------

    /**
     * Returns an array with one entry when given one valid URI.
     *
     * @return void
     */
    public function testGetMultipleCalendarObjects(): void
    {
        $uris = ['185383a4-38c8-4194-9516-52c9069bc3bf.ics'];
        $objects = $this->backend->getMultipleCalendarObjects(USER_ADMIN, $uris);

        $this->assertCount(1, $objects);
        $this->assertArrayHasKey('calendardata', $objects[0]);
    }

    // -------------------------------------------------------------------------
    // createCalendarObject / updateCalendarObject / deleteCalendarObject
    // -------------------------------------------------------------------------

    /**
     * Creates a new calendar object and verifies it can be fetched back.
     *
     * @return void
     */
    public function testCreateCalendarObject(): void
    {
        $icalData = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Test//Test//EN',
            'BEGIN:VEVENT',
            'UID:test-create-uid-001',
            'SUMMARY:Test Create Event',
            'DTSTART:20260401T100000Z',
            'DTEND:20260401T110000Z',
            'END:VEVENT',
            'END:VCALENDAR',
        ]);

        $etag = $this->backend->createCalendarObject(
            USER_ADMIN,
            'test-create-uid-001.ics',
            $icalData,
        );

        $this->assertNotNull($etag);
        $this->assertMatchesRegularExpression('/^"[a-f0-9]{32}"$/', $etag);

        // Verify retrieval
        $obj = $this->backend->getCalendarObject(USER_ADMIN, 'test-create-uid-001.ics');
        $this->assertNotNull($obj);
        $this->assertStringContainsString('Test Create Event', $obj['calendardata']);
    }

    /**
     * Updates an existing calendar object.
     *
     * @return void
     */
    public function testUpdateCalendarObject(): void
    {
        $icalData = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Test//Test//EN',
            'BEGIN:VEVENT',
            'UID:185383a4-38c8-4194-9516-52c9069bc3bf',
            'SUMMARY:Updated Title',
            'DTSTART:20260402T090000Z',
            'DTEND:20260402T100000Z',
            'END:VEVENT',
            'END:VCALENDAR',
        ]);

        $etag = $this->backend->updateCalendarObject(
            USER_ADMIN,
            '185383a4-38c8-4194-9516-52c9069bc3bf.ics',
            $icalData,
        );

        $this->assertNotNull($etag);

        $obj = $this->backend->getCalendarObject(USER_ADMIN, '185383a4-38c8-4194-9516-52c9069bc3bf.ics');
        $this->assertStringContainsString('Updated Title', $obj['calendardata']);
    }

    /**
     * Deletes an existing calendar object.
     *
     * @return void
     */
    public function testDeleteCalendarObject(): void
    {
        $uri = '185383a4-38c8-4194-9516-52c9069bc3bf.ics';

        $this->backend->deleteCalendarObject(USER_ADMIN, $uri);

        $obj = $this->backend->getCalendarObject(USER_ADMIN, $uri);
        $this->assertNull($obj);
    }

    /**
     * Deleting a non-existent object does not throw.
     *
     * @return void
     */
    public function testDeleteCalendarObjectNonExistent(): void
    {
        $this->backend->deleteCalendarObject(USER_ADMIN, 'does-not-exist.ics');
        // no exception = pass
        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // No-op / stub methods
    // -------------------------------------------------------------------------

    /**
     * createCalendar returns false (not supported).
     *
     * @return void
     */
    public function testCreateCalendarReturnsFalse(): void
    {
        $result = $this->backend->createCalendar('principals/admin', 'new-cal', []);
        $this->assertFalse($result);
    }

    /**
     * getChangesForCalendar returns null (no change-tracking).
     *
     * @return void
     */
    public function testGetChangesForCalendarReturnsNull(): void
    {
        $result = $this->backend->getChangesForCalendar(USER_ADMIN, '1', 1);
        $this->assertNull($result);
    }

    private function calendarData(string $title, string $dates, string $uid = 'event@example.org'): string
    {
        return implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Test//Test//EN', 'BEGIN:VEVENT',
            'UID:' . $uid, 'DTSTAMP:20260510T100000Z', 'SUMMARY:' . $title, $dates,
            'END:VEVENT', 'END:VCALENDAR', '',
        ]);
    }

    private function request(string $method, string $path, string $body = '', array $headers = []): Response
    {
        // Match webroot/dav.php for SabreDAV's legacy implicit nullable parameters on PHP 8.4+.
        $level = error_reporting(error_reporting() & ~E_DEPRECATED);
        try {
            return $this->invokeRequest($method, $path, $body, $headers);
        } finally {
            error_reporting($level);
        }
    }

    private function invokeRequest(string $method, string $path, string $body, array $headers): Response
    {
        $principals = new ArhintPrincipalBackend();
        $server = new DAV\Server([
            new DAVACL\PrincipalCollection($principals),
            new CalDAV\CalendarRoot($principals, $this->backend),
        ]);
        $server->setBaseUri('/dav/');
        $server->addPlugin(new DAV\Auth\Plugin(new ArhintBasicAuth()));
        $server->addPlugin(new CalDAV\Plugin());
        $server->addPlugin(new CalDAV\ICSExportPlugin());
        $server->addPlugin(new DAVACL\Plugin());
        $request = new Request($method, '/dav/calendars/admin/' . $path, $headers + [
            'Host' => 'localhost',
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Authorization' => 'Basic ' . base64_encode('admin:' . self::TEST_PASSWORD),
        ], $body);
        $request->setBaseUrl('/dav/');
        $server->httpRequest = $request;
        $server->invokeMethod($request, $server->httpResponse, false);

        return $server->httpResponse;
    }

    public function testHttpWriteReadUpdateExportAndDelete(): void
    {
        $this->setTestPassword();
        $path = 'default/client-calendar-object-0000000000000000000001.ics';
        $data = $this->calendarData('First', "DTSTART:20260712T100000Z\r\nDTEND:20260712T110000Z");
        $this->assertSame(201, $this->request('PUT', $path, $data, ['If-None-Match' => '*'])->getStatus());
        $first = $this->request('GET', $path);
        $this->assertSame(200, $first->getStatus());
        $this->assertStringContainsString('UID:event@example.org', $first->getBodyAsString());
        $etag = $first->getHeader('ETag');
        $this->assertNotEmpty($etag);
        $update = $this->request('PUT', $path, str_replace('First', 'Second', $data), ['If-Match' => $etag]);
        $this->assertSame(204, $update->getStatus());
        $second = $this->request('GET', $path);
        $this->assertNotSame($etag, $second->getHeader('ETag'));
        $this->assertStringContainsString('SUMMARY:Second', $second->getBodyAsString());
        $this->assertStringContainsString('SUMMARY:Second', $this->request('GET', 'default?export')->getBodyAsString());
        $this->assertSame(204, $this->request('DELETE', $path)->getStatus());
        $this->assertNull($this->backend->getCalendarObject(USER_ADMIN, basename($path)));
    }

    public function testCompanyCalendarExportsOnlySharedEventsAndRejectsWrites(): void
    {
        $this->setTestPassword();
        $table = $this->getTableLocator()->get('Events');
        $event = $table->newEmptyEntity();
        $event->calendar_id = COMPANY_FIRST;
        $event->title = 'Shared';
        $event->all_day = true;
        $event->dat_start = $event->dat_end = new DateTime('2026-03-29');
        $table->saveOrFail($event);
        $export = $this->request('GET', 'company?export')->getBodyAsString();
        $this->assertStringContainsString('SUMMARY:Shared', $export);
        $this->assertStringNotContainsString('Meeting About Arhint', $export);
        $this->assertStringNotContainsString('SUMMARY:Shared', $this->request('GET', 'default?export')->getBodyAsString());
        $this->expectException(DAV\Exception\Forbidden::class);
        $this->request('PUT', 'company/test.ics', $this->calendarData('New', 'DTSTART;VALUE=DATE:20260329'));
    }

    private function setTestPassword(): void
    {
        $this->getTableLocator()->get('Users')->updateAll([
            'passwd' => password_hash(self::TEST_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
        ], ['id' => USER_ADMIN]);
    }

    public function testWrongPasswordRejected(): void
    {
        $this->setTestPassword();
        $this->expectException(DAV\Exception\NotAuthenticated::class);
        $this->request('GET', 'default?export', '', ['Authorization' => 'Basic ' . base64_encode('admin:wrong')]);
    }

    public function testAllDayDurationAndCalendarQuery(): void
    {
        $data = $this->calendarData('Holiday', "DTSTART;VALUE=DATE:20260329\r\nDURATION:P2D");
        $etag = $this->backend->createCalendarObject(USER_ADMIN, 'short.ics', $data);
        $object = $this->backend->getCalendarObject(USER_ADMIN, 'short.ics');
        $this->assertSame($etag, $object['etag']);
        $this->assertSame(USER_ADMIN, $object['calendarid']);
        $this->assertStringContainsString('DTEND;VALUE=DATE:20260331', $object['calendardata']);
        $this->assertSame('default/short.ics', $this->backend->getCalendarObjectByUID('principals/admin', 'event@example.org'));
        $this->assertSame([], $this->backend->getMultipleCalendarObjects(USER_ADMIN, []));
        $event = $this->getTableLocator()->get('Events')->get($object['id']);
        $this->assertSame('2026-03-30', $event->dat_end->format('Y-m-d'));
        $this->backend->updateCalendarObject(USER_ADMIN, 'short.ics', $this->calendarData('Day', 'DTSTART;VALUE=DATE:20260329'));
        $event = $this->getTableLocator()->get('Events')->get($object['id']);
        $this->assertEquals($event->dat_start, $event->dat_end);
    }

    public function testFilenameAndUidBelongToOneCalendar(): void
    {
        $data = $this->calendarData('Private', 'DTSTART:20260712T100000Z');
        $this->backend->createCalendarObject(USER_ADMIN, 'one.ics', $data);
        $this->assertNull($this->backend->getCalendarObject(USER_COMMON, 'one.ics'));
        $this->backend->createCalendarObject(USER_COMMON, 'one.ics', $data);
        $this->assertNotSame(
            $this->backend->getCalendarObject(USER_ADMIN, 'one.ics')['id'],
            $this->backend->getCalendarObject(USER_COMMON, 'one.ics')['id'],
        );
        $this->expectException(DAV\Exception\Conflict::class);
        $this->backend->createCalendarObject(USER_ADMIN, 'two.ics', $data);
    }

    public function testDisabledCalendarPreventsWrites(): void
    {
        $this->getTableLocator()->get('Users')->updateAll(['access' => 0], ['id' => USER_COMMON]);
        $this->assertSame([], $this->backend->getCalendarsForUser('principals/user'));
        $this->expectException(DAV\Exception\Forbidden::class);
        $this->backend->createCalendarObject(USER_COMMON, 'one.ics', $this->calendarData('Day', 'DTSTART;VALUE=DATE:20260329'));
    }

    public function testInvalidCalendarObjectRejected(): void
    {
        $this->expectException(DAV\Exception\BadRequest::class);
        $this->backend->createCalendarObject(USER_ADMIN, 'one.ics', $this->calendarData('Missing date', 'LOCATION:Here'));
    }
}
