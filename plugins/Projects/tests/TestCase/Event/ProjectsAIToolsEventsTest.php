<?php
declare(strict_types=1);

namespace Projects\Test\TestCase\Event;

use App\Mcp\McpContext;
use App\Model\Entity\McpGrant;
use App\Model\Entity\User;
use App\Service\McpAccess;
use ArrayObject;
use Authorization\AuthorizationServiceInterface;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Projects\Event\ProjectsAIToolsEvents;
use Projects\Event\ProjectsMcpEvents;
use Projects\Lib\KnowledgeBase\KbDocument;
use Projects\Lib\KnowledgeBase\KbService;

/**
 * Projects\Event\ProjectsAIToolsEvents Test Case
 */
class ProjectsAIToolsEventsTest extends TestCase
{
    protected array $fixtures = [
        'app.Users',
        'app.Logs',
        'plugin.Projects.LogsAnalysis',
        'plugin.Projects.Projects',
        'plugin.Projects.ProjectsMilestones',
        'plugin.Projects.ProjectsTasks',
        'plugin.Projects.ProjectsWorkhours',
        'plugin.Projects.ProjectsUsers',
        'plugin.Projects.ProjectsKbRevisions',
        'plugin.Crm.Contacts',
        'plugin.Projects.ProjectsAuthorityCases',
        'plugin.Projects.ProjectsAuthorityEvents',
        'plugin.Projects.ProjectsAuthorityEventDocuments',
        'plugin.Projects.ProjectsAuthorityReviews',
        'plugin.Projects.ProjectsAuthorityCalendarLinks',
        'app.Events',
        'plugin.Documents.Documents',
        'plugin.Documents.DocumentsCounters',
        'app.Attachments',
    ];

    private const DOCUMENT = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';

    protected ProjectsAIToolsEvents $listener;
    protected User $user;

    /** Fixture project IDs */
    private const PROJECT_1 = '4dd53305-9715-4be4-b169-20defe113d2a';
    private const PROJECT_2 = '4dd53305-9715-4be4-b169-20defe113d2b';

    public function setUp(): void
    {
        parent::setUp();
        $this->listener = new ProjectsAIToolsEvents();

        $authService = $this->createStub(AuthorizationServiceInterface::class);
        $authService->method('applyScope')
            ->willReturnCallback(fn($identity, $action, $resource) => $resource);
        $authService->method('can')
            ->willReturn(true);

        $this->user = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $this->user->setAuthorization($authService);
    }

    // -------------------------------------------------------------------------
    // implementedEvents
    // -------------------------------------------------------------------------

    public function testImplementedEvents(): void
    {
        $events = $this->listener->implementedEvents();

        $this->assertArrayHasKey('App.AIAssistant.registerModule', $events);
        $this->assertArrayHasKey('App.AIAssistant.tools', $events);
        $this->assertArrayHasKey('App.AIAssistant.executeTool', $events);
        $this->assertCount(3, $events);
        $this->assertEquals('aiAssistantRegisterModule', $events['App.AIAssistant.registerModule']);
        $this->assertEquals('aiAssistantTools', $events['App.AIAssistant.tools']);
        $this->assertEquals('aiAssistantExecuteTool', $events['App.AIAssistant.executeTool']);
    }

    // -------------------------------------------------------------------------
    // aiAssistantTools — tool registration
    // -------------------------------------------------------------------------

