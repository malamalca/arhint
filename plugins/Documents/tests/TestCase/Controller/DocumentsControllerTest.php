<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Controller;

use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Documents\Controller\DocumentsController Test Case
 */
class DocumentsControllerTest extends TestCase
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
        'ContactsAddresses' => 'plugin.Crm.ContactsAddresses',
        'ContactsAccounts' => 'plugin.Crm.ContactsAccounts',
        'Documents' => 'plugin.Documents.Documents',
        'DocumentsCounters' => 'plugin.Documents.DocumentsCounters',
        'Attachments' => 'app.Attachments',
        'DocumentsLinks' => 'plugin.Documents.DocumentsLinks',
        'DocumentsClients' => 'plugin.Documents.DocumentsClients',
        'Expenses' => 'plugin.Expenses.Expenses',
        'Payments' => 'plugin.Expenses.Payments',
        'PaymentsExpenses' => 'plugin.Expenses.PaymentsExpenses',
        'PaymentsAccounts' => 'plugin.Expenses.PaymentsAccounts',
        'Projects' => 'plugin.Projects.Projects',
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

        $this->get('/documents/documents/index?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc90');
        $this->assertResponseOk();
    }

    /**
     * Test index search method
     *
     * @return void
     */
    public function testIndexSearch()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $this->get('/documents/documents/index?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc90&search=test');
        $this->assertResponseOk();
    }

    /**
     * Regression test: DocumentsController::list() must not break for non-admin
     * users. DocumentsTablePolicy::scopeIndex() joins documents_counters_users
     * (aliased 'c', which also has a counter_id column) for non-admin users, and
     * the counters subquery's distinct()/select() must qualify counter_id with
     * the Documents alias, otherwise MySQL raises
     * "Column 'counter_id' in GROUP BY is ambiguous".
     *
     * @return void
     */
    public function testListNonAdmin()
    {
        $this->login(USER_COMMON);

        $source = urlencode('/crm/contacts/view/49a90cfe-fda4-49ca-b7ec-ca50783b5a43');
        $this->get('/documents/documents/list.aht?source=' . $source);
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
        $this->get('/documents/documents/view/d0d59a31-6de7-4eb4-8230-ca09113a7fe6');
        $this->assertResponseOk();
    }

    /**
     * The HTML view of a legacy document must contain Unicode even before typing.
     *
     * @return void
     */
    public function testEditUnicodeDescription(): void
    {
        $this->login(USER_ADMIN);
        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        $documents = TableRegistry::getTableLocator()->get('Documents.Documents');
        $documents->updateAll([
            'descript' => '<p>Spo&scaron;tovani, &Scaron;marje&scaron;ke &#269; &#x17e; &lt;opis&gt;</p>',
        ], ['id' => $id]);
        $this->get('/documents/documents/edit/' . $id);
        $this->assertResponseOk();
        $this->assertResponseContains('data-field="invoice-descript"');
        $this->assertResponseContains('Spoštovani, Šmarješke č ž &amp;lt;opis&amp;gt;');
        $this->assertResponseNotContains('&amp;scaron;');
        $this->assertStringContainsString('&scaron;', $documents->get($id)->descript);
    }

    /**
     * Test view shows the latest AI analysis of a document
     *
     * @return void
     */
    public function testViewShowsAiAnalysis()
    {
        $documentId = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        // logs_analysis has no fixture, so keep the test database clean by hand.
        $table = TableRegistry::getTableLocator()->get('LogsAnalysis');
        $table->deleteAll(['event_id' => $documentId]);

        try {
            $table->saveOrFail($table->newEntity([
                'event_id' => $documentId,
                'summary' => "Povzetek:\nContract extension request\n\nZahteve za grafične prikaze:\n"
                    . "Kotiraj odmik.\nOznači jašek.\n\nZahteve za tehnično poročilo:\n- Preveri padec.\n"
                    . "Druge zahteve in roki:\n• 15. 3. 2027 oddaj vlogo.\nOpozorila:\n- Deadline is tight",
                'risks' => json_encode(['Deadline is tight']),
                'blockers' => json_encode(['Deadline is tight', 'Missing signature', '<script>danger()</script>']),
                'priority' => 1,
            ]));

            $this->login(USER_ADMIN);
            $this->get('/documents/documents/view/' . $documentId);
            $this->assertResponseOk();
            $this->assertResponseContains('document-ai-analysis');
            $this->assertResponseContains('<h4>Povzetek:</h4><p>Contract extension request</p>');
            $this->assertResponseContains('<h4>Zahteve za grafične prikaze:</h4><ul>'
                . '<li>Kotiraj odmik.</li><li>Označi jašek.</li></ul>');
            $this->assertResponseContains('<h4>Zahteve za tehnično poročilo:</h4><ul><li>Preveri padec.</li>');
            $this->assertResponseContains('<h4>Druge zahteve in roki:</h4><ul><li>15. 3. 2027 oddaj vlogo.</li>');
            $this->assertResponseContains('<h4>Opozorila:</h4><ul><li>Deadline is tight</li>'
                . '<li>Missing signature</li><li>&lt;script&gt;danger()&lt;/script&gt;</li></ul>');
            $this->assertResponseNotContains('<script>danger()</script>');
        } finally {
            $table->deleteAll(['event_id' => $documentId]);
        }
    }

    /**
     * Test add method
     *
     * * ..\..\vendor\bin\phpunit --filter testAddIssued tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testAddIssued()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counter = $counters->get('1d53bc5b-de2d-4e85-b13b-81b39a97fc90');

        $data = [
            'id' => '',
            'owner_id' => COMPANY_FIRST,
            'user_id' => USER_ADMIN,
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc90',

            'title' => 'Totally new document',
            'descript' => 'Payment details etc',
            'dat_issue' => '2015-02-08',
            'location' => 'Ljubljana',

            'receiver' => [
                'id' => null,
                'document_id' => null,
                'title' => 'SomeCompany ltd',
            ],
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->setUnlockedFields(['issuer', 'receiver']);

        $this->post('/documents/documents/edit?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc90', $data);

        $Documents = TableRegistry::getTableLocator()->get('Documents.Documents');
        $document = $Documents
            ->find()
            ->where(['counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc90'])
            ->orderBy(['created DESC'])->first();

        $this->assertRedirect(['action' => 'view', $document->id]);

        $this->assertEquals('Totally new document', $document->title);
        $this->assertEquals($counter->counter + 1, $document->counter);

        // test if counter increases
        $newCounter = $counters->get('1d53bc5b-de2d-4e85-b13b-81b39a97fc90');
        $this->assertEquals($counter->counter + 1, $newCounter->counter);

        // test attached clients
        $Contacts = TableRegistry::getTableLocator()->get('Documents.DocumentsClients');
        $receiver = $Contacts
            ->find()
            ->where(['document_id' => $document->id, 'DocumentsClients.kind' => 'IV'])
            ->first();

        $this->assertFalse(empty($receiver));
        $this->assertTextEquals('SomeCompany ltd', $receiver->title);

        $issuer = $Contacts
            ->find()
            ->where(['document_id' => $document->id, 'DocumentsClients.kind' => 'II'])
            ->first();
        $this->assertFalse(empty($issuer));
        $this->assertTextEquals('Arhim d.o.o.', $issuer->title);
    }

    /**
     * Test edit received document method
     *
     * ..\..\vendor\bin\phpunit --filter testEditReceived tests\TestCase\Controller\DocumentsControllerTest.php
     *
     * @return void
     */
    public function testEditReceived()
    {
        // Set session data
        $this->login(USER_ADMIN);

        $data = [
            'id' => 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6',
            'owner_id' => COMPANY_FIRST,
            'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43',
            'counter_id' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc90',
            'kind' => 'IV',
            'counter' => 1,
            'no' => 'R-cust-012',
            'title' => 'New title',
            'descript' => 'Usually empty in received documents',
            'dat_issue' => '2015-02-08',
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/documents/edit/d0d59a31-6de7-4eb4-8230-ca09113a7fe6?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc90', $data);
        $this->assertRedirect(['action' => 'view', 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6']);

        $Documents = TableRegistry::getTableLocator()->get('Documents.Documents');
        $document = $Documents->get('d0d59a31-6de7-4eb4-8230-ca09113a7fe6');

        $this->assertEquals('New title', $document->title);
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

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post('/documents/documents/delete/d0d59a31-6de7-4eb4-8230-ca09113a7fe6');
        $this->assertRedirect(['action' => 'index', '?' => ['counter' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc90']]);
    }
}
