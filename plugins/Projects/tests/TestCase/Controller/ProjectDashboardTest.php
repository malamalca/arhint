<?php
declare(strict_types=1);

namespace Projects\Test\TestCase\Controller;

use App\AppPluginsEnum;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Projects\Lib\KnowledgeBase\KbDocument;
use Projects\Lib\KnowledgeBase\KbOperationApplier;
use Projects\Lib\KnowledgeBase\KbService;
use Projects\Lib\ProjectsFuncs;

/**
 * The project page as a work centre: what it shows and what can be done from it.
 */
class ProjectDashboardTest extends TestCase
{
    use IntegrationTestTrait;

    private const PROJECT = '4dd53305-9715-4be4-b169-20defe113d2a';
    private const MEMBER_PROJECT = '4dd53305-9715-4be4-b169-20defe113d2b';
    private const MILESTONE = 'aabbccdd-0000-0000-0000-000000000001';
    private const VIEW = '/projects/projects/view/';

    /**
     * @var array<int, string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.Logs',
        'plugin.Projects.Projects',
        'plugin.Projects.ProjectsUsers',
        'plugin.Projects.ProjectsMilestones',
        'plugin.Projects.ProjectsTasks',
        'plugin.Projects.ProjectsWorkhours',
        'plugin.Projects.ProjectsAuthorityCases',
        'plugin.Projects.ProjectsAuthorityEvents',
        'plugin.Projects.ProjectsAuthorityReviews',
        'plugin.Projects.ProjectsKbRevisions',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.Documents',
        'plugin.Documents.Invoices',
    ];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->login(USER_ADMIN);
    }

    /**
     * @param string $userId User id.
     * @return void
     */
    private function login(string $userId): void
    {
        $this->session(['Auth' => $this->fetchTable('Users')->get($userId)]);
    }

    /**
     * @param array<string, mixed> $data Fields.
     * @return string Id of the task.
     */
    private function addTask(array $data): string
    {
        $tasks = $this->fetchTable('Projects.ProjectsTasks');
        $task = $tasks->newEntity($data + [
            'project_id' => self::PROJECT, 'milestone_id' => self::MILESTONE, 'user_id' => USER_ADMIN,
        ]);
        $tasks->saveOrFail($task);

        return (string)$task->get('id');
    }

    /**
     * Remove everything a project may have.
     *
     * @param string $projectId Project id.
     * @return void
     */
    private function emptyProject(string $projectId): void
    {
        foreach (['ProjectsMilestones', 'ProjectsWorkhours', 'ProjectsUsers'] as $table) {
            $this->fetchTable('Projects.' . $table)->deleteAll(['project_id' => $projectId]);
        }
        $this->fetchTable('App.Logs')->deleteAll(['foreign_id' => $projectId]);
        $this->fetchTable('Projects.Projects')->updateAll(['descript' => null], ['id' => $projectId]);
    }

    /**
     * @return void
     */
    public function testEverythingIsOnOnePage(): void
    {
        $this->addTask(['title' => 'Preveri odmike']);
        (new KbService())->apply(self::PROJECT, [
            ['op' => 'add_item', 'section' => 'deadlines', 'date' => Date::today()->addDays(5)->format('Y-m-d'),
                'text' => 'Dopolnitev vloge'],
            ['op' => 'add_item', 'section' => 'warnings', 'severity' => 'high', 'text' => 'Odmik ni potrjen'],
        ], KbOperationApplier::MCP);
        $this->fetchTable('Documents.Invoices')->updateAll(['project_id' => self::PROJECT], ['1 = 1']);
        $this->fetchTable('Documents.Documents')->updateAll(['project_id' => self::PROJECT], ['1 = 1']);

        $this->get(self::VIEW . self::PROJECT);

        $this->assertResponseOk();
        foreach (['state', 'milestones', 'deadlines', 'workhours', 'documents', 'invoices'] as $panel) {
            $this->assertResponseContains('id="project-' . $panel . '"');
        }
        foreach (['Preveri odmike', 'Dopolnitev vloge', 'Odmik ni potrjen', '04:00', 'pd-figures'] as $text) {
            $this->assertResponseContains($text);
        }
        // Issued and received invoices keep their own totals.
        $this->assertResponseContains('First received document');
        $this->assertResponseContains('353,80');
        $this->assertResponseContains('122,00');
        $this->assertResponseNotContains('475,80');
        // Entries for everything, documents and invoices included.
        foreach (
            [
                'projects-logs/edit', 'projects-tasks/edit', 'projects-workhours/edit', 'projects-authorities/edit-case',
                'projects-milestones/edit', 'projects/user/', 'documents/documents/edit', 'documents/invoices/edit',
            ] as $url
        ) {
            $this->assertResponseRegExp('#href="[^"]*' . preg_quote($url, '#') . '#i');
        }
    }

