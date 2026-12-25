<?php
declare(strict_types=1);

namespace Projects\Test\TestCase;

use Authorization\AuthorizationService;
use Authorization\Policy\OrmResolver;
use Cake\Cache\Cache;
use Cake\Event\Event;
use Cake\I18n\DateTime;
use Cake\ORM\Exception\PersistenceFailedException;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Projects\Event\ProjectsAIToolsEvents;
use Projects\Filter\ProjectsTasksFilter;
use Projects\Filter\ProjectsWorkhoursFilter;
use Projects\Lib\ProjectsFuncs;
use Projects\Model\Entity\ProjectsTask;
use Projects\Policy\ProjectsMilestonesTablePolicy;
use Projects\Policy\ProjectsTablePolicy;
use Projects\Policy\ProjectsWorkhoursTablePolicy;

class ProjectsRegressionTest extends TestCase
{
    use IntegrationTestTrait;

    protected array $fixtures = [
        'app.Users', 'plugin.Projects.Projects', 'plugin.Projects.ProjectsMilestones',
        'plugin.Projects.ProjectsTasks', 'plugin.Projects.ProjectsTasksComments',
        'plugin.Projects.ProjectsWorkhours', 'plugin.Projects.ProjectsUsers',
    ];
    private const PID = '4dd53305-9715-4be4-b169-20defe113d2a';
    private const MID = 'aabbccdd-0000-0000-0000-000000000001';

    private function task(string $mid = self::MID): ProjectsTask
    {
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');

        return $t->newEntity([
            'project_id' => self::PID,
            'milestone_id' => $mid,
            'user_id' => USER_ADMIN,
            'title' => 'Test',
        ]);
    }

    public function testNewWorkhourFromIndex(): void
    {
        $this->session(['Auth' => $this->getTableLocator()->get('Users')->get(USER_ADMIN)]);
        $this->get('/projects/projects-workhours/edit?redirect=/projects/projects-workhours/index');
        $this->assertSame(200, $this->_response->getStatusCode(), $this->_response->getHeaderLine('Location'));
    }

