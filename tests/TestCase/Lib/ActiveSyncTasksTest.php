<?php
declare(strict_types=1);

namespace App\Test\TestCase\Lib;

use App\Lib\ActiveSyncTasks;
use App\Model\Table\TasksFoldersTable;
use App\Model\Table\TasksTable;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use DateTime;
use DOMDocument;
use SimpleXMLElement;
use stdClass;
use Syncroton_Backend_IContent;
use Syncroton_Backend_IFolder;
use Syncroton_Backend_ISyncState;
use Syncroton_Command_FolderDelete;
use Syncroton_Command_FolderSync;
use Syncroton_Command_FolderUpdate;
use Syncroton_Data_Factory;
use Syncroton_Exception_NotFound;
use Syncroton_Exception_Status_MoveItems as MoveError;
use Syncroton_Model_Device;
use Syncroton_Model_Folder;
use Syncroton_Model_SyncCollection;
use Syncroton_Model_SyncState;
use Syncroton_Model_Task;
use Syncroton_Registry;

class ActiveSyncTasksTest extends TestCase
{
    protected array $fixtures = ['app.Tasks', 'app.TasksFolders', 'app.Users'];

    private const FOLDER = '6a4b457b-0394-4b5b-a4b9-d0f602c4d98f';
    private const TASK = 'b3a635df-c8dc-4fc4-82a9-062002007571';
    private const OTHER_COMPANY = '00000000-0000-0000-0000-000000000099';

    private TasksFoldersTable $folders;
    private TasksTable $tasks;
    private ActiveSyncTasks $sync;
    private Syncroton_Model_Device $device;
    private Syncroton_Registry $registry;

    public function setUp(): void
    {
        parent::setUp();
        $locator = TableRegistry::getTableLocator();
        $this->folders = $locator->get('TasksFolders');
        $this->tasks = $locator->get('Tasks');

        $this->registry = Syncroton_Registry::getInstance();
        Syncroton_Registry::_unsetInstance();
        Syncroton_Registry::set('user', $locator->get('Users')->get(USER_ADMIN));
        Syncroton_Registry::setTasksDataClass(ActiveSyncTasks::class);
        $this->device = new Syncroton_Model_Device(['id' => 'test', 'acsversion' => '14.1', 'devicetype' => 'iphone']);
        $this->sync = Syncroton_Data_Factory::factory('Tasks', $this->device, new DateTime('2026-07-12T11:15:00Z'));
    }

    public function tearDown(): void
    {
        Syncroton_Registry::_unsetInstance();
        Syncroton_Registry::setInstance($this->registry);
        parent::tearDown();
    }

    /**
     * Run the installed Syncroton commands with in-memory device state and real task tables.
     *
     * @param string $name Folder command.
     * @param \Syncroton_Model_Folder|null $folder Known folder on the device.
     * @return \DOMDocument
     */
    private function folderCommand(string $name, ?Syncroton_Model_Folder $folder = null): DOMDocument
    {
        $backend = $this->createStub(Syncroton_Backend_IFolder::class);
        $backend->method('getFolderState')->willReturn([]);
        $state = $this->createStub(Syncroton_Backend_ISyncState::class);
        $state->method('validate')->willReturn(new Syncroton_Model_SyncState(['counter' => 1]));
        Syncroton_Registry::set(Syncroton_Registry::FOLDERBACKEND, $backend);
        Syncroton_Registry::set(Syncroton_Registry::SYNCSTATEBACKEND, $state);
        // The base command resolves these even though folder commands never use them.
        Syncroton_Registry::set(Syncroton_Registry::DEVICEBACKEND, new stdClass());
        Syncroton_Registry::set(Syncroton_Registry::CONTENTSTATEBACKEND, new stdClass());
        Syncroton_Registry::set(Syncroton_Registry::POLICYBACKEND, new stdClass());

        $body = '<SyncKey>0</SyncKey>';
        if ($folder) {
            $folder->class = 'Tasks';
            $backend->method('getFolder')->willReturn($folder);
            $backend->method('update')->willReturnArgument(0);
            $body = '<SyncKey>1</SyncKey><ServerId>' . $folder->serverId . '</ServerId>';
            if ($name === 'FolderUpdate') {
                $body .= '<ParentId>0</ParentId><DisplayName>Renamed</DisplayName>';
            }
        }

        $xml = new DOMDocument();
        $xml->loadXML("<$name xmlns=\"uri:FolderHierarchy\">$body</$name>");
        $command = match ($name) {
            'FolderSync' => new class ($xml, $this->device, []) extends Syncroton_Command_FolderSync {
                protected $_classes = [Syncroton_Data_Factory::CLASS_TASKS];
            },
            'FolderDelete' => new Syncroton_Command_FolderDelete($xml, $this->device, []),
            'FolderUpdate' => new Syncroton_Command_FolderUpdate($xml, $this->device, []),
        };
        $command->handle();

        return $command->getResponse();
    }

