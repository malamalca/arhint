<?php
declare(strict_types=1);

namespace App\Lib;

use App\AppPluginsEnum;
use App\Model\Entity\Event;
use App\Model\Entity\User;
use App\Model\Table\EventsTable;
use Cake\Core\Configure;
use Cake\I18n\DateTime as CakeDateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use DateTime;
use DateTimeZone;
use Syncroton_Backend_IContent;
use Syncroton_Command_FolderSync;
use Syncroton_Command_Sync as Sync;
use Syncroton_Data_IData;
use Syncroton_Exception_AccessDenied;
use Syncroton_Exception_NotFound;
use Syncroton_Exception_Status_ItemOperations as ItemError;
use Syncroton_Exception_Status_MoveItems as MoveError;
use Syncroton_Exception_UnexpectedValue;
use Syncroton_Model_EmailBody;
use Syncroton_Model_Event;
use Syncroton_Model_FileReference;
use Syncroton_Model_Folder;
use Syncroton_Model_IDevice;
use Syncroton_Model_IEntry;
use Syncroton_Model_IFolder;
use Syncroton_Model_ISyncState;
use Syncroton_Model_SyncCollection;
use Syncroton_Registry;

class ActiveSyncCalendar implements Syncroton_Data_IData
{
    private const FOLDER = 'calendar';

    private EventsTable $events;
    private string $userId;
    private DateTimeZone $zone;

    /**
     * @param \Syncroton_Model_IDevice $_device ActiveSync device.
     * @param \DateTime $_timeStamp Snapshot time.
     */
    public function __construct(private Syncroton_Model_IDevice $_device, private DateTime $_timeStamp)
    {
        $user = Syncroton_Registry::get('user');
        if (!$user instanceof User || !$user->id || !$user->active || !$user->hasAccess(AppPluginsEnum::Calendar)) {
            throw new Syncroton_Exception_AccessDenied('Calendar unavailable');
        }

        $this->userId = $user->id;
        $this->zone = new DateTimeZone(Configure::read('App.defaultTimezone', date_default_timezone_get()));
        /** @var \App\Model\Table\EventsTable $events */
        $events = TableRegistry::getTableLocator()->get('Events');
        $this->events = $events;
        $this->events->refreshCalendar($this->userId);
    }

    /**
     * @param mixed $folder Folder or server ID.
     * @return void
     */
    private function checkFolder(mixed $folder): void
    {
        if (($folder instanceof Syncroton_Model_IFolder ? $folder->serverId : $folder) !== self::FOLDER) {
            throw new Syncroton_Exception_NotFound('Unknown calendar');
        }
    }

    /**
     * @param mixed $folder Folder or server ID.
     * @param mixed $filter ActiveSync date range.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function visibleEvents(mixed $folder, mixed $filter = null): SelectQuery
    {
        $this->checkFolder($folder);
        $query = $this->events->find()->where([
            'calendar_id' => $this->userId,
            'dat_start IS NOT' => null,
            'dat_end IS NOT' => null,
        ]);
        $today = (new CakeDateTime($this->_timeStamp))->setTimezone($this->zone)->startOfDay();
        $from = match ((int)$filter) {
            Sync::FILTER_1_DAY_BACK => $today->subDays(1),
            Sync::FILTER_3_DAYS_BACK => $today->subDays(3),
            Sync::FILTER_1_WEEK_BACK => $today->subWeeks(1),
            Sync::FILTER_2_WEEKS_BACK => $today->subWeeks(2),
            Sync::FILTER_1_MONTH_BACK => $today->subMonths(1),
            Sync::FILTER_3_MONTHS_BACK => $today->subMonths(3),
            Sync::FILTER_6_MONTHS_BACK => $today->subMonths(6),
            default => null,
        };
        if ($from !== null) {
            $query->where(['OR' => [
                'dat_end >' => $from,
                'AND' => ['all_day' => true, 'dat_end >=' => $from],
            ]]);
        }

        return $query;
    }

    /**
     * @param mixed $folder Folder or server ID.
     * @param string $id Event ID.
     * @return \App\Model\Entity\Event
     */
    private function fetchEvent(mixed $folder, string $id): Event
    {
        $event = $this->visibleEvents($folder)->where(['id' => $id])->first();
        if (!$event instanceof Event) {
            throw new Syncroton_Exception_NotFound('Event not found');
        }

        return $event;
    }

