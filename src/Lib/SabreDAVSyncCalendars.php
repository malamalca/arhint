<?php
declare(strict_types=1);

namespace App\Lib;

use App\AppPluginsEnum;
use App\Model\Entity\Event;
use App\Model\Entity\User;
use App\Model\Table\EventsTable;
use Cake\Core\Configure;
use Cake\I18n\DateTime as CakeDateTime;
use Cake\ORM\TableRegistry;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Sabre\CalDAV;
use Sabre\CalDAV\Backend\AbstractBackend;
use Sabre\CalDAV\Backend\SyncSupport;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\PropPatch;
use Sabre\VObject;

/**
 * SabreDAV CalDAV backend for personal and read-only company calendars.
 *
 * Maps App\Model\Entity\Event entities to/from iCalendar VEVENT objects.
 * The owner ID is the calendar_id used by the dashboard and the full calendar.
 */
class SabreDAVSyncCalendars extends AbstractBackend implements SyncSupport
{
    private EventsTable $events;

    /**
     * Resolve the application's calendar table.
     */
    public function __construct()
    {
        /** @var \App\Model\Table\EventsTable $events */
        $events = TableRegistry::getTableLocator()->get('Events');
        $this->events = $events;
    }

    /**
     * Returns the list of calendars for a specific user.
     *
     * @param string $principalUri Principal uri (e.g. principals/username)
     * @return array<mixed>
     */
    public function getCalendarsForUser($principalUri): array
    {
        $parts = explode('/', $principalUri);
        $username = array_pop($parts);

        $Users = TableRegistry::getTableLocator()->get('Users');
        $user = $Users->find()
            ->select()
            ->where(['username' => $username, 'active' => true])
            ->first();

        if (!$user instanceof User || !$user->hasAccess(AppPluginsEnum::Calendar)) {
            return [];
        }

        $this->events->refreshCalendar($user->id);

        $shared = [
            'principaluri' => 'principals/' . $user->username,
            '{' . CalDAV\Plugin::NS_CALDAV . '}supported-calendar-component-set'
                => new CalDAV\Xml\Property\SupportedCalendarComponentSet(['VEVENT']),
        ];
        $calendars = [[
            'id' => $user->id,
            'uri' => 'default',
            '{DAV:}displayname' => 'Calendar',
            '{' . CalDAV\Plugin::NS_CALDAV . '}calendar-description' => 'Personal Calendar',
        ] + $shared];
        if ($user->company_id) {
            $calendars[] = [
                'id' => $user->company_id,
                'uri' => 'company',
                '{DAV:}displayname' => __d('calendar', 'Company calendar'),
                '{http://sabredav.org/ns}read-only' => true,
            ] + $shared;
        }

        return $calendars;
    }

    /**
     * Updates properties for a calendar. No-op.
     *
     * @param mixed $calendarId
     * @param \Sabre\DAV\PropPatch $propPatch
     */
    public function updateCalendar($calendarId, PropPatch $propPatch): void
    {
    }

    /**
     * Creates a new calendar for a principal. Not supported.
     *
     * @param string $principalUri
     * @param string $calendarUri
     * @param array<mixed> $properties
     * @return mixed
     */
    public function createCalendar($principalUri, $calendarUri, array $properties): mixed
    {
        return false;
    }

    /**
     * The personal calendar itself cannot be removed.
     *
     * @param mixed $calendarId
     */
    public function deleteCalendar($calendarId): void
    {
        throw new Forbidden('Cannot remove the default calendar');
    }

    /**
     * @inheritDoc
     */
    public function getCalendarObjects($calendarId): array
    {
        $events = $this->events->find()->where([
            'calendar_id' => $calendarId,
            'dat_start IS NOT' => null,
            'dat_end IS NOT' => null,
        ]);
        $results = [];
        /** @var \App\Model\Entity\Event $event */
        foreach ($events as $event) {
            $results[] = $this->objectData($event, false);
        }

        return $results;
    }

    /**
     * @param \App\Model\Entity\Event $event Event.
     * @param bool $withData Include iCalendar payload.
     * @return array<string, mixed>
     */
    private function objectData(Event $event, bool $withData = true): array
    {
        $data = $this->eventToVCalendar($event)->serialize();

        return [
            'calendarid' => $event->calendar_id,
            'id' => $event->id,
            'uri' => $event->dav_uri ?? $event->id . '.ics',
            'lastmodified' => $event->modified?->getTimestamp() ?? 0,
            'etag' => '"' . md5($data) . '"',
            'size' => strlen($data),
            'component' => 'vevent',
        ] + ($withData ? ['calendardata' => $data] : []);
    }

