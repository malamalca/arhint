<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\AppPluginsEnum;
use App\Service\UserAccess;
use App\Service\UserProperties;
use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * App\Controller\UsersController Test Case
 */
class UsersControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    protected array $fixtures = [
        'app.Users',
        'plugin.Projects.Projects',
        'plugin.Projects.ProjectsUsers',
        'plugin.Documents.DocumentsCounters',
    ];

    /**
     * Loggs in specified user
     *
     * @param string $userId User id
     * @return void
     */
    private function login($userId)
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);
        $this->session(['Auth' => $user]);
    }

    /**
     * Checks if password matches users stored pass
     *
     * @param string $userId User id
     * @param string $password Password to match
     * @return bool
     */
    private function checkPassword($userId, $password)
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);

        return (new DefaultPasswordHasher())->check($password, $user->passwd);
    }

    /**
     * Test login method
     *
     * @return void
     * @uses \App\Controller\UsersController::login()
     */
    public function testLogin(): void
    {
        $this->get('/users/login');
        $this->assertResponseOk();

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/users/login', ['username' => 'admin', 'passwd' => 'pass']);
        $this->assertRedirect('/');
        $this->assertSessionHasKey('Auth');

        $this->login(USER_ADMIN);
        $this->get('/users/login');
        $this->assertRedirect();
    }

    /**
     * Test login returns to the page that asked for it before the user's own start page.
     *
     * @return void
     * @uses \App\Controller\UsersController::login()
     */
    public function testLoginRedirectQueryBeatsUserStartPage(): void
    {
        $Users = $this->getTableLocator()->get('Users');
        $Users->updateAll(['login_redirect' => '/projects'], ['id' => USER_ADMIN]);
        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $target = '/oauth/authorize?response_type=code&client_id=abc&state=s';
        $this->post('/users/login?redirect=' . urlencode($target), ['username' => 'admin', 'passwd' => 'pass']);
        $this->assertRedirect($target);

        // Without a page that asked for the login, the user's start page is used.
        $this->_session = [];
        $this->post('/users/login', ['username' => 'admin', 'passwd' => 'pass']);
        $this->assertRedirect('/projects');

        // An address on another host is not followed.
        $this->_session = [];
        $Users->updateAll(['login_redirect' => null], ['id' => USER_ADMIN]);
        $this->post('/users/login?redirect=' . urlencode('https://evil.example/x'), [
            'username' => 'admin',
            'passwd' => 'pass',
        ]);
        $this->assertRedirect('/');
    }

    /**
     * Test logout method
     *
     * @return void
     * @uses \App\Controller\UsersController::logout()
     */
    public function testLogout(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/users/logout');
        $this->assertRedirect(Router::url('/', true));
    }

    /**
     * Test reset method
     *
     * @return void
     * @uses \App\Controller\UsersController::reset()
     */
    public function testReset(): void
    {
        $this->get('/users/reset');
        $this->assertResponseOk();

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();

        $model = $this->getMockForModel('Users', ['sendResetEmail']);
        $model->expects($this->once())
        ->method('sendResetEmail')
        ->willReturn(true);

        $this->post('/users/reset', ['email' => 'admin@arhim.si']);
        $this->assertResponseOk();
        $this->assertFlashElement('flash/success');

        $this->post('/users/reset', ['email' => 'notexistant@arhim.si']);
        $this->assertResponseOk();
        $this->assertFlashElement('flash/error');

        $user = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $this->assertNotEmpty($user->reset_key);
    }

    /**
     * Test changePassword method
     *
     * @return void
     * @uses \App\Controller\UsersController::changePassword()
     */
    public function testChangePassword(): void
    {
        $this->get('/users/change-password');
        $this->assertResponseError();

        $this->get('/users/change-password/invalidkey');
        $this->assertResponseError();

        $user = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $user->reset_key = uniqid();
        TableRegistry::getTableLocator()->get('Users')->save($user);

        $this->get('/users/change-password/' . $user->reset_key);
        $this->assertResponseOk();

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();

        $this->post(
            '/users/change-password/' . $user->reset_key,
            ['passwd' => 'newpass', 'repeat_passwd' => 'newpass'],
        );
        $this->assertRedirect();

        TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $this->assertTrue($this->checkPassword(USER_ADMIN, 'newpass'));
    }

    /**
     * Test index method
     *
     * @return void
     * @uses \App\Controller\UsersController::index()
     */
    public function testIndex(): void
    {
        $this->get('/users/index');
        $this->assertRedirect();

        $this->login(USER_ADMIN);

        $this->get('/users/index');
        $this->assertResponseOk();
    }

    public function testIndexDefaultsToActiveUsers(): void
    {
        $this->login(USER_ADMIN);
        $this->getTableLocator()->get('Users')->updateAll(['active' => false], ['id' => USER_COMMON]);

        $this->get('/users');
        $this->assertResponseOk();
        $this->assertResponseContains('admin@arhim.si');
        $this->assertResponseNotContains('user@arhim.si');
        $this->assertResponseContains('active=all');

        $this->get('/users?active=all');
        $this->assertResponseContains('admin@arhim.si');
        $this->assertResponseContains('user@arhim.si');

        $this->get('/users?active=0');
        $this->assertResponseNotContains('admin@arhim.si');
        $this->assertResponseContains('user@arhim.si');

        $this->get('/users?active=1');
        $this->assertResponseContains('admin@arhim.si');
        $this->assertResponseNotContains('user@arhim.si');
    }

    /**
     * Test view method
     *
     * @return void
     * @uses \App\Controller\UsersController::view()
     */
    public function testView(): void
    {
        $this->get('/users/view');
        $this->assertRedirect();

        $this->login(USER_ADMIN);

        $this->get('/users/view/nonexistant');
        $this->assertResponseError();

        $this->get('/users/view/' . USER_ADMIN);
        $this->assertResponseOk();
    }

    /**
     * Test loginAs method
     *
     * @return void
     * @uses \App\Controller\UsersController::loginAs()
     */
    public function testLoginAs(): void
    {
        $this->get('/users/logion-as');
        $this->assertRedirect();
    }

    /**
     * Test edit method
     *
     * @return void
     * @uses \App\Controller\UsersController::edit()
     */
    public function testEdit(): void
    {
        $this->get('/users/edit');
        $this->assertRedirect();

        $this->login(USER_ADMIN);

        $this->get('/users/edit/nonexistant');
        $this->assertResponseError();

        $this->get('/users/edit/' . USER_ADMIN);
        $this->assertResponseOk();

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();

        $data = [
            'id' => '048acacf-d87c-4088-a3a7-4bab30f6a040',
            'company_id' => COMPANY_FIRST,
            'name' => 'Edited Name',
            'username' => 'admin',
            'email' => 'admin@arhim.si',
            'privileges' => 2,
            'active' => 1,
        ];
        $this->post('/users/edit/' . USER_ADMIN, $data);
        $this->assertRedirect('/users/view/' . USER_ADMIN);
        $this->assertTrue($this->checkPassword(USER_ADMIN, 'pass'));

        $data = [
            'id' => '048acacf-d87c-4088-a3a7-4bab30f6a040',
            'company_id' => COMPANY_FIRST,
            'name' => 'Edited Name',
            'username' => 'admin',
            'passwd' => 'newpass',
            'repeat_passwd' => 'newpass',
            'email' => 'admin@arhim.si',
            'privileges' => 2,
            'active' => 1,
        ];
        $this->post('/users/edit/' . USER_ADMIN, $data);
        $this->assertRedirect('/users/view/' . USER_ADMIN);

        TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $this->assertTrue($this->checkPassword(USER_ADMIN, 'newpass'));
    }

    public function testAdminModuleAndPropertyEditor(): void
    {
        $this->login(USER_ADMIN);
        $users = TableRegistry::getTableLocator()->get('Users');
        $json = '{"imap":{"password":"private-test","url":"mail"},"extra":[true,2,{}]}';
        $users->updateAll(['properties' => $json], ['id' => USER_COMMON]);
        $url = '/users/edit/' . USER_COMMON;
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseNotContains('private-test');
        $this->assertResponseNotContains('First Project Title');
        $this->assertResponseContains('modules[]');
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $editor = json_decode(UserProperties::forEditor($json));
        $editor->extra[] = false;
        $this->post($url, ['modules' => ['Calendar'], 'properties' => json_encode($editor), 'company_id' => 'other']);
        $this->assertRedirect('/users/view/' . USER_COMMON);
        $user = $users->get(USER_COMMON);
        $this->assertSame(COMPANY_FIRST, $user->company_id);
        $this->assertTrue($user->hasAccess(AppPluginsEnum::Calendar));
        $this->assertFalse($user->hasAccess(AppPluginsEnum::Projects));
        $this->assertSame(65504, $user->access & ~31);
        $this->assertSame('private-test', $user->getProperty('imap')->password);
        $this->assertSame('[true,2,{},false]', json_encode($user->getProperty('extra')));
        $this->post($url, ['modules' => '', 'properties' => '{broken']);
        $this->assertNoRedirect();
        $this->assertSame($user->access, $users->get(USER_COMMON)->access);
        $this->post($url, ['modules' => '', 'properties' => '[]']);
        $this->assertNoRedirect();
        $this->post($url, ['modules' => '']);
        $this->assertRedirect();
        $this->assertSame([], UserAccess::enabled($users->get(USER_COMMON)));
    }

    public function testCreateAccountAndRejectInvalidRoles(): void
    {
        $this->login(USER_ADMIN);
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $data = [
            'name' => 'New Reader', 'username' => 'reader', 'email' => 'reader@example.test',
            'active' => '1', 'email_hourly' => '1', 'passwd' => 'sample-pass', 'repeat_passwd' => 'sample-pass',
            'privileges' => '15', 'modules' => ['Documents'], 'properties' => '{}',
        ];
        $this->post('/users/edit', ['privileges' => '2'] + $data);
        $this->assertNoRedirect();
        $this->post('/users/edit', ['repeat_passwd' => 'wrong'] + $data);
        $this->assertNoRedirect();
        $this->post('/users/edit', $data);
        $this->assertRedirect();
        $user = TableRegistry::getTableLocator()->get('Users')->find()->where(['username' => 'reader'])->firstOrFail();
        $this->assertSame(COMPANY_FIRST, $user->company_id);
        $this->assertTrue($user->email_hourly);
        $this->assertSame(['Documents'], array_keys(UserAccess::enabled($user)));
        $this->assertTrue($this->checkPassword($user->id, 'sample-pass'));
    }

    public function testProjectPickerAndCdeAssignment(): void
    {
        $this->login(USER_ADMIN);
        $users = TableRegistry::getTableLocator()->get('Users');
        $users->updateAll(['access' => 0], ['id' => USER_COMMON]);
        $base = '/users/assignment/' . USER_COMMON . '/project';
        $project = '4dd53305-9715-4be4-b169-20defe113d2a';
        $this->get('/users/view/' . USER_COMMON);
        $this->assertResponseOk();
        $this->assertResponseContains('Second Project Title');
        $this->assertResponseNotContains('First Project Title');
        $this->get($base . '?q=2022');
        $this->assertResponseOk();
        $this->assertSame([$project], array_column(json_decode((string)$this->_response->getBody(), true), 'id'));
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get($base . '/' . $project);
        $this->assertResponseOk();
        $this->assertResponseContains('cde_stages[]');
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post($base . '/' . $project, ['cde_role' => 'viewer', 'cde_stages' => ['PZI']]);
        $this->assertRedirect();
        $this->assertTrue($users->get(USER_COMMON)->hasAccess(AppPluginsEnum::Projects));
        $this->get('/users/view/' . USER_COMMON);
        $this->assertResponseContains('PZI');
        $members = TableRegistry::getTableLocator()->get('Projects.ProjectsUsers');
        $filter = ['project_id' => $project, 'user_id' => USER_COMMON];
        $this->post($base . '/' . $project, ['cde_role' => 'contributor', 'cde_stages' => ['PID']]);
        $this->assertNoRedirect();
        $this->assertSame('viewer', $members->find()->where($filter)->firstOrFail()->cde_role);
        $this->post($base . '/' . $project, ['cde_role' => 'reviewer', 'cde_stages' => ['PID']]);
        $this->assertRedirect();
        $this->assertSame('reviewer', $members->find()->where($filter)->firstOrFail()->cde_role);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post($base . '/' . $project, ['cde_role' => '', 'cde_stages' => '']);
        $this->assertResponseOk();
        $this->assertResponseContains('"saved":true');
        $this->assertEmpty($members->find()->where($filter)->firstOrFail()->cde_role);
        $this->post('/users/revoke/' . USER_COMMON . '/project/' . $project);
        $this->assertRedirect();
        $this->assertFalse($members->exists($filter));
        $this->assertTrue($members->exists(['user_id' => USER_COMMON]));

        TableRegistry::getTableLocator()->get('Projects.Projects')->updateAll(
            ['owner_id' => '7d5c7465-9487-4203-ae67-ddb191c42816'],
            ['id' => $project],
        );
        $this->get($base . '?q=First');
        $this->assertResponseNotContains($project);
        $this->post($base . '/' . $project, ['cde_role' => '']);
        $this->assertResponseError();
        $this->assertFalse($members->exists($filter));
    }

    public function testCounterPickerIsScopedToCompany(): void
    {
        $this->login(USER_ADMIN);
        $base = '/users/assignment/' . USER_COMMON . '/counter';
        $counter = '1d53bc5b-de2d-4e85-b13b-81b39a97fc88';
        $foreign = '1d53bc5b-de2d-4e85-b13b-81b39a97fc89';
        $this->get($base . '?q=Invoices');
        $this->assertResponseContains($counter);
        $this->assertResponseNotContains($foreign);
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post($base . '/' . $foreign);
        $this->assertResponseError();
        $this->post($base . '/' . $counter);
        $this->assertRedirect();
        $this->get('/users/view/' . USER_COMMON);
        $this->assertResponseContains('Received Invoices 2015');
        $this->post('/users/revoke/' . USER_COMMON . '/counter/' . $counter);
        $this->assertRedirect();
        $this->get($base . '?q=Received');
        $this->assertResponseContains($counter);
    }

    public function testOrdinaryUserCannotManageAccess(): void
    {
        $this->login(USER_COMMON);
        $this->get('/users/view/' . USER_COMMON);
        $this->assertResponseNotContains('user-access');
        $this->get('/users/assignment/' . USER_COMMON . '/project');
        $this->assertNotSame(200, $this->_response->getStatusCode());
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post('/users/properties', ['privileges' => 5, 'access' => 0]);
        $this->assertRedirect();
        $user = TableRegistry::getTableLocator()->get('Users')->get(USER_COMMON);
        $this->assertSame(10, $user->privileges);
        $this->assertSame(65535, $user->access);
    }

    /**
     * Test properties method
     *
     * @return void
     * @uses \App\Controller\UsersController::properties()
     */
    public function testProperties(): void
    {
        $this->get('/users/properties');
        $this->assertRedirect();

        $this->login(USER_COMMON);

        $this->get('/users/properties');
        $this->assertResponseOk();

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();

        $data = [
            'id' => USER_COMMON,
            'name' => 'Edited Name',
            'email' => 'user@arhim.si',
        ];
        $this->post('/users/properties', $data);
        $this->assertRedirect('/users/view/' . USER_COMMON);

        /** Change password but wrong old one */
        $data = [
            'id' => USER_COMMON,
            'name' => 'Edited Name',
            'email' => 'user@arhim.si',
            'old_passwd' => 'wrong',
            'passwd' => 'newpass',
            'repeat_passwd' => 'newpass',
        ];
        $this->post('/users/properties', $data);
        $this->assertNoRedirect();
        $this->assertFlashElement('flash/error');
        $this->assertTrue($this->checkPassword(USER_COMMON, 'password'));

        /** Change password successfully */
        $data = [
            'id' => USER_COMMON,
            'name' => 'Edited Name',
            'email' => 'user@arhim.si',
            'old_passwd' => 'password',
            'passwd' => 'newpass',
            'repeat_passwd' => 'newpass',
        ];
        $this->post('/users/properties', $data);

        $this->assertRedirect('/users/view/' . USER_COMMON);
        $this->assertFlashElement('flash/success');
        $this->assertTrue($this->checkPassword(USER_COMMON, 'newpass'));
    }

    /**
     * Test delete method
     *
     * @return void
     * @uses \App\Controller\UsersController::delete()
     */
    public function testDelete(): void
    {
        $this->get('/users/delete');
        $this->assertRedirect();

        $this->login(USER_ADMIN);

        $this->get('/users/delete/nonexistant');
        $this->assertResponseError();

        $this->get('/users/delete/' . USER_COMMON);
        $this->assertRedirect('/users');
    }

    /**
     * Test avatar method
     *
     * @return void
     * @uses \App\Controller\UsersController::avatar()
     */
    public function testAvatar(): void
    {
        $this->get('/users/avatar');
        $this->assertResponseOk();

        $this->login(USER_ADMIN);

        $this->get('/users/avatar');
        $this->assertResponseOk();

        $this->get('/users/avatar/' . USER_COMMON);
        $this->assertResponseOk();
        $this->assertContentType('image/png');
    }
}