    public function testFirstFolderSyncIncludesDefaultWithExistingUserList(): void
    {
        $xml = $this->folderCommand('FolderSync');
        $this->assertSame('1', $xml->getElementsByTagName('Status')->item(0)->textContent);
        $types = [];
        foreach ($xml->getElementsByTagName('Add') as $add) {
            $id = $add->getElementsByTagName('ServerId')->item(0)->textContent;
            $types[$id] = (int)$add->getElementsByTagName('Type')->item(0)->textContent;
        }

        $default = $this->folders->defaultFor(COMPANY_FIRST);
        $this->assertCount(2, $types);
        $this->assertSame(7, $types[$default->id]);
        $this->assertSame(15, $types[self::FOLDER]);
        $this->assertSame($default->id, array_key_first($this->folders->listForOwner(COMPANY_FIRST)));
        $this->assertSame(7, $this->sync->getAllFolders()[$default->id]->type);
    }

    public function testLegacyDefaultKeepsItsIdAndTasks(): void
    {
        $this->folders->updateAll(['user_created' => false], ['id' => self::FOLDER]);
        $default = $this->folders->defaultFor(COMPANY_FIRST);
        $this->assertSame(self::FOLDER, $default->id);
        $this->assertSame([], $this->folders->listForOwner(COMPANY_FIRST, false));
        $folders = $this->sync->getAllFolders();
        $this->assertSame([self::FOLDER], array_keys($folders));
        $this->assertSame(7, $folders[self::FOLDER]->type);
        $this->assertSame($default->display_title, $folders[self::FOLDER]->displayName);
        $this->assertSame([self::TASK], $this->sync->getServerEntries($folders[self::FOLDER], null));
    }

    public function testFirstSyncForCompanyWithoutLists(): void
    {
        $this->folders->deleteOrFail($this->folders->get(self::FOLDER));
        $xml = $this->folderCommand('FolderSync');
        $this->assertSame('7', $xml->getElementsByTagName('Type')->item(0)->textContent);
        $this->assertSame(1, $xml->getElementsByTagName('Add')->length);
        $id = $this->sync->createEntry(null, new Syncroton_Model_Task(['subject' => 'No list']));
        $defaultId = $this->folders->defaultFor(COMPANY_FIRST)->id;
        $this->assertSame($defaultId, $this->tasks->get($id)->folder_id);
        $out = $this->sync->getEntry(new Syncroton_Model_SyncCollection(['collectionId' => $defaultId]), $id);
        $this->assertFalse(isset($out->dueDate));
        $this->assertFalse(isset($out->utcDueDate));
    }

    public function testChangedFoldersCreatesDefaultBeforeReadingAndExcludesOtherCompanies(): void
    {
        $other = $this->folders->defaultFor(self::OTHER_COMPANY);
        $changed = $this->sync->getChangedFolders(new DateTime('-1 day'), new DateTime('+1 day'));
        $default = $this->folders->defaultFor(COMPANY_FIRST);
        $this->assertSame(7, $changed[$default->id]->type);
        $this->assertSame($default->display_title, $changed[$default->id]->displayName);
        $this->assertArrayNotHasKey($other->id, $changed);
        $this->assertArrayNotHasKey($other->id, $this->sync->getAllFolders());
    }

    public function testCannotRenameOrDeleteDefaultThroughSyncroton(): void
    {
        $default = $this->folders->defaultFor(COMPANY_FIRST);
        $id = $this->sync->createEntry($default->id, new Syncroton_Model_Task(['subject' => 'Keep']));
        foreach (['FolderUpdate', 'FolderDelete'] as $name) {
            $xml = $this->folderCommand($name, $this->sync->getFolder($default->id));
            $this->assertNotSame('1', $xml->getElementsByTagName('Status')->item(0)->textContent);
            $this->assertSame($default->title, $this->folders->get($default->id)->title);
            $this->assertSame($default->id, $this->tasks->get($id)->folder_id);
        }
    }

    public function testManageUserFolderAndMoveTask(): void
    {
        $folder = $this->sync->createFolder(new Syncroton_Model_Folder(['displayName' => 'New', 'type' => 15]));
        $this->assertSame(15, $folder->type);
        $folder->displayName = 'Updated';
        $this->assertSame('Updated', $this->sync->updateFolder($folder)->displayName);
        $folder->id = 'internal-device-id';
        $this->assertSame(self::TASK, $this->sync->moveItem(self::FOLDER, self::TASK, $folder->serverId));
        $this->assertSame([], $this->sync->getServerEntries(self::FOLDER, null));
        $this->assertSame([self::TASK], $this->sync->getServerEntries($folder, null));
        $this->assertSame([self::TASK], $this->sync->getChangedEntries($folder, new DateTime('-1 day')));
        $this->assertTrue($this->sync->deleteFolder($folder));
        $this->assertFalse($this->folders->exists(['id' => $folder->serverId]));
        $this->assertFalse($this->tasks->exists(['id' => self::TASK]));
    }

