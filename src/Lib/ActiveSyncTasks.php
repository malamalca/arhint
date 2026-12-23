<?php
declare(strict_types=1);

namespace App\Lib;

use App\Model\Entity\Task;
use App\Model\Entity\TasksFolder;
use App\Model\Table\TasksFoldersTable;
use App\Model\Table\TasksTable;
use Cake\Core\Configure;
use Cake\I18n\Date;
use Cake\I18n\DateTime as CakeDateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use DateTime;
use DateTimeZone;
use Syncroton_Backend_IContent;
use Syncroton_Command_FolderSync;
use Syncroton_Data_IData;
use Syncroton_Exception_AccessDenied;
use Syncroton_Exception_NotFound;
use Syncroton_Exception_Status_MoveItems as MoveError;
use Syncroton_Exception_UnexpectedValue;
use Syncroton_Model_EmailBody;
use Syncroton_Model_FileReference;
use Syncroton_Model_Folder;
use Syncroton_Model_IDevice;
use Syncroton_Model_IEntry;
use Syncroton_Model_IFolder;
use Syncroton_Model_ISyncState;
use Syncroton_Model_SyncCollection;
use Syncroton_Model_Task;
use Syncroton_Registry;

class ActiveSyncTasks implements Syncroton_Data_IData
{
    private TasksTable $tasks;
    private TasksFoldersTable $folders;
    private string $ownerId;
    private string $userId;

    /**
     * @param \Syncroton_Model_IDevice $_device Device interface.
     * @param \DateTime $_timeStamp Timestamp supplied by Syncroton.
     */
    public function __construct(private Syncroton_Model_IDevice $_device, private DateTime $_timeStamp)
    {
        $user = Syncroton_Registry::get('user');
        if (empty($user->company_id) || empty($user->id)) {
            throw new Syncroton_Exception_AccessDenied('Missing task user or company');
        }

        $this->ownerId = $user->company_id;
        $this->userId = $user->id;
        $locator = TableRegistry::getTableLocator();
        /** @var \App\Model\Table\TasksTable $tasks */
        $tasks = $locator->get('Tasks');
        /** @var \App\Model\Table\TasksFoldersTable $folders */
        $folders = $locator->get('TasksFolders');
        $this->tasks = $tasks;
        $this->folders = $folders;
    }

    /**
     * Syncroton's internal folder id is device-specific. Only serverId is a TasksFolder id.
     *
     * @param mixed $folder Folder or server id.
     * @return string
     */
    private function folderId(mixed $folder): string
    {
        return (string)($folder instanceof Syncroton_Model_IFolder ? $folder->serverId : $folder);
    }

    /**
     * @param string $id Folder id.
     * @param bool $editable Require a folder that can be renamed or deleted.
     * @return \App\Model\Entity\TasksFolder
     */
    private function fetchFolder(string $id, bool $editable = false): TasksFolder
    {
        $folder = $this->folders->find()->where(['id' => $id, 'owner_id' => $this->ownerId])->first();
        // FolderUpdate and FolderDelete handle NotFound, but ignore a false return value.
        if (!$folder instanceof TasksFolder || ($editable && $this->folders->isDefault($folder))) {
            throw new Syncroton_Exception_NotFound("folder $id not found");
        }

        return $folder;
    }

    /**
     * @param string $folderId Folder id.
     * @return array<string, mixed>
     */
    private function taskConditions(string $folderId): array
    {
        return [
            'Tasks.owner_id' => $this->ownerId,
            'Tasks.folder_id' => $folderId,
        ] + $this->tasks->userConditions($this->userId);
    }

    /**
     * @param string $serverId Task id.
     * @param string $folderId Folder id.
     * @return \App\Model\Entity\Task
     */
    private function fetchTask(string $serverId, string $folderId): Task
    {
        $task = $this->visibleTasks($folderId)->where(['Tasks.id' => $serverId])->first();
        if (!$task instanceof Task) {
            throw new Syncroton_Exception_NotFound("entry $serverId not found");
        }

        return $task;
    }