    /**
     * @return void
     */
    public function testEmptyProjectOffersTheFirstEntries(): void
    {
        $this->emptyProject(self::PROJECT);

        $this->get(self::VIEW . self::PROJECT);

        $this->assertResponseOk();
        $this->assertResponseContains('id="project-start"');
        $this->assertResponseContains('pd-add');
        $this->assertResponseNotContains('pd-figures');
        $this->assertResponseNotContains('id="project-logs"');
    }

    /**
     * @return void
     */
    public function testMemberSeesOnlyAllowedActionsAndOwnHours(): void
    {
        $hours = $this->fetchTable('Projects.ProjectsWorkhours');
        foreach ([USER_ADMIN => 7200, USER_COMMON => 3600] as $userId => $duration) {
            $hours->saveOrFail($hours->newEntity([
                'project_id' => self::MEMBER_PROJECT, 'user_id' => $userId,
                'started' => new DateTime('2026-01-05 08:00'), 'duration' => $duration,
            ]));
        }
        $this->login(USER_COMMON);

        $this->get(self::VIEW . self::MEMBER_PROJECT);

        $this->assertResponseOk();
        $this->assertResponseContains('projects-logs/edit');
        $this->assertResponseContains('01:00');
        $this->assertResponseNotContains('03:00');
        $this->assertResponseNotContains('02:00');
        $this->assertResponseNotContains('id="project-status"');
        $this->assertResponseNotContains('id="project-users"');
        $this->assertResponseNotContains('projects-milestones/edit');
        $this->assertResponseNotContains('/projects/projects/delete/');
    }

    /**
     * @return void
     */
    public function testDocumentsStayHiddenWithoutAccess(): void
    {
        $this->fetchTable('Documents.Documents')->updateAll(['project_id' => self::MEMBER_PROJECT], ['1 = 1']);
        $this->fetchTable('Users')->updateAll(
            ['access' => 65535 & ~(1 << AppPluginsEnum::Documents->getOrdinal())],
            ['id' => USER_COMMON],
        );
        $this->login(USER_COMMON);

        $this->get(self::VIEW . self::MEMBER_PROJECT);

        $this->assertResponseOk();
        $this->assertResponseNotContains('id="project-documents"');
        $this->assertResponseNotContains('First issued document');
    }

    /**
     * @return void
     */
    public function testClosedMilestonesAndTheirOpenTasks(): void
    {
        $this->addTask(['title' => 'Pozabljeno opravilo']);
        $this->fetchTable('Projects.ProjectsMilestones')
            ->updateAll(['date_complete' => new Date('2026-05-04')], ['id' => self::MILESTONE]);

        $this->get(self::VIEW . self::PROJECT);
        $this->assertResponseContains('Pozabljeno opravilo');
        $this->assertResponseNotContains('projects-milestones/reopen/' . self::MILESTONE);

        $this->get(self::VIEW . self::PROJECT . '?tab=milestones&ms=closed');
        $this->assertResponseContains('projects-milestones/reopen/' . self::MILESTONE);
    }

    /**
     * @return void
     */
    public function testStatusAndTaskAreChangedFromThePage(): void
    {
        $task = $this->addTask(['title' => 'Preveri odmike']);
        $projects = $this->fetchTable('Projects.Projects');
        $before = $projects->get(self::PROJECT);

        $this->post('/projects/projects-tasks/edit/' . $task, [
            'status' => ProjectsFuncs::STATUS_CLOSED, 'referer' => self::VIEW . self::PROJECT . '?tab=milestones',
        ]);
        $this->assertRedirectContains('tab=milestones');
        $saved = $this->fetchTable('Projects.ProjectsTasks')->get($task);
        $this->assertNotNull($saved->get('closed'));
        $this->assertSame('Preveri odmike', $saved->get('title'));

        $status = '4dd53305-9715-4be4-b169-20defe113d99';
        $this->post('/projects/projects/edit/' . self::PROJECT, ['status_id' => $status]);
        $this->assertRedirect();
        $after = $projects->get(self::PROJECT);
        $this->assertSame($status, $after->get('status_id'));
        $this->assertSame($before->get('title'), $after->get('title'));
        $this->assertSame($before->get('no'), $after->get('no'));
    }