    /**
     * Calendar objects created outside CalDAV use the original id.ics URL.
     *
     * @param string $calendarId Calendar owner.
     * @param array<string> $uris Requested filenames.
     * @return array<\App\Model\Entity\Event>
     */
    private function findObjects(string $calendarId, array $uris): array
    {
        if (!$uris) {
            return [];
        }

        $ids = [];
        foreach ($uris as $uri) {
            if (str_ends_with($uri, '.ics')) {
                $ids[] = substr($uri, 0, -4);
            }
        }
        $conditions = ['dav_uri IN' => $uris];
        if ($ids) {
            $conditions[] = ['dav_uri IS' => null, 'id IN' => $ids];
        }

        return $this->events->find()->where(['calendar_id' => $calendarId, 'OR' => $conditions])->all()->toList();
    }

    /**
     * @inheritDoc
     */
    public function getCalendarObject($calendarId, $objectUri): ?array
    {
        return $this->getMultipleCalendarObjects($calendarId, [$objectUri])[0] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function getMultipleCalendarObjects($calendarId, array $uris): array
    {
        $results = [];
        foreach ($this->findObjects($calendarId, $uris) as $event) {
            if ($event->dat_start && $event->dat_end) {
                $results[] = $this->objectData($event);
            }
        }

        return $results;
    }

    /**
     * @inheritDoc
     */
    public function createCalendarObject($calendarId, $objectUri, $calendarData): ?string
    {
        if (
            $objectUri === '' || mb_strlen($objectUri) > 255 || str_contains($objectUri, '/') ||
            in_array($objectUri, ['.', '..'], true)
        ) {
            throw new BadRequest('Invalid calendar object name');
        }
        if ($this->findObjects($calendarId, [$objectUri])) {
            throw new Conflict('Calendar object already exists');
        }

        $event = $this->events->newEmptyEntity();
        $event->calendar_id = $calendarId;
        $event->dav_uri = $objectUri;

        return $this->writeObject($event, $calendarData);
    }

    /**
     * @inheritDoc
     */
    public function updateCalendarObject($calendarId, $objectUri, $calendarData): ?string
    {
        $event = $this->findObjects($calendarId, [$objectUri])[0] ?? null;
        if (!$event) {
            throw new NotFound('Unknown calendar object');
        }

        return $this->writeObject($event, $calendarData);
    }

    /**
     * @param string $calendarId Calendar owner.
     * @return void
     */
    private function checkWriteAccess(string $calendarId): void
    {
        // SabreDAV's ACL verifies the authenticated principal against the calendar owner.
        $user = TableRegistry::getTableLocator()->get('Users')->find()
            ->where(['id' => $calendarId, 'active' => true])->first();
        if (!$user instanceof User || !$user->hasAccess(AppPluginsEnum::Calendar)) {
            throw new Forbidden('Calendar unavailable');
        }
    }

    /**
     * @param \App\Model\Entity\Event $event New or existing event.
     * @param string $data iCalendar document.
     * @return string
     */
    private function writeObject(Event $event, string $data): string
    {
        $this->checkWriteAccess((string)$event->calendar_id);
        try {
            $calendar = VObject\Reader::read($data);
            if (!$calendar instanceof VObject\Component\VCalendar || count($calendar->select('VEVENT')) !== 1) {
                throw new BadRequest('Expected a single VEVENT');
            }
            $item = $calendar->VEVENT;
            if (!$item instanceof VObject\Component\VEvent || !isset($item->DTSTART, $item->UID)) {
                throw new BadRequest('Missing event date or UID');
            }
            if (isset($item->RRULE) || isset($item->RDATE) || isset($item->{'RECURRENCE-ID'})) {
                throw new BadRequest('Recurring events are unsupported');
            }
            $uid = (string)$item->UID;
            $this->applyVEventToEntity($item, $event);
        } catch (Exception $exception) {
            throw new BadRequest('Invalid or unsupported calendar event', 0, $exception);
        }

        if ($uid === '' || mb_strlen($uid) > 255 || !$this->events->validSyncEvent($event)) {
            throw new BadRequest('Invalid calendar event');
        }
        if ($event->isNew()) {
            $existing = [
                'calendar_id' => $event->calendar_id,
                'OR' => ['dav_uid' => $uid, ['dav_uid IS' => null, 'id' => $uid]],
            ];
            if ($this->events->exists($existing)) {
                throw new Conflict('UID already used in this calendar');
            }
            $event->dav_uid = $uid;
        } elseif ($uid !== ($event->dav_uid ?? $event->id)) {
            throw new Conflict('Cannot change the UID of an existing event');
        }

        if (!$this->events->save($event)) {
            throw new Forbidden('Calendar event cannot be saved');
        }

        return $this->objectData($event, false)['etag'];
    }

    /**
     * @inheritDoc
     */
    public function deleteCalendarObject($calendarId, $objectUri): void
    {
        $this->checkWriteAccess($calendarId);
        $event = $this->findObjects($calendarId, [$objectUri])[0] ?? null;
        if ($event && !$this->events->delete($event)) {
            throw new Forbidden('Calendar event cannot be deleted');
        }
    }

    /**
     * Returns changes since the given sync token. Returns null since detailed
     * change tracking is not implemented; clients will fall back to a full sync.
     *
     * @param mixed $calendarId
     * @param string|null $syncToken
     * @param int $syncLevel
     * @param int|null $limit
     * @return array<mixed>|null
     */
    public function getChangesForCalendar($calendarId, $syncToken, $syncLevel, $limit = null): ?array
    {
        return null;
    }

    /**
     * Converts a App\Model\Entity\Event to a VCALENDAR with a VEVENT component.
     *
     * @param \App\Model\Entity\Event $event
     * @return \Sabre\VObject\Component\VCalendar
     */
    private function eventToVCalendar(Event $event): VObject\Component\VCalendar
    {
        $vCalendar = new VObject\Component\VCalendar();
        $vEvent = $vCalendar->createComponent('VEVENT');

        // @phpstan-ignore-next-line
        $vEvent->UID = $event->dav_uid ?? $event->id;
        // @phpstan-ignore-next-line
        $vEvent->SUMMARY = $event->title ?? '';
        // @phpstan-ignore-next-line
        $vEvent->DTSTAMP = ($event->modified ?? $event->created ?? new DateTimeImmutable('@0'))
            ->setTimezone(new DateTimeZone('UTC'));

        if ((string)$event->location !== '') {
            // @phpstan-ignore-next-line
            $vEvent->LOCATION = $event->location;
        }

        if ((string)$event->body !== '') {
            // @phpstan-ignore-next-line
            $vEvent->DESCRIPTION = $event->body;
        }

        if ($event->all_day) {
            assert($event->dat_start !== null);
            assert($event->dat_end !== null);
            $startStr = $event->dat_start->format('Ymd');
            // DTEND for all-day events is exclusive (the day after the last event day)
            $endStr = $event->dat_end->toNative()->modify('+1 day')->format('Ymd');
            $vEvent->add('DTSTART', $startStr, ['VALUE' => 'DATE']);
            $vEvent->add('DTEND', $endStr, ['VALUE' => 'DATE']);
        } else {
            assert($event->dat_start !== null);
            assert($event->dat_end !== null);
            $dtStart = $event->dat_start->toNative()->setTimezone(new DateTimeZone('UTC'));
            $dtEnd = $event->dat_end->toNative()->setTimezone(new DateTimeZone('UTC'));
            // @phpstan-ignore-next-line
            $vEvent->DTSTART = $dtStart;
            // @phpstan-ignore-next-line
            $vEvent->DTEND = $dtEnd;
        }

        if ($event->reminder !== null && $event->reminder > 0) {
            $vAlarm = $vCalendar->createComponent('VALARM');
            $vAlarm->add('ACTION', 'DISPLAY');
            $vAlarm->add('DESCRIPTION', 'Reminder');
            $vAlarm->add('TRIGGER', '-PT' . $event->reminder . 'M');
            $vEvent->add($vAlarm);
        }

        $vCalendar->add($vEvent);

        return $vCalendar;
    }

    /**
     * @param \Sabre\VObject\Component\VEvent $vEvent iCalendar component.
     * @param \App\Model\Entity\Event $event Target event.
     * @return void
     */
    private function applyVEventToEntity(VObject\Component\VEvent $vEvent, Event $event): void
    {
        $event->title = (string)($vEvent->SUMMARY ?? '');
        $event->location = isset($vEvent->LOCATION) ? (string)$vEvent->LOCATION : null;
        $event->body = isset($vEvent->DESCRIPTION) ? (string)$vEvent->DESCRIPTION : null;

        $zone = new DateTimeZone(Configure::read('App.defaultTimezone', date_default_timezone_get()));
        $event->all_day = !$vEvent->DTSTART->hasTime();
        $start = $vEvent->DTSTART->getDateTime($zone);
        if (isset($vEvent->DTEND)) {
            /** @var \Sabre\VObject\Property\ICalendar\DateTime $dtEnd */
            $dtEnd = $vEvent->DTEND;
            if ($dtEnd->hasTime() === $event->all_day || isset($vEvent->DURATION)) {
                throw new BadRequest('Inconsistent event dates');
            }
            $end = $dtEnd->getDateTime($zone);
        } elseif (isset($vEvent->DURATION)) {
            $end = $start->add(new DateInterval((string)$vEvent->DURATION));
        } else {
            // A DATE without DTEND lasts one day. A DATE-TIME defaults to zero duration.
            $end = $event->all_day ? $start->modify('+1 day') : $start;
        }

        $event->dat_start = (new CakeDateTime($start))->setTimezone($zone);
        $event->dat_end = (new CakeDateTime($end))->setTimezone($zone);
        if ($event->all_day) {
            $event->dat_end = $event->dat_end->subDays(1);
        }

        $event->reminder = null;
        if (isset($vEvent->VALARM->TRIGGER)) {
            $trigger = (string)$vEvent->VALARM->TRIGGER;
            if (str_starts_with($trigger, '-P')) {
                $interval = new DateInterval(substr($trigger, 1));
                $event->reminder = $interval->d * 1440 + $interval->h * 60 + $interval->i;
            }
        }
    }
}