    /**
     * @param string $folderId Folder id.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function visibleTasks(string $folderId): SelectQuery
    {
        return $this->tasks->find()
            ->innerJoinWith('TasksFolders')
            ->where(['TasksFolders.owner_id' => $this->ownerId])
            ->where($this->taskConditions($folderId));
    }

    /**
     * @param \App\Model\Entity\TasksFolder $folder Folder entity.
     * @param \App\Model\Entity\TasksFolder $default Default folder of the company.
     * @return \Syncroton_Model_Folder
     */
    private function toSyncrotonFolder(TasksFolder $folder, TasksFolder $default): Syncroton_Model_Folder
    {
        $isDefault = $folder->id === $default->id;

        return new Syncroton_Model_Folder([
            'serverId' => $folder->id,
            'displayName' => $isDefault ? $default->display_title : $folder->title,
            'type' => $isDefault ?
                Syncroton_Command_FolderSync::FOLDERTYPE_TASK :
                Syncroton_Command_FolderSync::FOLDERTYPE_TASK_USER_CREATED,
            'parentId' => '0',
        ]);
    }

    /**
     * Converts an UTC timestamp coming from ActiveSync into the string format
     * used by the datetime columns of the application.
     *
     * The ORM writes datetimes as wall clock time of App.defaultTimezone, so
     * timestamps from Syncroton (always UTC) have to be converted before they
     * are compared against a column value.
     *
     * @param \DateTime $timeStamp UTC timestamp.
     * @return string
     */
    protected function toDbTime(DateTime $timeStamp): string
    {
        $converted = clone $timeStamp;
        $converted->setTimezone(
            new DateTimeZone(Configure::read('App.defaultTimezone', date_default_timezone_get())),
        );

        return $converted->format('Y-m-d H:i:s');
    }

    /**
     * Converts an UTC timestamp coming from ActiveSync into an entity value
     * carrying the application timezone, so it gets stored the same way as a
     * timestamp written by the web interface.
     *
     * @param \DateTime $timeStamp UTC timestamp.
     * @return \Cake\I18n\DateTime
     */
    protected function toAppTime(DateTime $timeStamp): CakeDateTime
    {
        return (new CakeDateTime($timeStamp))
            ->setTimezone(Configure::read('App.defaultTimezone', date_default_timezone_get()));
    }

    /**
     * Returns Syncroton_Model_Task from App\Model\Entity\Task entity.
     *
     * @param \Syncroton_Model_SyncCollection $collection Task entry.
     * @param string $serverId Task Server id.
     * @return \Syncroton_Model_Task|bool
     */
    public function getEntry(Syncroton_Model_SyncCollection $collection, $serverId): bool|Syncroton_Model_Task
    {
        $task = $this->fetchTask($serverId, (string)($collection->collectionId ?? ''));

        $entry = new Syncroton_Model_Task();
        $entry->subject = (string)$task->title;
        $entry->importance = (int)$task->priority;

        if ($task->deadline !== null) {
            // DueDate is local wall time encoded with Z. UtcDueDate is the corresponding instant.
            $day = $task->deadline->format('Y-m-d');
            $utc = new DateTimeZone('UTC');
            $local = new DateTimeZone(Configure::read('App.defaultTimezone', date_default_timezone_get()));
            $entry->dueDate = new DateTime($day, $utc);
            $entry->utcDueDate = (new DateTime($day, $local))->setTimezone($utc);
        }

        // An empty Body (Type without Data) is not valid, so only send it when
        // the task actually has a description.
        $descript = (string)$task->descript;
        if ($descript !== '') {
            $entry->body = new Syncroton_Model_EmailBody();
            $entry->body->type = Syncroton_Model_EmailBody::TYPE_PLAINTEXT;
            $entry->body->data = $descript;
            $entry->body->estimatedDataSize = (string)strlen($descript);
        }

        // Complete is sent on every change, DateCompleted only together with
        // Complete = 1, so reopening a task clears it on the client as well.
        if (!empty($task->completed)) {
            $entry->complete = 1;
            $entry->dateCompleted = new DateTime(
                $task->completed->setTimezone('UTC')->format('Y-m-d H:i:s'),
                new DateTimeZone('UTC'),
            );
        } else {
            $entry->complete = 0;
        }

        return $entry;
    }

    /**
     * Creates App\Model\Entity\Task entity from Syncroton_Model_Task
     *
     * @see \Syncroton_Data_IData::createEntry()
     * @param mixed $_folderId Folder id.
     * @param \Syncroton_Model_IEntry $_entry Entry
     * @return string App\Model\Entity\Task entity id
     */
    public function createEntry($_folderId, Syncroton_Model_IEntry $_entry): string
    {
        $folderId = $this->folderId($_folderId);
        $folder = $folderId === '' ? $this->folders->defaultFor($this->ownerId) : $this->fetchFolder($folderId);
        $task = $this->tasks->newEmptyEntity();
        $task->owner_id = $this->ownerId;
        $task->folder_id = $folder->id;
        $task->user_id = $this->userId;
        $task->tasker_id = $this->userId;

        return $this->saveEntry($task, $_entry);
    }

