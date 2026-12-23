<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * App\Controller\TasksController Test Case
 */
class TasksControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    public array $fixtures = [
        'app.Tasks',
        'app.TasksFolders',
        'app.Users',
    ];

    /**
     * Login method
     *
     * @var string $userId User id
     * @return void
     */
    private function login($userId)
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);
        $this->session(['Auth' => $user]);
    }

    /**
     * Test index method
     *
     * @return void
     */
    public function testIndex()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/tasks/index');
        $this->assertResponseOk();

        $this->get('/tasks/index?folder=6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');
        $this->assertResponseOk();

        $this->get('/tasks/index?due=tomorrow');
        $this->assertResponseOk();

        $this->get('/tasks/index?completed=only');
        $this->assertResponseOk();

        $this->get('/tasks/index?q=Milk&due=overdue&folder=6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');
        $this->assertResponseOk();
        $this->assertResponseContains('id="panel-list"');

        $this->get('/tasks/index?due=nonsense');
        $this->assertResponseOk();
    }

    /**
     * Test edit method
     *
     * @return void
     */
    public function testEdit()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/tasks/edit/b3a635df-c8dc-4fc4-82a9-062002007571');
        $this->assertResponseOk();

        $this->get('/tasks/edit');
        $this->assertResponseOk();

        $data = [
            'id' => 'b3a635df-c8dc-4fc4-82a9-062002007571',
            'owner_id' => COMPANY_FIRST,
            'folder_id' => '6a4b457b-0394-4b5b-a4b9-d0f602c4d98f',
            'user_id' => USER_ADMIN,
            'tasker_id' => USER_ADMIN,
            'title' => 'New Task Title',
            'descript' => 'This is a simple Task',
            'started' => '2015-12-07',
            'deadline' => '2015-12-07',
            'completed' => null,
            'priority' => 1,
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/tasks/edit/b3a635df-c8dc-4fc4-82a9-062002007571', $data);
        $this->assertRedirect(['action' => 'index']);
    }

    /**
     * Test edit method
     *
     * @return void
     */
    public function testToggle()
    {
        // Set session data
        $this->login(USER_ADMIN);

        // only POST changes the task
        $this->get('/tasks/toggle/b3a635df-c8dc-4fc4-82a9-062002007571');
        $this->assertResponseCode(405);

        $this->enableCsrfToken();
        $this->post('/tasks/toggle/b3a635df-c8dc-4fc4-82a9-062002007571');
        $this->assertRedirect(['action' => 'index']);

        $task = TableRegistry::getTableLocator()->get('Tasks')->get('b3a635df-c8dc-4fc4-82a9-062002007571');
        $this->assertNotEmpty($task->completed);
    }

    /**
     * Test delete method
     *
     * @return void
     */
    public function testDelete()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/tasks/delete/b3a635df-c8dc-4fc4-82a9-062002007571');
        $this->assertResponseCode(405);

        $this->enableCsrfToken();
        $this->post('/tasks/delete/b3a635df-c8dc-4fc4-82a9-062002007571');
        $this->assertRedirect(['action' => 'index']);

        $this->disableErrorHandlerMiddleware();
        $this->expectException(RecordNotFoundException::class);
        TableRegistry::getTableLocator()->get('Tasks')->get('b3a635df-c8dc-4fc4-82a9-062002007571');
    }

    /**
     * Test the dashboard card and its filter
     *
     * @return void
     */
    public function testCard()
    {
        $this->login(USER_ADMIN);

        $this->get('/');
        $this->assertResponseOk();
        $this->assertResponseContains('id="dashboard-tasks"');
        $this->assertResponseContains('tasks-add');
        $this->assertResponseNotContains('tasks-filter-toggle is-active');

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/tasks/card?apply=1&due=today&completed=1');
        $this->assertResponseOk();
        $this->assertResponseContains('tasks-filter-toggle is-active');
        $this->assertSession(
            ['due' => 'today', 'folder' => '', 'completed' => true],
            'Tasks.dashboardFilter',
        );

        // the add link keeps the list and the due date (no double escaping)
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/tasks/card?apply=1&due=today&folder=6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');
        $this->assertResponseContains('folder=6a4b457b-0394-4b5b-a4b9-d0f602c4d98f&amp;due=today"');
        $this->assertResponseNotContains('&amp;amp;');

        // invalid values are ignored
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/tasks/card?apply=1&due=whatever&folder=unknown');
        $this->assertResponseOk();
        $this->assertResponseNotContains('tasks-filter-toggle is-active');
    }

    /**
     * Test toggling a task from the dashboard card
     *
     * @return void
     */
    public function testToggleAjax()
    {
        $this->login(USER_ADMIN);
        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']]);

        $this->post('/tasks/toggle/b3a635df-c8dc-4fc4-82a9-062002007571');
        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $result = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($result['success']);
        $this->assertTrue($result['completed']);
    }

    /**
     * Test adding a task from the popup
     *
     * @return void
     */
    public function testEditAjax()
    {
        $this->login(USER_ADMIN);

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/tasks/edit?folder=6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');
        $this->assertResponseOk();
        $this->assertResponseContains('task-title');

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/tasks/edit', [
            'title' => 'Popup task',
            'folder_id' => '6a4b457b-0394-4b5b-a4b9-d0f602c4d98f',
            'tasker_id' => USER_ADMIN,
        ]);
        $this->assertResponseOk();
        $result = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($result['success']);

        // validation errors return the form for the popup
        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/tasks/edit', ['title' => '', 'folder_id' => '6a4b457b-0394-4b5b-a4b9-d0f602c4d98f']);
        $this->assertResponseOk();
        $this->assertResponseContains('<form');
    }

    /**
     * Owner, author and a list of another company are not taken from the request
     *
     * @return void
     */
    public function testEditProtectedFields()
    {
        $this->login(USER_ADMIN);
        $Folders = TableRegistry::getTableLocator()->get('TasksFolders');
        $foreign = $Folders->newEntity(['title' => 'Foreign']);
        $foreign->owner_id = '00000000-0000-0000-0000-000000000099';
        $Folders->saveOrFail($foreign);

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['Accept' => 'application/json']]);
        $this->post('/tasks/edit', [
            'title' => 'Protected',
            'folder_id' => '6a4b457b-0394-4b5b-a4b9-d0f602c4d98f',
            'owner_id' => '00000000-0000-0000-0000-000000000099',
            'user_id' => USER_COMMON,
        ]);
        $this->assertResponseOk();
        $result = json_decode((string)$this->_response->getBody(), true);
        $task = TableRegistry::getTableLocator()->get('Tasks')->get($result['id']);
        $this->assertSame(COMPANY_FIRST, $task->owner_id);
        $this->assertSame(USER_ADMIN, $task->user_id);

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['Accept' => 'application/json']]);
        $this->post('/tasks/edit', ['title' => 'Foreign list', 'folder_id' => $foreign->id]);
        $this->assertResponseCode(422);
        $this->assertFalse(TableRegistry::getTableLocator()->get('Tasks')->exists(['title' => 'Foreign list']));
    }

    public function testPartialEditKeepsExistingFolderUnlessExplicitlyCleared(): void
    {
        $this->login(USER_ADMIN);
        $id = 'b3a635df-c8dc-4fc4-82a9-062002007571';
        $tasks = TableRegistry::getTableLocator()->get('Tasks');
        $original = $tasks->get($id)->folder_id;
        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['Accept' => 'application/json']]);
        $this->patch('/tasks/edit/' . $id, ['title' => 'Updated']);
        $this->assertResponseOk();
        $this->assertSame($original, $tasks->get($id)->folder_id);

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['Accept' => 'application/json']]);
        $this->patch('/tasks/edit/' . $id, ['folder_id' => '']);
        $this->assertResponseOk();
        $folders = TableRegistry::getTableLocator()->get('TasksFolders');
        $this->assertSame($folders->defaultFor(COMPANY_FIRST)->id, $tasks->get($id)->folder_id);
    }

    /**
     * A task without a folder goes to the default folder, listed on the card without a folder title
     *
     * @return void
     */
    public function testDefaultFolderTask()
    {
        $this->login(USER_ADMIN);

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['Accept' => 'application/json']]);
        $this->post('/tasks/edit', ['title' => 'No folder given']);
        $this->assertResponseOk();
        $result = json_decode((string)$this->_response->getBody(), true);

        /** @var \App\Model\Table\TasksFoldersTable $Folders */
        $Folders = TableRegistry::getTableLocator()->get('TasksFolders');
        $default = $Folders->defaultFor(COMPANY_FIRST);
        $task = TableRegistry::getTableLocator()->get('Tasks')->get($result['id']);
        $this->assertSame($default->id, $task->folder_id);

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/tasks/card?apply=1');
        $this->assertResponseContains('No folder given');
        $this->assertResponseNotContains('<span>' . h($default->title) . '</span>');
        $this->assertResponseContains('Random Task Folder');

        // the default folder can be used as a filter
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/tasks/card?apply=1&folder=' . $default->id);
        $this->assertResponseContains('No folder given');
        $this->assertResponseNotContains('Bring Milk');
    }
}