    /**
     * @return void
     */
    public function testFirstTaskBringsItsMilestone(): void
    {
        $milestones = $this->fetchTable('Projects.ProjectsMilestones');
        $milestones->deleteAll(['project_id' => self::PROJECT]);

        $this->get('/projects/projects-tasks/edit?project=' . self::PROJECT);
        $this->assertResponseContains('name="new_milestone"');

        $this->post('/projects/projects-tasks/edit?project=' . self::PROJECT, [
            'title' => '', 'new_milestone' => 'Splošno',
        ]);
        $this->assertSame(0, $milestones->find()->where(['project_id' => self::PROJECT])->count());

        $this->post('/projects/projects-tasks/edit?project=' . self::PROJECT, [
            'title' => 'Prvo opravilo', 'new_milestone' => 'Splošno',
        ]);
        $this->assertRedirect();
        $milestone = $milestones->find()->where(['project_id' => self::PROJECT])->firstOrFail();
        $this->assertSame('Splošno', $milestone->get('title'));
        $task = $this->fetchTable('Projects.ProjectsTasks')->find()->where(['title' => 'Prvo opravilo'])->firstOrFail();
        $this->assertSame($milestone->get('id'), $task->get('milestone_id'));
    }

    /**
     * @return void
     */
    public function testTimerRunsAndStops(): void
    {
        $url = '/projects/projects-workhours/timer/' . self::PROJECT;
        $this->post($url, ['mode' => 'start']);
        $this->assertRedirectContains('tab=workhours');
        $running = $this->fetchTable('Projects.ProjectsWorkhours')->find()->where(['is_running' => true]);
        $this->assertSame(1, $running->count());

        $this->get(self::VIEW . self::PROJECT);
        $this->assertResponseContains('>stop</i>');

        $this->post($url, ['mode' => 'stop']);
        $this->assertSame(0, $running->all()->count());

        $this->login(USER_COMMON);
        $this->post($url, ['mode' => 'start']);
        $this->assertResponseError();
        $this->get($url);
        $this->assertResponseError();
    }

    /**
     * Closing an item keeps the review of the overview and the reviewed sources.
     *
     * @return void
     */
    public function testResolvingKeepsTheReview(): void
    {
        $service = new KbService();
        $sources = ['logs' => ['count' => 3]];
        $service->apply(self::PROJECT, [
            ['op' => 'add_item', 'section' => 'warnings', 'severity' => 'high', 'text' => 'Odmik ni potrjen'],
        ], KbOperationApplier::MCP, null, null, null, $sources);
        $projects = $this->fetchTable('Projects.Projects');
        $before = $projects->get(self::PROJECT);
        $item = KbDocument::parse((string)$before->get('descript'))->items('warnings')[0]->id;
        $url = '/projects/projects-knowledge/resolve/' . self::PROJECT;

        $this->login(USER_COMMON);
        $this->post($url, ['item_id' => $item]);
        $this->assertResponseError();

        $this->login(USER_ADMIN);
        $this->post($url, ['item_id' => $item]);
        $this->assertRedirectContains(self::VIEW . self::PROJECT);

        $after = $projects->get(self::PROJECT);
        $this->assertFalse(KbDocument::parse((string)$after->get('descript'))->findItem($item)->isOpen());
        $this->assertEquals($before->get('kb_synced'), $after->get('kb_synced'));
        $revision = $this->fetchTable('Projects.ProjectsKbRevisions')->find()
            ->where(['project_id' => self::PROJECT, 'version' => $after->get('kb_version')])->firstOrFail();
        $this->assertSame('manual', $revision->get('source'));
        $this->assertEquals($sources, json_decode((string)$revision->get('operations'), true)['sources']);

        // A second click finds nothing to close.
        $this->post($url, ['item_id' => $item]);
        $this->assertSame($after->get('kb_version'), $projects->get(self::PROJECT)->get('kb_version'));
    }

    /**
     * @return void
     */
    public function testMapPopupAndExportsStaySmall(): void
    {
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get(self::VIEW . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseNotContains('project-dashboard');
        $user = $this->fetchTable('App.Users')->get(USER_ADMIN);
        $this->assertResponseContains('<td>' . h($user->get('name')) . '</td>');

        $this->configRequest(['headers' => []]);
        $this->get(self::VIEW . self::PROJECT . '.txt');
        $this->assertResponseOk();
        $this->assertResponseContains('First Project Title');
    }
}