    /**
     * @inheritDoc
     */
    public function getEntry(Syncroton_Model_SyncCollection $collection, $serverId): Syncroton_Model_Event
    {
        $event = $this->fetchEvent($collection->collectionId, $serverId);
        assert($event->dat_start !== null && $event->dat_end !== null);
        $entry = new Syncroton_Model_Event();
        $entry->subject = (string)$event->title;
        $entry->location = (string)$event->location;
        $entry->allDayEvent = (int)$event->all_day;
        $entry->uID = $event->id;
        $utc = new DateTimeZone('UTC');
        $entry->dtStamp = DateTime::createFromInterface($event->modified ?? $this->_timeStamp)->setTimezone($utc);
        if ($event->all_day) {
            // Calendar dates are floating. The application stores the last included day.
            $entry->startTime = new DateTime($event->dat_start->format('Y-m-d'), $utc);
            $entry->endTime = new DateTime($event->dat_end->addDays(1)->format('Y-m-d'), $utc);
        } else {
            $entry->startTime = DateTime::createFromInterface($event->dat_start)->setTimezone($utc);
            $entry->endTime = DateTime::createFromInterface($event->dat_end)->setTimezone($utc);
        }
        if ($event->reminder !== null) {
            $entry->reminder = $event->reminder;
        }
        if ($event->body !== null && $event->body !== '') {
            $entry->body = new Syncroton_Model_EmailBody();
            $entry->body->type = Syncroton_Model_EmailBody::TYPE_PLAINTEXT;
            $entry->body->data = $event->body;
            $entry->body->estimatedDataSize = (string)strlen($event->body);
        }

        return $entry;
    }

    /**
     * @inheritDoc
     */
    public function createEntry($_folderId, Syncroton_Model_IEntry $_entry): string
    {
        $this->checkFolder($_folderId);
        $event = $this->events->newEmptyEntity();
        $event->calendar_id = $this->userId;
        $event->all_day = false;

        return $this->saveEntry($event, $_entry);
    }

    /**
     * @inheritDoc
     */
    public function updateEntry($_folderId, $_serverId, Syncroton_Model_IEntry $_entry): string
    {
        return $this->saveEntry($this->fetchEvent($_folderId, $_serverId), $_entry);
    }

    /**
     * Also accept older clients that send local midnight converted to UTC.
     *
     * @param \DateTime $time Protocol timestamp.
     * @param bool $allDay Whether the timestamp represents a date.
     * @return \Cake\I18n\DateTime
     */
    private function localTime(DateTime $time, bool $allDay): CakeDateTime
    {
        if ($allDay && $time->format('His') === '000000') {
            return new CakeDateTime($time->format('Y-m-d'), $this->zone);
        }

        $local = (new CakeDateTime($time))->setTimezone($this->zone);

        return $allDay ? $local->startOfDay() : $local;
    }

    /**
     * Only apply fields present in the device's Change.
     *
     * @param \App\Model\Entity\Event $event New or existing event.
     * @param \Syncroton_Model_IEntry $entry Device data.
     * @return string
     */
    private function saveEntry(Event $event, Syncroton_Model_IEntry $entry): string
    {
        if (isset($entry->recurrence) || isset($entry->exceptions)) {
            throw new Syncroton_Exception_UnexpectedValue('Recurring events are unsupported');
        }
        if (isset($entry->subject)) {
            $event->title = $entry->subject;
        }
        if (isset($entry->location)) {
            $event->location = $entry->location;
        }
        if (isset($entry->body)) {
            $event->body = $entry->body->data ?? null;
        }
        if (isset($entry->reminder)) {
            $event->reminder = (int)$entry->reminder;
        }
        if (isset($entry->allDayEvent)) {
            $event->all_day = (bool)$entry->allDayEvent;
        }
        if (isset($entry->startTime)) {
            $event->dat_start = $this->localTime($entry->startTime, $event->all_day);
        }
        if (isset($entry->endTime)) {
            $end = $this->localTime($entry->endTime, $event->all_day);
            $event->dat_end = $event->all_day ? $end->subDays(1) : $end;
        }
        if (!$this->events->validSyncEvent($event)) {
            throw new Syncroton_Exception_UnexpectedValue('Invalid calendar event');
        }
        if (!$this->events->save($event)) {
            throw new Syncroton_Exception_AccessDenied('Calendar event cannot be saved');
        }

        return $event->id;
    }