    public function testTaskRoundTripAndPartialChanges(): void
    {
        Configure::write('App.defaultTimezone', 'Europe/Ljubljana');
        $entry = new Syncroton_Model_Task(new SimpleXMLElement(
            '<ApplicationData xmlns:t="uri:Tasks" xmlns:b="uri:AirSyncBase">' .
            '<t:Subject>Poskus</t:Subject><t:Importance>2</t:Importance><t:Complete>1</t:Complete>' .
            '<t:DateCompleted>2026-07-12T11:15:00.000Z</t:DateCompleted>' .
            '<t:DueDate>2026-08-11T00:00:00.000Z</t:DueDate><t:UtcDueDate>2026-08-10T22:00:00.000Z</t:UtcDueDate>' .
            '<b:Body><b:Type>1</b:Type><b:Data>ČŠŽ</b:Data></b:Body></ApplicationData>',
        ));
        $id = $this->sync->createEntry(self::FOLDER, $entry);
        $task = $this->tasks->get($id);
        $this->assertSame('2026-08-11', $task->deadline->format('Y-m-d'));
        $this->assertSame(USER_ADMIN, $task->user_id);
        $this->assertSame(USER_ADMIN, $task->tasker_id);
        $this->assertSame(COMPANY_FIRST, $task->owner_id);
        $collection = new Syncroton_Model_SyncCollection(['collectionId' => self::FOLDER]);
        $out = $this->sync->getEntry($collection, $id);
        $this->assertSame('Poskus', $out->subject);
        $this->assertSame('ČŠŽ', $out->body->data);
        $this->assertSame(2, $out->importance);
        $this->assertSame(1, $out->complete);
        $this->assertSame('2026-07-12T11:15:00+00:00', $out->dateCompleted->format('c'));
        $this->assertSame('2026-08-11T00:00:00+00:00', $out->dueDate->format('c'));
        $this->assertSame('2026-08-10T22:00:00+00:00', $out->utcDueDate->format('c'));
        $this->assertDueDates($out, '2026-08-11T00:00:00.000Z', '2026-08-10T22:00:00.000Z');

        $this->sync->updateEntry(self::FOLDER, $id, new Syncroton_Model_Task(['complete' => 0]));
        $out = $this->sync->getEntry($collection, $id);
        $this->assertSame(0, $out->complete);
        $this->assertFalse(isset($out->dateCompleted));
        $this->assertSame('Poskus', $out->subject);
        $this->assertSame('2026-08-11', $out->dueDate->format('Y-m-d'));

        $this->sync->updateEntry(self::FOLDER, $id, new Syncroton_Model_Task([
            'utcDueDate' => new DateTime('2026-12-11T23:00:00Z'),
        ]));
        $out = $this->sync->getEntry($collection, $id);
        $this->assertSame('2026-12-12', $out->dueDate->format('Y-m-d'));
        $this->assertSame('2026-12-11T23:00:00+00:00', $out->utcDueDate->format('c'));
        $this->assertDueDates($out, '2026-12-12T00:00:00.000Z', '2026-12-11T23:00:00.000Z');
        $this->assertTrue($this->sync->deleteEntry(self::FOLDER, $id, []));
        $this->assertFalse($this->tasks->exists(['id' => $id]));
    }

    /**
     * @param \Syncroton_Model_Task $entry Outgoing task.
     * @param string $local Local clock date.
     * @param string $utc UTC instant.
     * @return void
     */
    private function assertDueDates(Syncroton_Model_Task $entry, string $local, string $utc): void
    {
        $xml = new DOMDocument();
        $root = $xml->createElementNS('uri:AirSync', 'ApplicationData');
        $xml->appendChild($root);
        $entry->appendXML($root, $this->device);
        $this->assertSame($local, $xml->getElementsByTagNameNS('uri:Tasks', 'DueDate')->item(0)->textContent);
        $this->assertSame($utc, $xml->getElementsByTagNameNS('uri:Tasks', 'UtcDueDate')->item(0)->textContent);
    }