    public function testStopWithoutOpenInterval(): void
    {
        $this->configRequest(['environment' => ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'pass']]);
        $this->post('/projects/projects-workhours/import', ['data' => [
            ['mode' => 'stop', 'project_id' => self::PID, 'datetime' => '2018-02-27 11:33:56'],
        ]]);
        $workhours = $this->getTableLocator()->get('Projects.ProjectsWorkhours');
        $this->assertResponseOk();
        $this->assertResponseContains('no_open_interval');
        $this->assertSame(14400, $workhours->getTotalDuration(self::PID));
    }

    public function testMilestoneDeletePreservesReference(): void
    {
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $m = $this->getTableLocator()->get('Projects.ProjectsMilestones');
        $task = $t->saveOrFail($this->task());
        $m->delete($m->get(self::MID));
        $this->assertFalse($t->exists(['id' => $task->id, 'milestone_id' => self::MID]) &&
            !$m->exists(['id' => self::MID]));
    }

    public function testMilestoneMatchesProject(): void
    {
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $this->assertFalse((bool)$t->save($this->task('aabbccdd-0000-0000-0000-000000000002')));
    }

    public function testStatusInvalid(): void
    {
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $task = $t->get($t->saveOrFail($this->task())->id);
        $task->status = ProjectsFuncs::STATUS_CLOSED;
        $task = $t->get($t->saveOrFail($task)->id);
        $task->status = ProjectsFuncs::STATUS_INVALID;
        $t->saveOrFail($task);
        $this->assertSame(ProjectsFuncs::STATUS_INVALID, $t->get($task->id)->status);
    }

    public function testMembershipUnique(): void
    {
        $t = $this->getTableLocator()->get('Projects.ProjectsUsers');
        $pair = ['project_id' => '4dd53305-9715-4be4-b169-20defe113d2b', 'user_id' => USER_COMMON];
        $this->assertFalse($t->save($t->newEntity($pair)));
        $this->assertSame(1, $t->find()->where($pair)->count());
    }

    public function testMemberMilestoneList(): void
    {
        $user = $this->getTableLocator()->get('Users')->get(USER_COMMON);
        $m = $this->getTableLocator()->get('Projects.ProjectsMilestones');
        $q = (new ProjectsMilestonesTablePolicy())->scopeIndex($user, $m->find());
        $this->assertSame(1, $q->where(['project_id' => '4dd53305-9715-4be4-b169-20defe113d2b'])->count());
    }

    public function testWorkhourCountMatchesList(): void
    {
        $user = $this->getTableLocator()->get('Users')->get(USER_COMMON);
        $t = $this->getTableLocator()->get('Projects.ProjectsWorkhours');
        $q = (new ProjectsWorkhoursTablePolicy())->scopeIndex($user, $t->find());
        $counts = $t->find('workhoursCount', $user, new ProjectsWorkhoursFilter(''))->firstOrFail();
        $this->assertSame($q->count(), $counts->open + $counts->closed);
    }

    public function testProjectDeletePreservesReference(): void
    {
        $p = $this->getTableLocator()->get('Projects.Projects');
        $m = $this->getTableLocator()->get('Projects.ProjectsMilestones');
        $id = '4dd53305-9715-4be4-b169-20defe113d2b';
        $p->delete($p->get($id));
        $this->assertFalse($m->exists(['project_id' => $id]) && !$p->exists(['id' => $id]));
    }

    public function testMilestoneSelection(): void
    {
        $this->session(['Auth' => $this->getTableLocator()->get('Users')->get(USER_ADMIN)]);
        $m = $this->getTableLocator()->get('Projects.ProjectsMilestones');
        $milestone = $m->saveOrFail($m->newEntity(['project_id' => self::PID, 'title' => 'Zadnji']));
        $this->get('/projects/projects-tasks/edit?project=' . self::PID . '&milestone=' . $milestone->id);
        $this->assertSame(200, $this->_response->getStatusCode());
        $this->assertSame($milestone->id, $this->viewVariable('projectsTask')->milestone_id);
    }

    public function testAssignee(): void
    {
        $user = $this->getTableLocator()->get('Users')->get(USER_ADMIN);
        $user->setAuthorization(new AuthorizationService(new OrmResolver()));
        $name = 'Projects.create_task';
        $args = [
            'project_id' => '4dd53305-9715-4be4-b169-20defe113d2b',
            'milestone_id' => 'aabbccdd-0000-0000-0000-000000000002',
            'title' => 'Test',
            'user_id' => USER_COMMON,
        ];
        $e = new Event('App.AIAssistant.executeTool', null, [$name, $args, $user]);
        (new ProjectsAIToolsEvents())->aiAssistantExecuteTool($e, $name, $args);
        $this->assertArrayHasKey('id', $e->getResult(), json_encode($e->getResult()));
        $task = $this->getTableLocator()->get('Projects.ProjectsTasks')->get($e->getResult()['id']);
        $this->assertSame([USER_ADMIN, USER_COMMON], [$task->user_id, $task->assigned_user_id]);
        $name = 'Projects.get_project_tasks';
        $query = ['project_id' => $task->project_id, 'user_id' => USER_COMMON];
        $event = new Event('App.AIAssistant.executeTool', null, [$name, $query, $user]);
        (new ProjectsAIToolsEvents())->aiAssistantExecuteTool($event, $name, $query);
        $this->assertSame($task->id, $event->getResult()[0]->id);
        $name = 'Projects.update_task';
        $update = ['id' => $task->id, 'user_id' => USER_ADMIN];
        $event = new Event('App.AIAssistant.executeTool', null, [$name, $update, $user]);
        (new ProjectsAIToolsEvents())->aiAssistantExecuteTool($event, $name, $update);
        $this->assertSame(USER_ADMIN, $event->getResult()['assigned_user_id']);
        $this->assertSame(USER_ADMIN, $event->getResult()['user_id']);
    }

    public function testProjectListRespectsDifferentQueries(): void
    {
        $t = $this->getTableLocator()->get('Projects.Projects');
        $policy = new ProjectsTablePolicy();
        $users = $this->getTableLocator()->get('Users');
        $member = $users->get(USER_COMMON);
        $admin = $users->get(USER_ADMIN);
        $config = Cache::getConfig('default');
        Cache::drop('default');
        Cache::setConfig('default', ['className' => 'Array']);
        try {
            $this->assertCount(1, $t->findForOwner(COMPANY_FIRST, $policy->scopeIndex($member, $t->find())));
            $this->assertCount(2, $t->findForOwner(COMPANY_FIRST, $policy->scopeIndex($admin, $t->find())));
        } finally {
            Cache::drop('default');
            Cache::setConfig('default', $config);
        }
    }

    private function login(string $id = USER_ADMIN): void
    {
        $this->session(['Auth' => $this->getTableLocator()->get('Users')->get($id)]);
        $this->enableSecurityToken();
        $this->enableCsrfToken();
    }

    public function testGetNeverMutatesRecords(): void
    {
        $this->login();
        foreach (
            [
            'projects/delete/' . self::PID,
            'projects/deleteUser/' . self::PID . '/' . USER_COMMON,
            'projects-milestones/close/' . self::MID,
            'projects-milestones/reopen/' . self::MID,
            'projects-milestones/delete/' . self::MID,
            'projects-tasks/delete/' . self::MID,
            'projects-tasks-comments/delete/' . self::MID,
            'projects-logs/delete/' . self::MID,
            'projects-statuses/delete/' . self::MID,
            'projects-workhours/delete/a1895b24-5809-40cb-9670-302a37aa35bf',
            ] as $route
        ) {
            $this->get('/projects/' . $route);
            $this->assertResponseCode(405);
        }
    }

    public function testTimerReplayAndOrder(): void
    {
        $t = $this->getTableLocator()->get('Projects.ProjectsWorkhours');
        $start = new DateTime('2026-03-01 09:00:00');
        $end = $start->addHours(1);
        $this->assertSame('saved', $t->recordTimer(USER_ADMIN, self::PID, 'start', $start));
        $this->assertSame('invalid_order', $t->recordTimer(USER_ADMIN, self::PID, 'stop', $start->subMinutes(1)));
        $this->assertSame('duplicate_start', $t->recordTimer(USER_ADMIN, self::PID, 'start', $start));
        $this->assertSame('saved', $t->recordTimer(USER_ADMIN, self::PID, 'stop', $end));
        $this->assertSame('duplicate_start', $t->recordTimer(USER_ADMIN, self::PID, 'start', $start));
        $this->assertSame('no_open_interval', $t->recordTimer(USER_ADMIN, self::PID, 'stop', $end->addHours(1)));
        $this->assertSame(18000, $t->getTotalDuration(self::PID));
    }

    public function testWorkhourSubmissionAndApproval(): void
    {
        $this->login(USER_COMMON);
        $project = '4dd53305-9715-4be4-b169-20defe113d2b';
        $this->post('/projects/projects-workhours/edit', [
            'user_id' => USER_COMMON, 'project_id' => $project,
            'duration' => 3600, 'started' => '2026-03-01 08:00:00', 'descript' => 'Review plan',
        ]);
        $this->assertRedirect();
        $t = $this->getTableLocator()->get('Projects.ProjectsWorkhours');
        $hour = $t->find()->where(['project_id' => $project])->firstOrFail();
        $this->get('/projects/projects-workhours/index?q=Review%20sort%3Acreated');
        $this->assertResponseOk();
        $this->assertResponseContains('Review plan');
        $this->assertResponseNotContains('value="approve"');
        $data = ['ids' => [$hour->id], 'action' => 'approve'];
        $this->post('/projects/projects-workhours/bulk', $data);
        $this->assertResponseCode(403);
        $this->assertNull($t->get($hour->id)->dat_confirmed);
        $this->login();
        $this->post('/projects/projects-workhours/bulk', $data);
        $this->assertRedirect();
        $this->assertNotNull($t->get($hour->id)->dat_confirmed);
    }

    public function testWorkhourAdminScopeIncludesOnlyThisCompany(): void
    {
        $this->login();
        $this->getTableLocator()->get('Projects.Projects')->updateAll(
            ['owner_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'],
            ['id' => self::PID],
        );
        $this->get('/projects/projects-workhours/index');
        $this->assertResponseOk();
        $this->assertCount(0, $this->viewVariable('projectsWorkhours'));
        $this->assertEquals(0, $this->viewVariable('workhourCount')['open']);
    }

    public function testMilestoneBulkDeleteRollsBackOnUsedMilestone(): void
    {
        $this->login();
        $tasks = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $tasks->saveOrFail($this->task());
        $m = $this->getTableLocator()->get('Projects.ProjectsMilestones');
        $empty = $m->newEntity(['project_id' => self::PID, 'title' => 'Earlier']);
        $empty->id = '00000000-0000-4000-8000-000000000003';
        $m->saveOrFail($empty);
        $this->post('/projects/projects-milestones/bulk', ['action' => 'delete', 'ids' => [$empty->id, self::MID]]);
        $this->assertRedirect();
        $this->assertTrue($m->exists(['id' => $empty->id]));
        $this->assertTrue($m->exists(['id' => self::MID]));
        $this->post('/projects/projects-milestones/bulk', ['action' => 'delete', 'ids' => [$empty->id]]);
        $this->assertRedirect();
        $this->assertFalse($m->exists(['id' => $empty->id]));
    }

    public function testTaskNumberingAndHistory(): void
    {
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $m = $this->getTableLocator()->get('Projects.ProjectsMilestones');
        $new = $m->saveOrFail($m->newEntity(['project_id' => self::PID, 'title' => 'Sprint 2']));
        $task = $t->saveOrFail($this->task());
        $second = $t->saveOrFail($this->task());
        $this->assertSame([1, 2], [$task->no, $second->no]);
        $task->milestone_id = $new->id;
        $t->saveOrFail($task, ['auditUserId' => USER_ADMIN]);
        $log = $t->Comments->find()->where(['task_id' => $task->id])->firstOrFail();
        $change = json_decode($log->descript, true, flags: JSON_THROW_ON_ERROR)['milestone_id'];
        $this->assertSame('Backlog', $change['old_title']);
        $this->assertSame('Sprint 2', $change['new_title']);
        $this->login();
        $this->get('/projects/projects-tasks/view/' . $task->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Backlog');
        $this->post('/projects/projects-tasks/bulk', ['action' => 'close', 'ids' => [$task->id, $second->id]]);
        $this->assertRedirect();
        $this->assertSame(2, $t->find()->where(['closed IS NOT' => null])->count());
    }

    public function testTaskSearchAndCommentOrder(): void
    {
        $this->login();
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $task = $t->saveOrFail($this->task());
        $second = $this->task();
        $second->title = 'Drawing';
        $second->descript = 'Test case';
        $t->saveOrFail($second);
        $other = $this->task();
        $other->title = 'Excluded';
        $t->saveOrFail($other);
        $t->Comments->saveOrFail($t->Comments->newEntity([
            'task_id' => $task->id, 'kind' => 1, 'user_id' => USER_ADMIN, 'descript' => 'Check',
        ]));
        $url = '/projects/projects-tasks/index/' . self::PID;
        foreach (['comments-desc' => [$task->id, $second->id], 'comments' => [$second->id, $task->id]] as $sort => $ids) {
            $this->get($url . '?q=Test%20sort%3A' . $sort);
            $this->assertResponseOk();
            $rows = $this->viewVariable('projectsTasks')->items()->extract('id')->toList();
            $this->assertSame($ids, $rows);
            $this->assertSame(2, $this->viewVariable('tasksCount')['open']);
        }
        $filter = new ProjectsTasksFilter('Test case sort:created-desc');
        $this->assertSame('sort:created Test case', $filter->buildQuery('sort', 'created'));
    }

    public function testAuditFailureRollsBackChange(): void
    {
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $task = $t->saveOrFail($this->task());
        $task->title = 'New';
        try {
            $t->save($task, ['auditUserId' => 'not-a-user']);
            $this->fail('A failed audit must abort the change.');
        } catch (PersistenceFailedException) {
            $this->assertSame('Test', $t->get($task->id)->title);
        }
    }

    public function testMilestonePostActionsAndRenderedForms(): void
    {
        $this->login();
        $m = $this->getTableLocator()->get('Projects.ProjectsMilestones');
        $this->get('/projects/projects/view/' . self::PID . '?tab=milestones');
        $this->assertResponseOk();
        $this->assertResponseContains('projects-milestones/close/' . self::MID);
        $this->post('/projects/projects-milestones/close/' . self::MID);
        $this->assertRedirect();
        $this->assertNotNull($m->get(self::MID)->date_complete);
        $this->post('/projects/projects-milestones/reopen/' . self::MID);
        $this->assertRedirect();
        $this->assertNull($m->get(self::MID)->date_complete);
    }

    public function testAddAndDeleteTaskComment(): void
    {
        $this->login();
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $task = $t->saveOrFail($this->task());
        $this->post('/projects/projects-tasks-comments/edit', [
            'task_id' => $task->id,
            'user_id' => USER_ADMIN,
            'kind' => 1,
            'descript' => 'First comment',
        ]);
        $this->assertRedirect();
        $comment = $t->Comments->find()->where(['task_id' => $task->id])->firstOrFail();
        $this->get('/projects/projects-tasks/view/' . $task->id);
        $this->assertResponseOk();
        $this->assertResponseContains('projects-tasks-comments/delete/' . $comment->id);
        $this->post('/projects/projects-tasks-comments/delete/' . $comment->id);
        $this->assertRedirect();
        $this->assertFalse($t->Comments->exists(['id' => $comment->id]));
    }

    public function testSubmittedTaskUsesOriginalOwnerAndProject(): void
    {
        $this->login();
        $this->post('/projects/projects-tasks/edit?project=' . self::PID, [
            'title' => 'New task',
            'project_id' => '4dd53305-9715-4be4-b169-20defe113d2b',
            'user_id' => USER_COMMON,
            'milestone_id' => self::MID,
            'no' => 555,
            'status' => '1',
        ]);
        $this->assertRedirect();
        $task = $this->getTableLocator()->get('Projects.ProjectsTasks')->find()->firstOrFail();
        $this->assertSame([self::PID, USER_ADMIN, 1], [$task->project_id, $task->user_id, $task->no]);
    }

    public function testMembershipAddIsIdempotent(): void
    {
        $this->login();
        $id = '4dd53305-9715-4be4-b169-20defe113d2b';
        $pair = ['project_id' => $id, 'user_id' => USER_COMMON];
        $this->post('/projects/projects/user/' . $id, $pair);
        $this->assertRedirect();
        $table = $this->getTableLocator()->get('Projects.ProjectsUsers');
        $this->assertSame(1, $table->find()->where($pair)->count());
        $this->post('/projects/projects/deleteUser/' . $id . '/' . USER_COMMON);
        $this->assertRedirect();
        $this->assertFalse($table->hasAccess($id, USER_COMMON));
    }

    public function testBulkRejectsIncompleteSelection(): void
    {
        $this->login();
        $t = $this->getTableLocator()->get('Projects.ProjectsTasks');
        $task = $t->saveOrFail($this->task());
        $this->post('/projects/projects-tasks/bulk', ['action' => 'delete', 'ids' => [$task->id, self::MID]]);
        $this->assertRedirect();
        $this->assertTrue($t->exists(['id' => $task->id]));
    }

    public function testWorkhourSearchAndSort(): void
    {
        $this->login();
        $t = $this->getTableLocator()->get('Projects.ProjectsWorkhours');
        foreach (['2022-01-01', '2022-01-02'] as $date) {
            $hour = $t->newEntity([
                'project_id' => self::PID, 'user_id' => USER_ADMIN, 'started' => $date . ' 08:00:00',
                'descript' => 'Drawing ' . $date, 'duration' => 60,
            ]);
            $hour->created = new DateTime($date);
            $t->saveOrFail($hour);
        }
        foreach (['created' => 'Drawing 2022-01-01', 'created-desc' => 'Drawing 2022-01-02'] as $sort => $first) {
            $this->get('/projects/projects-workhours/index?q=Drawing%20sort%3A' . $sort);
            $this->assertResponseOk();
            $rows = $this->viewVariable('projectsWorkhours')->items()->toList();
            $this->assertCount(2, $rows);
            $this->assertSame($first, $rows[0]->descript);
            $this->assertSame(2, $this->viewVariable('workhourCount')['open']);
        }
    }
}