    /**
     * @inheritDoc
     */
    public function deleteEntry($_folderId, $_serverId, $_collectionData): bool
    {
        $event = $this->fetchEvent($_folderId, $_serverId);
        if (!$this->events->delete($event)) {
            throw new Syncroton_Exception_AccessDenied('Calendar event cannot be deleted');
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function getFolder(mixed $id): Syncroton_Model_Folder
    {
        $this->checkFolder($id);

        return new Syncroton_Model_Folder([
            'serverId' => self::FOLDER,
            'displayName' => 'Arhint Calendar',
            'type' => Syncroton_Command_FolderSync::FOLDERTYPE_CALENDAR,
            'parentId' => '0',
        ]);
    }

    /**
     * @inheritDoc
     */
    public function getAllFolders(): array
    {
        return [self::FOLDER => $this->getFolder(self::FOLDER)];
    }

    /**
     * @inheritDoc
     */
    public function getChangedFolders(DateTime $startTimeStamp, DateTime $endTimeStamp): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function createFolder(Syncroton_Model_IFolder $folder): never
    {
        throw new Syncroton_Exception_AccessDenied('Only the personal calendar is supported');
    }

    /**
     * @inheritDoc
     */
    public function updateFolder(Syncroton_Model_IFolder $_folder): never
    {
        // FolderUpdate and FolderDelete catch NotFound and ignore false return values.
        throw new Syncroton_Exception_NotFound('No editable calendar folder');
    }

    /**
     * @inheritDoc
     */
    public function deleteFolder($_folderId): never
    {
        throw new Syncroton_Exception_NotFound('No deletable calendar folder');
    }

    /**
     * @inheritDoc
     */
    public function emptyFolderContents($folderId, $options): never
    {
        throw new ItemError(ItemError::RESOURCE_ACCESS_DENIED);
    }

    /**
     * @inheritDoc
     */
    public function getServerEntries($_folderId, $_filter): array
    {
        return $this->visibleEvents($_folderId, $_filter)->select(['id'])->all()->extract('id')->toList();
    }

    /**
     * @inheritDoc
     */
    public function getChangedEntries(
        mixed $_folderId,
        DateTime $_startTimeStamp,
        ?DateTime $_endTimeStamp = null,
        mixed $filterType = null,
    ): array {
        $query = $this->visibleEvents($_folderId, $filterType)->select(['id'])
            ->where(['modified >' => (clone $_startTimeStamp)->setTimezone($this->zone)->format('Y-m-d H:i:s')]);
        if ($_endTimeStamp !== null) {
            $query->where(['modified <=' => (clone $_endTimeStamp)->setTimezone($this->zone)->format('Y-m-d H:i:s')]);
        }

        return $query->all()->extract('id')->toList();
    }

    /**
     * getCountOfChanges
     *
     * @see \Syncroton_Data_IData::getCountOfChanges()
     * @param \Syncroton_Backend_IContent $contentBackend Content backend
     * @param \Syncroton_Model_IFolder $folder Folder
     * @param \Syncroton_Model_ISyncState $syncState Sync state
     * @return int
     */
    public function getCountOfChanges(
        Syncroton_Backend_IContent $contentBackend,
        Syncroton_Model_IFolder $folder,
        Syncroton_Model_ISyncState $syncState,
    ): int {
        $allClientEntries = $contentBackend->getFolderState($this->_device, $folder);
        $allServerEntries = $this->getServerEntries($folder->serverId, $folder->lastfiltertype);

        $addedEntries = array_diff($allServerEntries, $allClientEntries);
        $deletedEntries = array_diff($allClientEntries, $allServerEntries);
        $changedEntries = $this->getChangedEntries(
            $folder->serverId,
            $syncState->lastsync,
            null,
            $folder->lastfiltertype,
        );

        return count(array_unique(array_merge($addedEntries, $deletedEntries, $changedEntries)));
    }

    /**
     * getFileReference
     *
     * @see \Syncroton_Data_IData::getFileReference()
     * @param mixed $fileReference File reference
     * @return \Syncroton_Model_FileReference
     * @throw \Syncroton_Exception_NotFound
     */
    public function getFileReference(mixed $fileReference): Syncroton_Model_FileReference
    {
        throw new Syncroton_Exception_NotFound('filereference not found');
    }

    /**
     * hasChanges
     *
     * @see \Syncroton_Data_IData::hasChanges()
     * @param \Syncroton_Backend_IContent $contentBackend Content backend
     * @param \Syncroton_Model_IFolder $folder Folder
     * @param \Syncroton_Model_ISyncState $syncState Sync state
     * @return bool
     */
    public function hasChanges(
        Syncroton_Backend_IContent $contentBackend,
        Syncroton_Model_IFolder $folder,
        Syncroton_Model_ISyncState $syncState,
    ): bool {
        return (bool)$this->getCountOfChanges($contentBackend, $folder, $syncState);
    }

    /**
     * @inheritDoc
     */
    public function moveItem(mixed $_srcFolderId, mixed $_serverId, mixed $_dstFolderId): never
    {
        try {
            $this->fetchEvent($_srcFolderId, $_serverId);
        } catch (Syncroton_Exception_NotFound) {
            throw new MoveError(MoveError::INVALID_SOURCE);
        }
        throw new MoveError($_dstFolderId === self::FOLDER ? MoveError::SAME_FOLDER : MoveError::INVALID_DESTINATION);
    }
}