    /**
     * Update App\Model\Entity\Task entity from Syncroton_Model_Task
     *
     * @see \Syncroton_Data_IData::updateEntry()
     * @param mixed $_folderId Folder id
     * @param mixed $_serverId Server id
     * @param \Syncroton_Model_IEntry $_entry Entry
     * @return string|bool
     */
    public function updateEntry($_folderId, $_serverId, Syncroton_Model_IEntry $_entry): bool|string
    {
        $task = $this->fetchTask($_serverId, $this->folderId($_folderId));

        return $this->saveEntry($task, $_entry);
    }

    /**
     * @param \App\Model\Entity\Task $task New or existing task.
     * @param \Syncroton_Model_IEntry $_entry Fields sent by the device.
     * @return string
     */
    private function saveEntry(Task $task, Syncroton_Model_IEntry $_entry): string
    {
        // Clients are allowed to omit unchanged elements, so only apply what
        // was actually sent instead of wiping the rest of the task.
        if (isset($_entry->subject)) {
            $task->title = $_entry->subject;
        }
        if (isset($_entry->importance)) {
            $task->priority = (int)$_entry->importance;
        }

        if (isset($_entry->dueDate)) {
            $task->deadline = new Date($_entry->dueDate->format('Y-m-d'));
        } elseif (isset($_entry->utcDueDate)) {
            $task->deadline = new Date($this->toAppTime($_entry->utcDueDate)->format('Y-m-d'));
        }

        if (isset($_entry->complete)) {
            if ($_entry->complete === 0) {
                $task->completed = null;
            } elseif (!empty($_entry->dateCompleted)) {
                $task->completed = $this->toAppTime($_entry->dateCompleted);
            } elseif (empty($task->completed)) {
                $task->completed = $this->toAppTime($this->_timeStamp);
            }
        }

        if (isset($_entry->body)) {
            $task->descript = $_entry->body->data ?? null;
        }

        $this->tasks->saveOrFail($task);

        return $task->id;
    }

    /**
     * deleteEntry
     *
     * @see \Syncroton_Data_IData::deleteEntry()
     * @param string $_folderId Folder id
     * @param string $_serverId Server id
     * @param mixed $_collectionData Collection data
     * @return bool
     */
    public function deleteEntry($_folderId, $_serverId, $_collectionData): bool
    {
        $task = $this->fetchTask($_serverId, $this->folderId($_folderId));

        return $this->tasks->deleteOrFail($task);
    }

    /**
     * Return one folder identified by id
     *
     * @param string  $id Folder id.
     * @throws \Syncroton_Exception_NotFound
     * @return \Syncroton_Model_Folder
     */
    public function getFolder(string $id): Syncroton_Model_Folder
    {
        $folder = $this->fetchFolder($id);

        return $this->toSyncrotonFolder($folder, $this->folders->defaultFor($this->ownerId));
    }

    /**
     * createFolder
     *
     * @see \Syncroton_Data_IData::createFolder()
     * @param \Syncroton_Model_IFolder $folder Folder
     * @return \Syncroton_Model_Folder
     */
    public function createFolder(Syncroton_Model_IFolder $folder): Syncroton_Model_Folder
    {
        if ((int)$folder->type !== Syncroton_Command_FolderSync::FOLDERTYPE_TASK_USER_CREATED) {
            throw new Syncroton_Exception_UnexpectedValue();
        }

        $entity = $this->folders->newEmptyEntity();
        $entity->owner_id = $this->ownerId;
        $entity->title = $folder->displayName;
        $entity->user_created = true;
        $this->folders->saveOrFail($entity);

        return $this->getFolder($entity->id);
    }

    /**
     * updateFolder
     *
     * @see \Syncroton_Data_IData::updateFolder()
     * @param \Syncroton_Model_IFolder $_folder Folder
     * @return \Syncroton_Model_Folder
     */
    public function updateFolder(Syncroton_Model_IFolder $_folder): Syncroton_Model_Folder
    {
        $folder = $this->fetchFolder($_folder->serverId, true);
        $folder->title = $_folder->displayName;
        $this->folders->saveOrFail($folder);

        return $this->getFolder($folder->id);
    }

    /**
     * deleteFolder
     *
     * @see \Syncroton_Data_IData::deleteFolder()
     * @param string $_folderId Folder id.
     * @return bool
     */
    public function deleteFolder($_folderId): bool
    {
        $folder = $this->fetchFolder($this->folderId($_folderId), true);
        // The association cascades deletes. Do not remove tasks outside the device's scope.
        $total = $this->tasks->find()->where(['folder_id' => $folder->id])->count();
        if ($total !== $this->visibleTasks($folder->id)->count()) {
            throw new Syncroton_Exception_NotFound('Folder contains inaccessible tasks');
        }

        return $this->folders->deleteOrFail($folder);
    }

