<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * TasksFolders\Controller\TasksController Test Case
 */
class TasksFoldersControllerTest extends TestCase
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
     * Test edit method
     *
     * @return void
     */
    public function testEdit()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/tasks-folders/edit/6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');
        $this->assertResponseOk();

        $this->get('/tasks-folders/edit');
        $this->assertResponseOk();

        $data = [
            'id' => '6a4b457b-0394-4b5b-a4b9-d0f602c4d98f',
            'owner_id' => COMPANY_FIRST,
            'title' => 'Random Renamed Task Folder',
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/tasks-folders/edit/6a4b457b-0394-4b5b-a4b9-d0f602c4d98f', $data);
        $this->assertRedirect([
            'controller' => 'Tasks',
            'action' => 'index',
            '?' => ['folder' => '6a4b457b-0394-4b5b-a4b9-d0f602c4d98f'],
        ]);
    }

    /**
     * Test the task lists manager of the dashboard card
     *
     * @return void
     */
    public function testManagerAjax()
    {
        $this->login(USER_ADMIN);

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/tasks-folders/index');
        $this->assertResponseOk();
        $this->assertResponseContains('tasks-folder-new');

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/tasks-folders/edit', ['title' => 'Ajax List', 'owner_id' => 'someone-else']);
        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $result = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($result['success']);

        $folder = TableRegistry::getTableLocator()->get('TasksFolders')->get($result['id']);
        $this->assertSame('Ajax List', $folder->title);
        $this->assertSame(COMPANY_FIRST, $folder->owner_id);

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/tasks-folders/delete/' . $result['id']);
        $this->assertResponseOk();
        $this->assertFalse(TableRegistry::getTableLocator()->get('TasksFolders')->exists(['id' => $result['id']]));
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

        $this->get('/tasks-folders/delete/6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');
        $this->assertResponseCode(405);

        $this->enableCsrfToken();
        $this->post('/tasks-folders/delete/6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');
        $this->assertRedirect(['controller' => 'Tasks', 'action' => 'index']);

        $this->disableErrorHandlerMiddleware();
        $this->expectException(RecordNotFoundException::class);
        TableRegistry::getTableLocator()->get('TasksFolders')->get('6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');
    }

    /**
     * Test reordering the task lists
     *
     * @return void
     */
    public function testReorder()
    {
        $this->login(USER_ADMIN);
        $Folders = TableRegistry::getTableLocator()->get('TasksFolders');
        $second = $Folders->newEntity(['title' => 'AAA second']);
        $second->owner_id = COMPANY_FIRST;
        $Folders->saveOrFail($second);

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/tasks-folders/reorder', ['ids' => ['6a4b457b-0394-4b5b-a4b9-d0f602c4d98f', $second->id]]);
        $this->assertResponseOk();

        $ids = array_keys($Folders->listForOwner(COMPANY_FIRST, false));
        $this->assertSame(['6a4b457b-0394-4b5b-a4b9-d0f602c4d98f', $second->id], $ids);
    }

    /**
     * The default folder is created automatically, hidden in the manager and cannot be changed
     *
     * @return void
     */
    public function testDefaultFolder()
    {
        $this->login(USER_ADMIN);
        /** @var \App\Model\Table\TasksFoldersTable $Folders */
        $Folders = TableRegistry::getTableLocator()->get('TasksFolders');
        $default = $Folders->defaultFor(COMPANY_FIRST);
        $this->assertFalse($default->user_created);
        $this->assertSame($default->id, $Folders->defaultFor(COMPANY_FIRST)->id);
        $this->assertSame($default->id, array_key_first($Folders->listForOwner(COMPANY_FIRST)));

        $Folders->reorder(COMPANY_FIRST, [$default->id, '6a4b457b-0394-4b5b-a4b9-d0f602c4d98f']);
        $this->assertSame(0, $Folders->get($default->id)->sort);
        $this->assertSame(1, $Folders->get('6a4b457b-0394-4b5b-a4b9-d0f602c4d98f')->sort);

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/tasks-folders/index');
        $this->assertResponseOk();
        $this->assertResponseNotContains($default->id);
        $this->assertResponseContains('6a4b457b-0394-4b5b-a4b9-d0f602c4d98f');

        // JSON clients (Roundcube) get the default folder too
        $this->get('/tasks-folders/index.json');
        $this->assertResponseContains($default->id);

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/tasks-folders/edit/' . $default->id, ['title' => 'Renamed']);
        $this->assertResponseCode(403);

        $this->enableCsrfToken();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/tasks-folders/delete/' . $default->id);
        $this->assertResponseCode(403);
        $this->assertTrue($Folders->exists(['id' => $default->id]));
    }
}
