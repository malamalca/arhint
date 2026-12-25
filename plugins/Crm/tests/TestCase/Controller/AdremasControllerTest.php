<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Crm\Controller\AdremasController Test Case
 */
class AdremasControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    public array $fixtures = [
        'plugin.Crm.ContactsSearchIndex',
        'Adremas' => 'plugin.Crm.Adremas',
        'AdremasContacts' => 'plugin.Crm.AdremasContacts',
        'Users' => 'app.Users',
        'plugin.Crm.AdremaDeliveries',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsEmails',
        'plugin.Crm.ContactsAddresses',
        'app.Attachments',
        'DocumentsCounters' => 'plugin.Documents.DocumentsCounters',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->configRequest([
            'environment' => [
                'SERVER_NAME' => 'localhost',
            ],
        ]);
    }

    protected function login($userId)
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
        $this->get('/crm/adremas');
        $this->assertRedirect(); // unauthenticated → login

        $this->login(USER_ADMIN);

        $this->get('/crm/adremas');
        $this->assertResponseOk();
    }

    /**
     * Test add method
     *
     * @return void
     */
    public function testAdd()
    {
        $data = [
            'owner_id' => COMPANY_FIRST,
            'title' => 'Test Add Adrema',
        ];

        $this->post('/crm/adremas/edit', $data);
        $this->assertResponseError();

        $this->login(USER_ADMIN);

        $this->get('/crm/adremas/edit');
        $this->assertResponseOk();

        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post(['plugin' => 'Crm', 'controller' => 'Adremas', 'action' => 'edit'], $data);
        $this->assertRedirectContains('/crm/adremas/adrema-fields/');
    }

    /**
     * Test edit method
     *
     * @return void
     */
    public function testEdit()
    {
        $data = [
            'id' => '49a90cfe-fda4-49ca-b7ec-ca5534465431',
            'owner_id' => COMPANY_FIRST,
            'title' => 'Test Edit Adrema',
        ];

        $this->post('/crm/adremas/edit/49a90cfe-fda4-49ca-b7ec-ca5534465431', $data);
        $this->assertResponseError();

        $this->login(USER_ADMIN);

        $this->get('/crm/adremas/edit/49a90cfe-fda4-49ca-b7ec-ca5534465431');
        $this->assertResponseOk();

        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post(['plugin' => 'Crm', 'controller' => 'Adremas', 'action' => 'edit', '49a90cfe-fda4-49ca-b7ec-ca5534465431'], $data);
        $this->assertRedirectContains('/crm/adremas/adrema-fields/');
    }

    /**
     * Test adremaFields method
     *
     * @return void
     */
    public function testAdremaFields()
    {
        $this->get('/crm/adremas/adrema-fields/49a90cfe-fda4-49ca-b7ec-ca5534465431');
        $this->assertRedirect(); // unauthenticated → login

        $this->login(USER_ADMIN);

        $this->get('/crm/adremas/adrema-fields/49a90cfe-fda4-49ca-b7ec-ca5534465431');
        $this->assertResponseOk();

        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $data = ['title' => 'Updated Title'];
        $this->post(
            ['plugin' => 'Crm', 'controller' => 'Adremas', 'action' => 'adremaFields', '49a90cfe-fda4-49ca-b7ec-ca5534465431'],
            $data,
        );
        $this->assertRedirectContains('/crm/adremas/view/');
    }

    /**
     * Test view method
     *
     * @return void
     */
    public function testView()
    {
        $this->get('/crm/adremas/view/49a90cfe-fda4-49ca-b7ec-ca5534465431');
        $this->assertRedirect(); // to login

        $this->login(USER_ADMIN);

        $this->get('/crm/adremas/view/49a90cfe-fda4-49ca-b7ec-ca5534465431');
        $this->assertNoRedirect();

        $this->get('/crm/adremas/view/');
        $this->assertNoRedirect();

        $this->disableErrorHandlerMiddleware();
        $this->expectException(RecordNotFoundException::class);
        $this->get('/crm/adremas/view/49a90cfe-fda4-49ca-b7ec-nonexistant');
    }

    public function testForeignRecipientHiddenAndCopyDenied(): void
    {
        $id = '49a90cfe-fda4-49ca-b7ec-ca5534465431';
        $locator = TableRegistry::getTableLocator();
        $adremas = $locator->get('Crm.Adremas');
        $adremas->getConnection()->insertQuery('adremas_contacts', [
            'id' => 'bad', 'adrema_id' => $id, 'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43',
        ])->execute();
        $this->login(USER_ADMIN);
        $this->get('/crm/adremas/view/' . $id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Client d.o.o.');
        $foreign = $adremas->newEntity(['title' => 'Other', 'owner_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a44']);
        $adremas->saveOrFail($foreign);
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post('/crm/adremas/edit?adrema=' . $foreign->id, ['title' => 'Denied']);
        $this->assertResponseCode(403);
        $this->assertFalse($adremas->exists(['title' => 'Denied']));
    }

    public function testEmailPreviewAndSimulation(): void
    {
        $id = '49a90cfe-fda4-49ca-b7ec-ca5534465431';
        $locator = TableRegistry::getTableLocator();
        $locator->get('Crm.Adremas')->updateAll(['kind_type' => 'dopis'], ['id' => $id]);
        $rows = $locator->get('Crm.AdremasContacts');
        $rows->saveOrFail($rows->newEntity([
            'contact_id' => COMPANY_FIRST, 'adrema_id' => $id, 'contacts_email_id' => '1',
        ]));
        $this->login(USER_ADMIN);
        $url = '/crm/adremas/email/' . $id;
        $debug = Configure::read('debug');
        Configure::write('debug', true);
        try {
            $this->get($url);
            $this->assertResponseOk();
            $this->assertResponseContains('info@arhim.si');
            $this->assertSame([], $this->viewVariable('statuses'));
            $preview = $this->viewVariable('preview');
            $this->assertNotEmpty($preview);
            $this->enableCsrfToken();
            $this->enableSecurityToken();
            $this->enableRetainFlashMessages();
            $this->post($url, ['action' => 'send', 'preview' => $preview]);
            $this->assertRedirect($url);
            $this->assertFlashElement('flash/success');
            $this->assertSame(0, $locator->get('Crm.AdremaDeliveries')->find()->count());
        } finally {
            Configure::write('debug', $debug);
        }
    }

    /**
     * Test delete method
     *
     * @return void
     */
    public function testDelete()
    {
        $this->get('/crm/adremas/delete/49a90cfe-fda4-49ca-b7ec-ca5534465431');
        $this->assertRedirect(); // to login

        $this->login(USER_ADMIN);

        $this->get('/crm/adremas/delete/49a90cfe-fda4-49ca-b7ec-ca5534465431');
        $this->assertResponseCode(405);
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post('/crm/adremas/delete/49a90cfe-fda4-49ca-b7ec-ca5534465431', []);
        $this->assertRedirect('/crm/adremas'); // no trailing slash = no trailing adrema id!!!
    }

    public function testLabelTemplateSurvivesEdit(): void
    {
        $this->login(USER_ADMIN);
        $id = '49a90cfe-fda4-49ca-b7ec-ca5534465431';
        $table = TableRegistry::getTableLocator()->get('Crm.Adremas');
        foreach (array_keys(Configure::read('Crm.labelTemplates')) as $type) {
            $table->updateAll(['kind' => 'labels', 'kind_type' => $type], ['id' => $id]);
            $this->get('/crm/adremas/edit/' . $id);
            $this->assertResponseOk();
            $this->assertResponseRegExp('/<option(?=[^>]*value="' . $type . '")(?=[^>]*selected)[^>]*>/');
            $this->enableCsrfToken();
            $this->enableSecurityToken();
            $this->post('/crm/adremas/edit/' . $id, [
                'title' => 'Updated', 'kind' => 'labels', 'kind_type' => 'dopis',
            ]);
            $this->assertRedirectContains('/crm/adremas/adrema-fields/');
            $this->assertSame($type, $table->get($id)->kind_type);
        }
    }
}