    /**
     * emptyFolderContents
     *
     * @see \Syncroton_Data_IData::emptyFolderContents()
     * @param string $folderId Folder id
     * @param array $options Options
     * @return bool
     */
    public function emptyFolderContents($folderId, $options): bool
    {
        $folder = $this->fetchFolder($this->folderId($folderId));
        $this->tasks->deleteAll($this->taskConditions($folder->id));

        return true;
    }

    /**
     * getAllFolders
     *
     * @see \Syncroton_Data_IData::getAllFolders()
     * @return array
     */
    public function getAllFolders(): array
    {
        return $this->folderList();
    }

    /**
     * retrieve folders which were modified since last sync
     *
     * @param \DateTime $startTimeStamp Start date time.
     * @param \DateTime $endTimeStamp Ent date time.
     * @return array list of Syncroton_Model_Folder
     */
    public function getChangedFolders(DateTime $startTimeStamp, DateTime $endTimeStamp): array
    {
        return $this->folderList($startTimeStamp, $endTimeStamp);
    }

    /**
     * @param \DateTime|null $start Start of the sync window, exclusive.
     * @param \DateTime|null $end End of the sync window, inclusive.
     * @return array<string, \Syncroton_Model_Folder>
     */
    private function folderList(?DateTime $start = null, ?DateTime $end = null): array
    {
        // defaultFor() may create the folder. It must appear in this very first snapshot.
        $default = $this->folders->defaultFor($this->ownerId);
        $query = $this->folders->find()->select(['id', 'title'])->where(['owner_id' => $this->ownerId]);
        if ($start !== null) {
            $query->where(['modified >' => $this->toDbTime($start)]);
        }
        if ($end !== null) {
            $query->where(['modified <=' => $this->toDbTime($end)]);
        }

        $result = [];
        foreach ($query->all() as $folder) {
            $result[$folder->id] = $this->toSyncrotonFolder($folder, $default);
        }

        return $result;
    }

    /**
     * getServerEntries
     *
     * @param mixed $_folderId Folder id.
     * @param mixed $_filter Filter string.
     * @return array
     */
    public function getServerEntries($_folderId, $_filter): array
    {
        return $this->visibleTasks($this->folderId($_folderId))
            ->select(['Tasks.id'])->all()->extract('id')->toList();
    }

    /**
     * getChangedEntries
     *
     * @see \Syncroton_Data_IData::getChangedEntries()
     * @param mixed $_folderId Folder id
     * @param \DateTime $_startTimeStamp Start datetime
     * @param \DateTime|null $_endTimeStamp End datetime
     * @param mixed $filterType Filter type
     * @return array
     */
    public function getChangedEntries(
        $_folderId,
        DateTime $_startTimeStamp,
        ?DateTime $_endTimeStamp = null,
        $filterType = null,
    ): array {
        $query = $this->visibleTasks($this->folderId($_folderId))
            ->select(['Tasks.id'])
            ->where(['Tasks.modified >' => $this->toDbTime($_startTimeStamp)]);
        if ($_endTimeStamp !== null) {
            // Column precision is one second. Include the last second of this window exactly once.
            $query->where(['Tasks.modified <=' => $this->toDbTime($_endTimeStamp)]);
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
    public function getFileReference($fileReference): Syncroton_Model_FileReference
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
     * moveItem
     *
     * @param string $_srcFolderId Source folder id
     * @param string $_serverId Server id
     * @param string $_dstFolderId Destination folder id
     * @return string
     */
    public function moveItem($_srcFolderId, $_serverId, $_dstFolderId): string
    {
        $source = $this->folderId($_srcFolderId);
        $destination = $this->folderId($_dstFolderId);
        if ($source === $destination) {
            throw new MoveError(MoveError::SAME_FOLDER);
        }

        try {
            $task = $this->fetchTask($_serverId, $source);
        } catch (Syncroton_Exception_NotFound) {
            throw new MoveError(MoveError::INVALID_SOURCE);
        }
        if (!$this->folders->isOwnedBy($destination, $this->ownerId)) {
            throw new MoveError(MoveError::INVALID_DESTINATION);
        }

        $task->folder_id = $destination;
        $this->tasks->saveOrFail($task);

        return $task->id;
    }
}