    public function testAiAssistantToolsRegisters17Tools(): void
    {
        $event = new Event('App.AIAssistant.tools');
        $toolsList = new ArrayObject();
        $this->listener->aiAssistantTools($event, $toolsList);

        $this->assertCount(17, $toolsList);

        $names = array_map(fn($t) => $t->name, iterator_to_array($toolsList));
        $this->assertContains('Projects.search_projects', $names);
        $this->assertContains('Projects.get_project', $names);
        $this->assertContains('Projects.update_project', $names);
        $this->assertContains('Projects.set_project_active', $names);
        $this->assertContains('Projects.add_authority_case', $names);
        $this->assertContains('Projects.add_authority_event', $names);
        $this->assertContains('Projects.get_project_tasks', $names);
        $this->assertContains('Projects.get_task', $names);
        $this->assertContains('Projects.create_task', $names);
        $this->assertContains('Projects.update_task', $names);
        $this->assertContains('Projects.add_task_comment', $names);
        $this->assertContains('Projects.add_project_log', $names);
        $this->assertContains('Projects.log_workhours', $names);
        $this->assertContains('Projects.create_milestone', $names);
        $this->assertContains('Projects.get_project_logs', $names);
        $this->assertContains('Projects.get_project_users', $names);
        $this->assertContains('Projects.get_project_documents', $names);
    }

    // -------------------------------------------------------------------------
    // search_projects
    // -------------------------------------------------------------------------

    public function testSearchProjectsReturnsArray(): void
    {
        $event = $this->makeEvent('Projects.search_projects', []);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.search_projects', []);

        $this->assertIsArray($event->getResult());
    }

