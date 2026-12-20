<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Controller;

use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Crm\Controller\ContactsController Test Case
 */
class ContactsControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    public array $fixtures = [
        'Users' => 'app.Users',
        'Contacts' => 'plugin.Crm.Contacts',
        'ContactsEmails' => 'plugin.Crm.ContactsEmails',
        'ContactsPhones' => 'plugin.Crm.ContactsPhones',
        'ContactsAddresses' => 'plugin.Crm.ContactsAddresses',
        'ContactsAccounts' => 'plugin.Crm.ContactsAccounts',
        'DocumentsCounters' => 'plugin.Documents.DocumentsCounters',
        'Invoices' => 'plugin.Documents.Invoices',
        'DocumentsClients' => 'plugin.Documents.DocumentsClients',
        'ContactsLogs' => 'plugin.Crm.ContactsLogs',
        'ContactsSearchIndex' => 'plugin.Crm.ContactsSearchIndex',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->configRequest([
            'environment' => [
                'SERVER_NAME' => 'localhost',
            ],
        ]);

        // production runs MySQL in strict mode
        ConnectionManager::get('test')->execute("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    }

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

        $this->get('/crm/Contacts/index');
        $this->assertResponseOk();

        $this->get('/crm/Contacts/index?search=arhim');
        $this->assertResponseOk();
    }

    /**
     * Test view method
     *
     * @return void
     */
    public function testView()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/crm/Contacts/view/' . COMPANY_FIRST);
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
            'id' => '',
            'owner_id' => COMPANY_FIRST,
            'kind' => 'T',
            'name' => 'Another',
            'surname' => 'User',
            'descript' => '',
            'company_id' => '',
            'job' => '',
            'primary_email' => [
                'id' => '',
                'contact_id' => '',
                'kind' => 'P',
                'email' => 'another.user@test.com',
            ],
        ];

        $this->post('/crm/Contacts/edit?kind=T', $data);
        $this->assertResponseError();

        $this->login(USER_ADMIN);

        $this->get('/crm/Contacts/edit?kind=T');
        $this->assertResponseOk();

        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post('/crm/Contacts/edit?kind=T', $data);
        $this->assertRedirectContains('/crm/contacts/view/');
    }

    /**
     * Test edit method
     *
     * @return void
     */
    public function testEdit()
    {
        $data = [
            'id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a45',
            'owner_id' => COMPANY_FIRST,
            'kind' => 'T',
            'name' => 'Renamed',
            'surname' => 'Contact',
            'descript' => '',
            'company_id' => '',
            'job' => '',
            'primary_email' => [
                'id' => '',
                'contact_id' => '',
                'kind' => '',
                'email' => '',
            ],
        ];

        $this->post('/crm/Contacts/edit/49a90cfe-fda4-49ca-b7ec-ca50783b5a45', $data);
        $this->assertResponseError();

        $this->login(USER_ADMIN);

        $this->get('/crm/Contacts/edit/49a90cfe-fda4-49ca-b7ec-ca50783b5a45');
        $this->assertResponseOk();

        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post('/crm/Contacts/edit/49a90cfe-fda4-49ca-b7ec-ca50783b5a45', $data);
        $this->assertRedirectContains('/crm/contacts/view/');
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

        $this->get('/crm/Contacts/delete/49a90cfe-fda4-49ca-b7ec-ca50783b5a45');
        $this->assertRedirectContains('/crm/contacts');
    }

    /**
     * Test autocomplete method
     *
     * @return void
     */
    public function testAutocomplete()
    {
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->login(USER_ADMIN);

        // Empty term → skips authorization, returns empty array
        $this->get('/crm/Contacts/autocomplete?term=');
        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $this->assertEquals('[]', (string)$this->_response->getBody());

        // Non-empty term → applies scope, filters contacts
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/crm/Contacts/autocomplete?term=Arhim');
        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $body = (string)$this->_response->getBody();
        $data = json_decode($body, true);
        $this->assertIsArray($data);
    }

    /**
     * Test autocompleteEmail method
     *
     * @return void
     */
    public function testAutocompleteEmail()
    {
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->login(USER_ADMIN);

        // Empty term → returns empty array
        $this->get('/crm/Contacts/autocomplete-email?term=');
        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $this->assertEquals('[]', (string)$this->_response->getBody());

        // Non-empty term → runs INNER JOIN query, returns JSON array
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/crm/Contacts/autocomplete-email?term=info');
        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $body = (string)$this->_response->getBody();
        $data = json_decode($body, true);
        $this->assertIsArray($data);
    }

    /**
     * Test setSyncable method
     *
     * @return void
     */
    public function testSetSyncable()
    {
        $id = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';

        $this->login(USER_ADMIN);

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/crm/Contacts/set-syncable/' . $id . '/1');
        $this->assertResponseOk();

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/crm/Contacts/set-syncable/' . $id . '/0');
        $this->assertResponseOk();
    }

    /**
     * Test merge method: step 1 and step 2 forms
     *
     * @return void
     */
    public function testMergeSteps()
    {
        $this->login(USER_ADMIN);
        $this->enableRetainFlashMessages();

        // step 1: two autocomplete fields
        $this->get('/crm/contacts/merge');
        $this->assertResponseOk();
        $this->assertResponseContains('merge-contact-a-title');
        $this->assertResponseContains('merge-contact-b-title');

        // step 1 prefilled from contact view
        $this->get('/crm/contacts/merge?kind=T&contact_a=49a90cfe-fda4-49ca-b7ec-ca50783b5a42');
        $this->assertResponseOk();
        $this->assertResponseContains('Nahtigal Miha');
        $this->assertResponseNotContains('contacts-merge-table');

        // step 2: field selection
        $this->get('/crm/contacts/merge?contact_a=49a90cfe-fda4-49ca-b7ec-ca50783b5a42' .
            '&contact_b=49a90cfe-fda4-49ca-b7ec-ca50783b5a45');
        $this->assertResponseOk();
        $this->assertResponseContains('contacts-merge-table');
        $this->assertResponseContains('name="fields[surname]"');
        $this->assertResponseContains('id="merge-confirm"');
        $this->assertResponseContains('Person Second');

        // contacts of different kind cannot be merged: back to step 1
        $this->get('/crm/contacts/merge?contact_a=49a90cfe-fda4-49ca-b7ec-ca50783b5a42' .
            '&contact_b=' . COMPANY_FIRST);
        $this->assertResponseOk();
        $this->assertResponseNotContains('contacts-merge-table');
        $this->assertFlashMessage(__d('crm', 'Only contacts of the same kind can be merged.'));
    }

    /**
     * Test merge method: POST merges contacts
     *
     * @return void
     */
    public function testMergePost()
    {
        $keep = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
        $remove = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';

        $this->login(USER_ADMIN);
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->setUnlockedFields(['keep', 'confirm', 'fields.name', 'fields.surname', 'fields.job', 'fields.company_id',
            'fields.tax_no', 'fields.descript', 'fields.syncable']);

        // without confirmation nothing is merged
        $this->enableRetainFlashMessages();
        $this->post('/crm/contacts/merge', [
            'contact_a' => $remove,
            'contact_b' => $keep,
            'keep' => $keep,
        ]);
        $this->assertResponseOk();
        $this->assertFlashMessage(__d('crm', 'Please confirm the merge.'));
        $this->assertTrue(TableRegistry::getTableLocator()->get('Crm.Contacts')->exists(['id' => $remove]));

        $this->post('/crm/contacts/merge', [
            'contact_a' => $remove,
            'contact_b' => $keep,
            'keep' => $keep,
            'confirm' => '1',
            'fields' => [
                'name' => $remove,
                'surname' => $keep,
                'job' => $keep,
                'descript' => 'not-a-contact-id',
            ],
        ]);
        $this->assertRedirect(['plugin' => 'Crm', 'controller' => 'Contacts', 'action' => 'view', $keep, '?' => ['kind' => 'T']]);

        $Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $this->assertFalse($Contacts->exists(['id' => $remove]));
        $contact = $Contacts->get($keep);
        $this->assertSame('Second', $contact->name);
        $this->assertSame('Nahtigal Second', $contact->title);
        $this->assertSame('CEO', $contact->job);
        $this->assertSame('That\'s me!', $contact->descript);

        $this->assertSame(1, TableRegistry::getTableLocator()->get('Crm.ContactsLogs')
            ->find()->where(['contact_id' => $keep, 'kind' => 'M'])->count());
    }

    /**
     * Test merge method: contact of other owner cannot be merged
     *
     * @return void
     */
    public function testMergeForbidden()
    {
        $this->login(USER_ADMIN);

        $this->get('/crm/contacts/merge?contact_a=' . COMPANY_FIRST . '&contact_b=49a90cfe-fda4-49ca-b7ec-ca50783b5a43');
        $this->assertResponseCode(403);
        $this->assertTrue(TableRegistry::getTableLocator()->get('Crm.Contacts')
            ->exists(['id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43']));
    }

    /**
     * Test merge method: users' company cannot be merged
     *
     * @return void
     */
    public function testMergeOwnCompany()
    {
        $Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $duplicate = $Contacts->newEntity(['owner_id' => COMPANY_FIRST, 'kind' => 'C', 'title' => 'Arhim'], ['validate' => false]);
        $Contacts->saveOrFail($duplicate);

        $this->login(USER_ADMIN);
        $this->enableRetainFlashMessages();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->setUnlockedFields(['keep', 'confirm']);

        $this->post('/crm/contacts/merge', [
            'contact_a' => $duplicate->id,
            'contact_b' => COMPANY_FIRST,
            'keep' => $duplicate->id,
            'confirm' => '1',
        ]);
        $this->assertResponseOk();
        $this->assertFlashMessage(__d('crm', 'The company of application users cannot be merged.'));
        $this->assertTrue($Contacts->exists(['id' => COMPANY_FIRST]));
    }

    /**
     * Test merge method: step 1 suggests potential duplicates and waits for "Next"
     *
     * @return void
     */
    public function testMergeSuggestsDuplicates()
    {
        $Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        foreach (['Dvojnik Ena', 'Dvojnik Ena'] as $title) {
            $Contacts->saveOrFail($Contacts->newEntity(
                ['owner_id' => COMPANY_FIRST, 'kind' => 'C', 'title' => $title],
                ['validate' => false],
            ));
        }

        $this->login(USER_ADMIN);

        $this->get('/crm/contacts/merge?kind=C');
        $this->assertResponseOk();
        $this->assertResponseContains('suggested-duplicates');
        $this->assertResponseContains('value="Dvojnik Ena"');
        // still step 1
        $this->assertResponseNotContains('contacts-merge-table');

        // persons have no duplicates
        $this->get('/crm/contacts/merge?kind=T');
        $this->assertResponseOk();
        $this->assertResponseNotContains('suggested-duplicates');
    }

    /**
     * Test merge method: database error is shown in a valid javascript string
     *
     * @return void
     */
    public function testMergeDatabaseError()
    {
        $keep = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
        $remove = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';

        // a trigger makes delete of contact fail with a multiline database error
        $connection = ConnectionManager::get('test');
        $connection->execute('DROP TRIGGER IF EXISTS tmp_merge_fail');
        $connection->execute("CREATE TRIGGER tmp_merge_fail BEFORE DELETE ON contacts FOR EACH ROW " .
            "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Line \"one\"\nline two'");
        try {
            $this->login(USER_ADMIN);
            $this->enableCsrfToken();
            $this->enableSecurityToken();
            $this->setUnlockedFields(['keep', 'confirm']);

            $this->post('/crm/contacts/merge', [
                'contact_a' => $keep,
                'contact_b' => $remove,
                'keep' => $keep,
                'confirm' => '1',
            ]);
            $this->assertResponseOk();
            $this->assertResponseContains('new M.Toast({text: "');
            $this->assertResponseContains('Line &quot;one&quot;');
            $this->assertResponseNotContains("line two");
            $this->assertTrue(TableRegistry::getTableLocator()->get('Crm.Contacts')->exists(['id' => $remove]));
        } finally {
            $connection->execute('DROP TRIGGER IF EXISTS tmp_merge_fail');
        }
    }
}