    public function testVisibilityAndEmptyFolder(): void
    {
        $other = $this->folders->defaultFor(COMPANY_FIRST);
        $keep = $this->sync->createEntry($other->id, new Syncroton_Model_Task(['subject' => 'Elsewhere']));
        $this->tasks->updateAll(['tasker_id' => USER_COMMON], ['id' => self::TASK]);
        $ids = [];
        foreach ([null, USER_ADMIN, USER_COMMON] as $assignee) {
            $task = $this->tasks->newEntity([
                'owner_id' => COMPANY_FIRST,
                'folder_id' => self::FOLDER,
                'title' => 'From colleague',
                'user_id' => USER_COMMON,
                'tasker_id' => $assignee,
            ]);
            $this->tasks->saveOrFail($task);
            $ids[] = $task->id;
        }
        [$shared, $assigned, $private] = $ids;
        $expected = [self::TASK, $shared, $assigned];
        $this->assertEqualsCanonicalizing($expected, $this->sync->getServerEntries(self::FOLDER, null));
        $this->assertEqualsCanonicalizing(
            $expected,
            $this->sync->getChangedEntries(self::FOLDER, new DateTime('2015-01-01')),
        );
        $this->assertTrue($this->sync->emptyFolderContents(self::FOLDER, []));
        $this->assertSame([], $this->sync->getServerEntries(self::FOLDER, null));
        $this->assertSame(self::FOLDER, $this->tasks->get($private)->folder_id);
        $this->assertSame($other->id, $this->tasks->get($keep)->folder_id);
        $this->expectException(Syncroton_Exception_NotFound::class);
        $this->sync->deleteFolder(self::FOLDER);
    }

    public function testCannotCreateInForeignFolder(): void
    {
        $other = $this->folders->defaultFor(self::OTHER_COMPANY);
        $this->expectException(Syncroton_Exception_NotFound::class);
        $this->sync->createEntry($other->id, new Syncroton_Model_Task(['subject' => 'Rejected']));
    }

    public function testCannotMoveToForeignFolder(): void
    {
        $other = $this->folders->defaultFor(self::OTHER_COMPANY);
        $this->expectException(MoveError::class);
        $this->expectExceptionCode(MoveError::INVALID_DESTINATION);
        $this->sync->moveItem(self::FOLDER, self::TASK, $other->id);
    }

    public function testForeignTasksAreExcludedEvenWithAnInconsistentFolder(): void
    {
        $this->tasks->updateAll(['owner_id' => self::OTHER_COMPANY], ['id' => self::TASK]);
        $this->assertSame([], $this->sync->getServerEntries(self::FOLDER, null));
        $this->assertSame([], $this->sync->getChangedEntries(self::FOLDER, new DateTime('2015-01-01')));
        $this->sync->emptyFolderContents(self::FOLDER, []);
        $this->assertTrue($this->tasks->exists(['id' => self::TASK]));
        $this->expectException(Syncroton_Exception_NotFound::class);
        $this->sync->deleteEntry(self::FOLDER, self::TASK, []);
    }

    public function testCannotEditTaskOutsideUserScope(): void
    {
        $this->tasks->updateAll(['user_id' => USER_COMMON, 'tasker_id' => USER_COMMON], ['id' => self::TASK]);
        $this->expectException(Syncroton_Exception_NotFound::class);
        $this->sync->updateEntry(self::FOLDER, self::TASK, new Syncroton_Model_Task(['complete' => 1]));
    }

    public function testStaleDeleteAfterMoveDoesNotDeleteTask(): void
    {
        $default = $this->folders->defaultFor(COMPANY_FIRST);
        $this->sync->moveItem(self::FOLDER, self::TASK, $default->id);
        $this->expectException(Syncroton_Exception_NotFound::class);
        $this->sync->deleteEntry(self::FOLDER, self::TASK, []);
    }

    public function testEstimateCountsEachChangeOnce(): void
    {
        $folder = $this->sync->getFolder(self::FOLDER);
        $state = new Syncroton_Model_SyncState(['lastsync' => new DateTime('2015-01-01')]);
        $content = $this->createStub(Syncroton_Backend_IContent::class);
        $content->method('getFolderState')->willReturn([], [self::TASK, 'deleted'], [self::TASK]);
        $this->assertSame(1, $this->sync->getCountOfChanges($content, $folder, $state));
        $this->assertSame(2, $this->sync->getCountOfChanges($content, $folder, $state));
        $state->lastsync = new DateTime('2016-01-01');
        $this->assertFalse($this->sync->hasChanges($content, $folder, $state));
    }

    public function testChangeWindowIncludesOnlyTheFinalBoundary(): void
    {
        Configure::write('App.defaultTimezone', 'Europe/Ljubljana');
        $time = new DateTime('2015-12-07T16:05:06Z');
        $this->assertSame(
            [self::TASK],
            $this->sync->getChangedEntries(self::FOLDER, (clone $time)->modify('-1 second'), $time),
        );
        $this->assertSame(
            [],
            $this->sync->getChangedEntries(self::FOLDER, $time, (clone $time)->modify('+1 second')),
        );
    }
}