    public function testSearchProjectsWithSearchTerm(): void
    {
        $args = ['search' => 'First Project'];
        $event = $this->makeEvent('Projects.search_projects', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.search_projects', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertEquals(self::PROJECT_1, $result[0]->id);
        $this->assertNotEmpty($result[0]->view_url);
        $this->assertStringContainsString('/projects/view/' . self::PROJECT_1, $result[0]->view_url);
    }

    public function testSearchProjectsPromptForActiveProjectsIgnoresBoilerplate(): void
    {
        $projectsTable = TableRegistry::getTableLocator()->get('Projects.Projects');
        $inactiveProject = $projectsTable->newEntity([
            'id' => '4dd53305-9715-4be4-b169-20defe113d2c',
            'owner_id' => COMPANY_FIRST,
            'status_id' => null,
            'no' => '2022-03',
            'title' => 'Archived Project Title',
            'active' => false,
        ]);
        $projectsTable->saveOrFail($inactiveProject);

        $args = ['search' => 'list all active projects'];
        $event = $this->makeEvent('Projects.search_projects', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.search_projects', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        $this->assertSame([self::PROJECT_1, self::PROJECT_2], array_column($result, 'id'));
    }

    // -------------------------------------------------------------------------
    // get_project
    // -------------------------------------------------------------------------

    public function testGetProjectFound(): void
    {
        $args = ['id' => self::PROJECT_1];
        $event = $this->makeEvent('Projects.get_project', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project', $args);

        $result = $event->getResult();
        $this->assertNotNull($result);
        $this->assertIsNotArray($result);
        $this->assertEquals(self::PROJECT_1, $result->id);
        $this->assertEquals('First Project Title', $result->title);
        $this->assertNotEmpty($result->view_url);
        $this->assertStringContainsString('/projects/view/' . self::PROJECT_1, $result->view_url);
        $authorities = $result->toAIArray()['authorities'];
        $this->assertSame(0, $authorities['required_cases']);
        $this->assertSame([], $authorities['cases']);
    }

    public function testGetProjectNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Projects.get_project', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // get_project_tasks
    // -------------------------------------------------------------------------

    public function testGetProjectTasksReturnsArray(): void
    {
        $args = ['project_id' => self::PROJECT_1];
        $event = $this->makeEvent('Projects.get_project_tasks', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_tasks', $args);

        $this->assertIsArray($event->getResult());
    }

    public function testGetProjectTasksProjectNotFound(): void
    {
        $args = ['project_id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Projects.get_project_tasks', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_tasks', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // get_task
    // -------------------------------------------------------------------------

    public function testGetTaskNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Projects.get_task', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_task', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('not found', $result['error']);
    }

    // -------------------------------------------------------------------------
    // create_task
    // -------------------------------------------------------------------------

    public function testCreateTask(): void
    {
        $args = ['project_id' => self::PROJECT_1, 'title' => 'New Test Task'];
        $event = $this->makeEvent('Projects.create_task', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.create_task', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals('New Test Task', $result['title']);
    }

    public function testCreateTaskProjectNotFound(): void
    {
        $args = ['project_id' => '00000000-0000-0000-0000-000000000000', 'title' => 'Task'];
        $event = $this->makeEvent('Projects.create_task', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.create_task', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // update_task
    // -------------------------------------------------------------------------

    public function testUpdateTaskNotFound(): void
    {
        $args = ['id' => '00000000-0000-0000-0000-000000000000', 'title' => 'Updated'];
        $event = $this->makeEvent('Projects.update_task', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_task', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testUpdateTaskUpdatesTitle(): void
    {
        // First create a task, then update it
        $createArgs = ['project_id' => self::PROJECT_1, 'title' => 'Original Title'];
        $createEvent = $this->makeEvent('Projects.create_task', $createArgs);
        $this->listener->aiAssistantExecuteTool($createEvent, 'Projects.create_task', $createArgs);
        $taskId = $createEvent->getResult()['id'];

        $args = ['id' => $taskId, 'title' => 'Updated Title'];
        $event = $this->makeEvent('Projects.update_task', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_task', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals('Updated Title', $result['title']);
    }

    public function testUpdateTaskClose(): void
    {
        $createArgs = ['project_id' => self::PROJECT_1, 'title' => 'Task To Close'];
        $createEvent = $this->makeEvent('Projects.create_task', $createArgs);
        $this->listener->aiAssistantExecuteTool($createEvent, 'Projects.create_task', $createArgs);
        $taskId = $createEvent->getResult()['id'];

        $args = ['id' => $taskId, 'closed' => true];
        $event = $this->makeEvent('Projects.update_task', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_task', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
    }

    // -------------------------------------------------------------------------
    // add_task_comment
    // -------------------------------------------------------------------------

    public function testAddTaskCommentTaskNotFound(): void
    {
        $args = ['task_id' => '00000000-0000-0000-0000-000000000000', 'descript' => 'Hi'];
        $event = $this->makeEvent('Projects.add_task_comment', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.add_task_comment', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testAddTaskComment(): void
    {
        $createArgs = ['project_id' => self::PROJECT_1, 'title' => 'Task For Comment'];
        $createEvent = $this->makeEvent('Projects.create_task', $createArgs);
        $this->listener->aiAssistantExecuteTool($createEvent, 'Projects.create_task', $createArgs);
        $taskId = $createEvent->getResult()['id'];

        $args = ['task_id' => $taskId, 'descript' => 'This is a comment'];
        $event = $this->makeEvent('Projects.add_task_comment', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.add_task_comment', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
    }

    // -------------------------------------------------------------------------
    // add_project_log
    // -------------------------------------------------------------------------

    public function testAddProjectLog(): void
    {
        $args = ['project_id' => self::PROJECT_1, 'descript' => 'Test log entry'];
        $event = $this->makeEvent('Projects.add_project_log', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.add_project_log', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
    }

    public function testAddProjectLogProjectNotFound(): void
    {
        $args = ['project_id' => '00000000-0000-0000-0000-000000000000', 'descript' => 'x'];
        $event = $this->makeEvent('Projects.add_project_log', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.add_project_log', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // log_workhours
    // -------------------------------------------------------------------------

    public function testLogWorkhours(): void
    {
        $args = ['project_id' => self::PROJECT_1, 'duration' => 60, 'descript' => 'Test work'];
        $event = $this->makeEvent('Projects.log_workhours', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.log_workhours', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals(60 * 60, $result['duration']);
    }

    public function testLogWorkhoursProjectNotFound(): void
    {
        $args = ['project_id' => '00000000-0000-0000-0000-000000000000', 'duration' => 30];
        $event = $this->makeEvent('Projects.log_workhours', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.log_workhours', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // create_milestone
    // -------------------------------------------------------------------------

    public function testCreateMilestone(): void
    {
        $args = ['project_id' => self::PROJECT_1, 'title' => 'Milestone Alpha', 'date_due' => '2025-12-31'];
        $event = $this->makeEvent('Projects.create_milestone', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.create_milestone', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals('Milestone Alpha', $result['title']);
    }

    public function testCreateMilestoneProjectNotFound(): void
    {
        $args = ['project_id' => '00000000-0000-0000-0000-000000000000', 'title' => 'M1'];
        $event = $this->makeEvent('Projects.create_milestone', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.create_milestone', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // get_project_logs
    // -------------------------------------------------------------------------

    public function testGetProjectLogsReturnsArray(): void
    {
        $args = ['project_id' => self::PROJECT_1];
        $event = $this->makeEvent('Projects.get_project_logs', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_logs', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertSame(self::PROJECT_1, $result[0]->foreign_id);
    }

    public function testGetProjectLogsProjectNotFound(): void
    {
        $args = ['project_id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Projects.get_project_logs', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_logs', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testGetProjectLogsByTitleFallback(): void
    {
        $args = ['project_id' => 'First Project Title'];
        $event = $this->makeEvent('Projects.get_project_logs', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_logs', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertSame(self::PROJECT_1, $result[0]->foreign_id);
    }

    // -------------------------------------------------------------------------
    // get_project_users
    // -------------------------------------------------------------------------

    public function testGetProjectUsersReturnsArray(): void
    {
        $args = ['project_id' => self::PROJECT_2];
        $event = $this->makeEvent('Projects.get_project_users', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_users', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertSame(self::PROJECT_2, $result[0]->project_id);
    }

    public function testGetProjectUsersProjectNotFound(): void
    {
        $args = ['project_id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Projects.get_project_users', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_users', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // get_project_documents
    // -------------------------------------------------------------------------

    public function testGetProjectDocumentsReturnsGroupedArrays(): void
    {
        $args = ['project_id' => self::PROJECT_1];
        $event = $this->makeEvent('Projects.get_project_documents', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_documents', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('invoices', $result);
        $this->assertArrayHasKey('documents', $result);
        $this->assertArrayHasKey('travel_orders', $result);
        $this->assertIsArray($result['invoices']);
        $this->assertIsArray($result['documents']);
        $this->assertIsArray($result['travel_orders']);
    }

    public function testMcpProjectDocumentsOptionallyIncludesLatestSavedSummary(): void
    {
        TableRegistry::getTableLocator()->get('Documents.Documents')
            ->updateAll(['project_id' => self::PROJECT_1], ['id' => self::DOCUMENT]);
        $tools = new ArrayObject();
        (new ProjectsMcpEvents())->mcpTools(new Event('App.Mcp.tools'), $tools);
        $tool = array_find($tools->getArrayCopy(), fn($tool) => $tool->name() === 'get_project_documents');
        $this->assertNotNull($tool);
        $schema = $tool->inputSchema();
        $this->assertSame('boolean', $schema['properties']['include_summaries']['type']);
        $this->assertSame(['project_id'], $schema['required']);

        $context = new McpContext(new McpAccess(new McpGrant(), $this->user));
        $args = ['project_id' => self::PROJECT_1];
        $withSummaries = $args + ['include_summaries' => true];
        $events = EventManager::instance();
        $events->on($this->listener);
        try {
            $plain = json_decode($tool->run($args, $context), true);
            $this->assertArrayNotHasKey('summary', $plain['documents'][0]);
            $missing = json_decode($tool->run($withSummaries, $context), true);
            $this->assertArrayHasKey('summary', $missing['documents'][0]);
            $this->assertNull($missing['documents'][0]['summary']);

            $analyses = TableRegistry::getTableLocator()->get('LogsAnalysis');
            foreach (['2026-01-02' => 'Odmik 3,00 m', '2026-01-01' => 'Stari pogoj'] as $date => $summary) {
                $analyses->saveOrFail($analyses->newEntity([
                    'event_id' => self::DOCUMENT,
                    'created' => $date . ' 12:00:00',
                    'summary' => $summary,
                ]));
            }
            $result = json_decode($tool->run($withSummaries, $context), true);
            $this->assertSame('Odmik 3,00 m', $result['documents'][0]['summary']);
            $this->assertSame($plain['documents'][0]['view_url'], $result['documents'][0]['view_url']);
            $this->assertSame($plain, json_decode($tool->run($args + ['include_summaries' => false], $context), true));

            $this->user->privileges = 10;
            $this->user->access = 0;
            $restricted = json_decode($tool->run($withSummaries, $context), true);
            $this->assertNull($restricted['documents'][0]['summary']);
        } finally {
            $events->off($this->listener);
        }
    }

    public function testGetProjectDocumentsProjectNotFound(): void
    {
        $args = ['project_id' => '00000000-0000-0000-0000-000000000000'];
        $event = $this->makeEvent('Projects.get_project_documents', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.get_project_documents', $args);

        $result = $event->getResult();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    // -------------------------------------------------------------------------
    // Unknown tool
    // -------------------------------------------------------------------------

    public function testUnknownToolDoesNothing(): void
    {
        $event = $this->makeEvent('Projects.nonexistent_tool', []);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.nonexistent_tool', []);

        $this->assertNull($event->getResult());
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeEvent(string $tool, array $arguments): Event
    {
        return new Event('App.AIAssistant.executeTool', null, [$tool, $arguments, $this->user]);
    }

    // -------------------------------------------------------------------------
    // update_project
    // -------------------------------------------------------------------------

    public function testUpdateProjectReplacesDescription(): void
    {
        $table = TableRegistry::getTableLocator()->get('Projects.Projects');
        $table->updateAll(['descript' => 'Old'], ['id' => self::PROJECT_1]);

        $text = "| Soglasodajalec | Soglasje |\n|---|---|\n| Elektro | da |";
        $args = ['id' => self::PROJECT_1, 'descript' => $text];
        $event = $this->makeEvent('Projects.update_project', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_project', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        $this->assertEquals(self::PROJECT_1, $result['id']);
        $this->assertStringContainsString('/projects/view/' . self::PROJECT_1, $result['view_url']);
        $this->assertEquals($text, $table->get(self::PROJECT_1)->descript);
    }

    public function testUpdateProjectAppendsToDescription(): void
    {
        $table = TableRegistry::getTableLocator()->get('Projects.Projects');
        $table->updateAll(['descript' => 'Old'], ['id' => self::PROJECT_1]);

        $args = ['id' => self::PROJECT_1, 'descript' => 'New', 'mode' => 'append'];
        $event = $this->makeEvent('Projects.update_project', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_project', $args);

        $this->assertArrayNotHasKey('error', $event->getResult());
        $this->assertEquals("Old\n\nNew", $table->get(self::PROJECT_1)->descript);
    }

    public function testUpdateProjectFindsProjectByTitle(): void
    {
        $args = ['id' => 'Second Project Title', 'descript' => 'By title'];
        $event = $this->makeEvent('Projects.update_project', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_project', $args);

        $this->assertEquals(self::PROJECT_2, $event->getResult()['id']);
    }

    public function testUpdateProjectValidatesArguments(): void
    {
        foreach (
            [
                ['id' => self::PROJECT_1, 'descript' => '  '],
                ['id' => self::PROJECT_1, 'descript' => 'x', 'mode' => 'delete'],
                ['id' => '00000000-0000-0000-0000-000000000000', 'descript' => 'x'],
            ] as $args
        ) {
            $event = $this->makeEvent('Projects.update_project', $args);
            $this->listener->aiAssistantExecuteTool($event, 'Projects.update_project', $args);

            $this->assertArrayHasKey('error', $event->getResult());
        }
    }

    // -------------------------------------------------------------------------
    // set_project_active
    // -------------------------------------------------------------------------

    public function testSetProjectActiveArchivesAndLogs(): void
    {
        $args = ['id' => self::PROJECT_1, 'active' => false, 'note' => 'Račun plačan.'];
        $event = $this->makeEvent('Projects.set_project_active', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.set_project_active', $args);

        $result = $event->getResult();
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        $this->assertFalse($result['active']);
        $this->assertTrue($result['changed']);
        $this->assertFalse(TableRegistry::getTableLocator()->get('Projects.Projects')->get(self::PROJECT_1)->active);

        $log = TableRegistry::getTableLocator()->get('App.Logs')->find()
            ->where(['model' => 'Project', 'foreign_id' => self::PROJECT_1])
            ->orderBy(['created' => 'DESC'])
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('Projekt arhiviran. Račun plačan.', $log->descript);
    }

    public function testSetProjectActiveActivatesAgain(): void
    {
        $table = TableRegistry::getTableLocator()->get('Projects.Projects');
        $table->updateAll(['active' => false], ['id' => self::PROJECT_1]);

        $args = ['id' => self::PROJECT_1, 'active' => true];
        $event = $this->makeEvent('Projects.set_project_active', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.set_project_active', $args);

        $this->assertTrue($event->getResult()['active']);
        $this->assertTrue($table->get(self::PROJECT_1)->active);
    }

    public function testSetProjectActiveWithoutChangeWritesNoLog(): void
    {
        $logs = TableRegistry::getTableLocator()->get('App.Logs');
        $before = $logs->find()->count();

        $args = ['id' => self::PROJECT_1, 'active' => true];
        $event = $this->makeEvent('Projects.set_project_active', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.set_project_active', $args);

        $this->assertFalse($event->getResult()['changed']);
        $this->assertSame($before, $logs->find()->count());
    }

    public function testSetProjectActiveValidatesArguments(): void
    {
        foreach (
            [
                ['id' => self::PROJECT_1],
                ['id' => self::PROJECT_1, 'active' => 'maybe'],
                ['id' => '00000000-0000-0000-0000-000000000000', 'active' => false],
            ] as $args
        ) {
            $event = $this->makeEvent('Projects.set_project_active', $args);
            $this->listener->aiAssistantExecuteTool($event, 'Projects.set_project_active', $args);

            $this->assertArrayHasKey('error', $event->getResult(), json_encode($args));
        }
        $this->assertTrue(TableRegistry::getTableLocator()->get('Projects.Projects')->get(self::PROJECT_1)->active);
    }

    // -------------------------------------------------------------------------
    // add_authority_case, add_authority_event
    // -------------------------------------------------------------------------

    /**
     * Run a tool and return its result.
     *
     * @param string $tool Tool name.
     * @param array<string, mixed> $args Arguments.
     * @return mixed
     */
    private function runTool(string $tool, array $args): mixed
    {
        $event = $this->makeEvent($tool, $args);
        $this->listener->aiAssistantExecuteTool($event, $tool, $args);

        return $event->getResult();
    }

    private function addCase(): string
    {
        $result = $this->runTool('Projects.add_authority_case', [
            'project_id' => self::PROJECT_1, 'contact_id' => COMPANY_FIRST, 'title' => 'Elektro',
        ]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['id'];
    }

    public function testAddAuthorityCaseLogsIt(): void
    {
        $caseId = $this->addCase();

        $case = TableRegistry::getTableLocator()->get('Projects.ProjectsAuthorityCases')->get($caseId);
        $this->assertSame(self::PROJECT_1, $case->project_id);
        $this->assertSame(1, $case->sort_order);
        $this->assertTrue(TableRegistry::getTableLocator()->get('App.Logs')->exists([
            'model' => 'Project', 'foreign_id' => self::PROJECT_1, 'descript LIKE' => '%Elektro%',
        ]));

        $result = $this->runTool('Projects.add_authority_case', ['project_id' => self::PROJECT_1, 'title' => 'X']);
        $this->assertArrayHasKey('error', $result, 'An authority (contact_id) is required.');
    }

    public function testAddAuthorityEventRecordsOpinionAnsweringTheApplication(): void
    {
        $caseId = $this->addCase();
        TableRegistry::getTableLocator()->get('Documents.Documents')
            ->updateAll(['project_id' => self::PROJECT_1], ['id' => self::DOCUMENT]);

        $submission = $this->runTool('Projects.add_authority_event', [
            'case_id' => $caseId, 'kind' => 'submission', 'event_date' => '2026-11-02',
        ]);
        $this->assertArrayNotHasKey('error', $submission, json_encode($submission));
        $this->assertSame('waiting', $submission['case_state']['status']);

        $opinion = $this->runTool('Projects.add_authority_event', [
            'case_id' => $caseId, 'kind' => 'opinion', 'event_date' => '2026-11-25',
            'document_ids' => [self::DOCUMENT],
        ]);
        $this->assertArrayNotHasKey('error', $opinion, json_encode($opinion));
        $this->assertSame($submission['id'], $opinion['parent_id'], 'The opinion answers the open application.');
        $this->assertSame(2, $opinion['sequence']);
        $this->assertSame('complete', $opinion['case_state']['status']);
        $this->assertTrue(TableRegistry::getTableLocator()->get('Projects.ProjectsAuthorityEventDocuments')->exists([
            'event_id' => $opinion['id'], 'document_id' => self::DOCUMENT, 'role' => 'primary',
        ]));
    }

    public function testAddAuthorityEventValidatesTheChain(): void
    {
        $caseId = $this->addCase();
        $events = TableRegistry::getTableLocator()->get('Projects.ProjectsAuthorityEvents');

        foreach (
            [
                'unknown kind' => ['case_id' => $caseId, 'kind' => 'approved'],
                'unknown case' => ['case_id' => '00000000-0000-0000-0000-000000000000', 'kind' => 'submission'],
                'opinion without document' => ['case_id' => $caseId, 'kind' => 'opinion'],
                'document of another project' => [
                    'case_id' => $caseId, 'kind' => 'opinion', 'document_ids' => [self::DOCUMENT],
                ],
                'supplement without request' => ['case_id' => $caseId, 'kind' => 'supplement'],
                'void without reason' => ['case_id' => $caseId, 'kind' => 'void'],
            ] as $label => $args
        ) {
            $this->assertArrayHasKey('error', $this->runTool('Projects.add_authority_event', $args), $label);
        }
        $this->assertSame(0, $events->find()->count(), 'Nothing was stored.');
    }

    public function testProjectDescriptionIsPassedToTheModel(): void
    {
        $table = TableRegistry::getTableLocator()->get('Projects.Projects');
        $table->updateAll(['descript' => 'Opis projekta'], ['id' => self::PROJECT_1]);

        $project = $table->get(self::PROJECT_1);

        $this->assertSame('Opis projekta', $project->toAIArray()['descript']);
    }

    public function testUpdateProjectOfKnowledgeBaseAppendsNoteAndRefusesReplace(): void
    {
        $table = TableRegistry::getTableLocator()->get('Projects.Projects');
        $table->updateAll(['descript' => 'Opis', 'kb_format' => 0], ['id' => self::PROJECT_1]);
        (new KbService())->migrateLegacy(self::PROJECT_1);

        $args = ['id' => self::PROJECT_1, 'descript' => 'Prva opomba', 'mode' => 'append'];
        $event = $this->makeEvent('Projects.update_project', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_project', $args);
        $this->assertArrayNotHasKey('error', $event->getResult());

        $args = ['id' => self::PROJECT_1, 'descript' => 'Druga opomba', 'mode' => 'append'];
        $event = $this->makeEvent('Projects.update_project', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_project', $args);
        $this->assertArrayNotHasKey('error', $event->getResult());

        $doc = KbDocument::parse((string)$table->get(self::PROJECT_1)->descript);
        $this->assertSame('Opis', $doc->text('description'));
        $this->assertSame("Prva opomba
Druga opomba", $doc->text('notes'));

        $args = ['id' => self::PROJECT_1, 'descript' => 'Prepis', 'mode' => 'replace'];
        $event = $this->makeEvent('Projects.update_project', $args);
        $this->listener->aiAssistantExecuteTool($event, 'Projects.update_project', $args);
        $this->assertArrayHasKey('error', $event->getResult());
        $this->assertSame($doc->text('notes'), KbDocument::parse((string)$table->get(self::PROJECT_1)->descript)->text('notes'));
    }
}
