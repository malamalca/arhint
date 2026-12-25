<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Documents\Model\Entity\TravelOrder;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Documents\Controller\TravelOrdersController Test Case
 */
class TravelOrdersControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    public array $fixtures = [
        'Users' => 'app.Users',
        'Attachments' => 'app.Attachments',
        'TravelOrders' => 'plugin.Documents.TravelOrders',
        'DocumentsCounters' => 'plugin.Documents.DocumentsCounters',
        'DocumentsLinks' => 'plugin.Documents.DocumentsLinks',
        'DocumentsClients' => 'plugin.Documents.DocumentsClients',
        'DocumentsTemplates' => 'plugin.Documents.DocumentsTemplates',
        'Projects' => 'plugin.Projects.Projects',
    ];

    /**
     * Counter UUID used in fixtures
     */
    private const COUNTER_ID = '1d53bc5b-de2d-4e85-b13b-81b39a97fc91';

    /**
     * TravelOrder UUID used in fixtures (status: waiting_processing)
     */
    private const TRAVEL_ORDER_ID = 'a1b23456-7890-4bcd-8f12-345678901234';

    /**
     * TravelOrder UUID with status: draft
     */
    private const DRAFT_ORDER_ID = 'a3b23456-7890-4bcd-8f12-345678901234';

    /**
     * TravelOrder UUID with status: waiting_approval
     */
    private const WAITING_APPROVAL_ORDER_ID = 'a4b23456-7890-4bcd-8f12-345678901234';

    public function setUp(): void
    {
        parent::setUp();
        $this->configRequest([
            'environment' => [
                'SERVER_NAME' => 'localhost',
            ],
        ]);
    }

    private function login(string $userId): void
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);
        $this->session(['Auth' => $user]);
    }

    /**
     * Test index method - redirect to default counter
     *
     * @return void
     */
    public function testIndex(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders/index');
        $this->assertResponseOk();
    }

    /**
     * Test index method with explicit counter
     *
     * @return void
     */
    public function testIndexWithCounter(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders/index?counter=' . self::COUNTER_ID);
        $this->assertResponseOk();
        $this->assertResponseContains('id="panel-actions"');
        $this->assertResponseContains('name="ids[]" value="' . self::DRAFT_ORDER_ID . '"');
        $this->assertResponseContains('data-actions="approve decline cancel"');
    }

    public function testBulkApproveFromIndexForm(): void
    {
        $this->login(USER_ADMIN);
        $orders = $this->fetchTable('Documents.TravelOrders');
        $orders->updateAll(['status' => TravelOrder::STATUS_WAITING_APPROVAL], ['id' => self::DRAFT_ORDER_ID]);
        $url = '/documents/travel-orders/index?counter=' . self::COUNTER_ID . '&q=status%3Awaiting_approval';
        $this->get($url);
        $this->assertResponseOk();

        // Use the form's actual protection token with a variable-length checkbox selection.
        $html = new DOMDocument();
        $html->loadHTML((string)$this->_response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($html);
        $form = $xpath->query('//form[.//*[@id="panel-actions"]]')->item(0);
        $this->assertNotNull($form);
        $ids = [];
        foreach ($xpath->query('.//input[@name="ids[]"]', $form) as $input) {
            $ids[] = $input->getAttribute('value');
        }
        $this->assertEqualsCanonicalizing([self::DRAFT_ORDER_ID, self::WAITING_APPROVAL_ORDER_ID], $ids);
        $token = [];
        foreach ($xpath->query('.//input[starts-with(@name, "_Token[")]', $form) as $input) {
            $token[substr($input->getAttribute('name'), 7, -1)] = $input->getAttribute('value');
        }
        $this->assertNotEmpty($token);
        $this->enableCsrfToken();
        $this->post($form->getAttribute('action'), ['_Token' => $token, 'action' => 'approve', 'ids' => $ids]);
        $this->assertResponseOk();
        $this->assertResponseContains('name="authorized"');
        $html->loadHTML((string)$this->_response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($html);
        $review = $xpath->query('//form[.//input[@name="reviewed"]]')->item(0);
        $this->assertNotNull($review);
        $fields = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $review) as $input) {
            $fields[] = urlencode($input->getAttribute('name')) . '=' . urlencode($input->getAttribute('value'));
        }
        parse_str(implode('&', $fields), $payload);
        $payload['authorized'] = '1';
        // The integration client generates a fresh CSRF token for each simulated request.
        unset($payload['_csrfToken']);
        $this->post($review->getAttribute('action'), $payload);
        $this->assertRedirect([
            'action' => 'index',
            '?' => ['counter' => self::COUNTER_ID, 'q' => 'status:waiting_approval'],
        ]);
        foreach ($ids as $id) {
            $order = $orders->get($id);
            $this->assertSame(TravelOrder::STATUS_APPROVED, $order->status);
            $this->assertSame(USER_ADMIN, $order->approved_by_id);
            $this->assertNotNull($order->approved_at);
        }
    }

    /**
     * @param array<string> $ids
     */
    private function postBulk(string $action, array $ids): void
    {
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post('/documents/travel-orders/bulk?counter=' . self::COUNTER_ID, compact('action', 'ids') + [
            'reviewed' => 1, 'authorized' => 1, 'versions' => array_fill_keys($ids, 0), 'basis' => 'Test policy',
        ]);
    }

    public static function bulkTransitions(): array
    {
        return [
            'author signs' => [USER_COMMON, 'sign', TravelOrder::STATUS_DRAFT, TravelOrder::STATUS_WAITING_APPROVAL],
            'author submits' => [
                USER_COMMON, 'submit', TravelOrder::STATUS_APPROVED, TravelOrder::STATUS_WAITING_PROCESSING,
            ],
            'admin declines' => [
                USER_ADMIN, 'decline', TravelOrder::STATUS_WAITING_APPROVAL, TravelOrder::STATUS_DECLINED,
            ],
            'author cannot approve' => [
                USER_COMMON, 'approve', TravelOrder::STATUS_WAITING_APPROVAL, TravelOrder::STATUS_WAITING_APPROVAL,
            ],
        ];
    }

    #[DataProvider('bulkTransitions')]
    public function testBulkTransitions(string $user, string $action, string $before, string $after): void
    {
        $this->login($user);
        $orders = $this->fetchTable('Documents.TravelOrders');
        $ids = [self::DRAFT_ORDER_ID, self::WAITING_APPROVAL_ORDER_ID];
        $values = ['entered_by_id' => USER_COMMON, 'status' => $before];
        if ($before === TravelOrder::STATUS_APPROVED) {
            $values += ['approved_by_id' => USER_ADMIN, 'approved_at' => '2015-03-01 09:00:00'];
        }
        $orders->updateAll($values, ['id IN' => $ids]);
        $this->postBulk($action, $ids);
        $this->assertRedirect();
        foreach ($ids as $id) {
            $this->assertSame($after, $orders->get($id)->status);
        }
    }

    public function testBulkProcess(): void
    {
        $this->login(USER_ADMIN);
        $this->postBulk('process', [self::TRAVEL_ORDER_ID]);
        $this->assertRedirect();
        $order = $this->fetchTable('Documents.TravelOrders')->get(self::TRAVEL_ORDER_ID);
        $this->assertSame(TravelOrder::STATUS_COMPLETED, $order->status);
        $this->assertSame(USER_ADMIN, $order->processed_by_id);
        $this->assertNotNull($order->processed_at);
    }

    public function testReviewRequiresAuthorityAndCurrentRevision(): void
    {
        $this->login(USER_ADMIN);
        $orders = $this->fetchTable('Documents.TravelOrders');
        $id = self::WAITING_APPROVAL_ORDER_ID;
        $orders->updateAll(['employee_id' => USER_ADMIN], ['id' => $id]);
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        foreach ([[0, 0], [1, 2], ['false', 0]] as [$authorized, $revision]) {
            $this->post('/documents/travel-orders/approve/' . $id, [
                'reviewed' => 1, 'authorized' => $authorized, 'versions' => [$id => $revision],
            ]);
            $this->assertRedirect();
            $this->assertSame(TravelOrder::STATUS_WAITING_APPROVAL, $orders->get($id)->status);
        }
        $this->postBulk('approve', [$id]);
        $this->assertSame(TravelOrder::STATUS_APPROVED, $orders->get($id)->status);
    }

    public function testIssuedEvidenceChangesRevisionAndCannotBeReplaced(): void
    {
        $this->login(USER_ADMIN);
        $id = self::TRAVEL_ORDER_ID;
        $this->get('/documents/travel-orders/view/' . $id);
        $this->assertResponseOk();
        $files = $this->fetchTable('Attachments');
        $file = $files->newEmptyEntity();
        $file->model = 'TravelOrder';
        $file->foreign_id = $id;
        $file->filename = 'test-travel-receipt.pdf';
        $file->filesize = 42;
        $file->mimetype = 'application/pdf';
        $files->saveOrFail($file, ['actor' => USER_ADMIN]);
        $orders = $this->fetchTable('Documents.TravelOrders');
        $this->assertSame(1, $orders->get($id)->revision);
        $this->assertSame(1, $orders->get($id)->attachments_count);
        $file->filename = 'replaced.pdf';
        $this->assertFalse($files->save($file));
        $this->assertFalse($files->delete($file));
        $this->assertSame('test-travel-receipt.pdf', $files->get($file->id)->filename);
        $this->postBulk('process', [$id]);
        $this->assertSame(TravelOrder::STATUS_WAITING_PROCESSING, $orders->get($id)->status);
    }

    public function testCancellationPreservesOriginal(): void
    {
        $this->login(USER_ADMIN);
        $id = self::TRAVEL_ORDER_ID;
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post('/documents/travel-orders/cancel/' . $id, [
            'reviewed' => 1, 'reason' => 'Duplicate', 'versions' => [$id => 0],
        ]);
        $this->assertRedirect();
        $orders = $this->fetchTable('Documents.TravelOrders');
        $order = $orders->get($id);
        $this->assertSame(TravelOrder::STATUS_CANCELLED, $order->status);
        $this->assertSame('Duplicate', $order->cancellation_reason);
        $this->assertFalse($orders->delete($order));
        $this->get('/documents/travel-orders/history/' . $id);
        $this->assertResponseOk();
        $rows = json_decode((string)$this->_response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $last = array_pop($rows);
        $this->assertSame('cancel', $last['event']);
        $this->assertSame(USER_ADMIN, $last['actor_id']);
        $this->assertSame(TravelOrder::STATUS_WAITING_PROCESSING, array_pop($rows)['snapshot']['order']['status']);
    }

    public function testBulkDeleteOnlySelected(): void
    {
        $this->login(USER_ADMIN);
        $ids = [self::DRAFT_ORDER_ID, self::WAITING_APPROVAL_ORDER_ID];
        $this->fetchTable('Documents.TravelOrders')->updateAll(['status' => 'draft'], ['id IN' => $ids]);
        $this->postBulk('delete', $ids);
        $this->assertRedirect();
        $orders = $this->fetchTable('Documents.TravelOrders');
        $this->assertFalse($orders->exists(['id IN' => $ids]));
        $this->assertTrue($orders->exists(['id' => self::TRAVEL_ORDER_ID]));
    }

    public function testBulkRejectsMixedStatuses(): void
    {
        $this->login(USER_ADMIN);
        $this->postBulk('approve', [self::WAITING_APPROVAL_ORDER_ID, self::DRAFT_ORDER_ID]);
        $this->assertRedirect();
        $orders = $this->fetchTable('Documents.TravelOrders');
        $this->assertSame(TravelOrder::STATUS_WAITING_APPROVAL, $orders->get(self::WAITING_APPROVAL_ORDER_ID)->status);
        $this->assertSame(TravelOrder::STATUS_DRAFT, $orders->get(self::DRAFT_ORDER_ID)->status);
    }

    public function testBulkRejectsOrdersOutsideAuthorScope(): void
    {
        $this->login(USER_COMMON);
        $orders = $this->fetchTable('Documents.TravelOrders');
        $orders->updateAll(['entered_by_id' => USER_COMMON], ['id' => self::DRAFT_ORDER_ID]);
        $this->postBulk('delete', [self::DRAFT_ORDER_ID, self::WAITING_APPROVAL_ORDER_ID]);
        $this->assertRedirect();
        $this->assertTrue($orders->exists(['id' => self::DRAFT_ORDER_ID]));
        $this->assertTrue($orders->exists(['id' => self::WAITING_APPROVAL_ORDER_ID]));
    }

    public function testBulkPrint(): void
    {
        $this->login(USER_ADMIN);
        Configure::write('Pdf.pdfEngine', 'TCPDF');
        Configure::write('Pdf.TCPDF', []);
        $this->postBulk('print', [self::DRAFT_ORDER_ID, self::TRAVEL_ORDER_ID]);
        $this->assertResponseOk();
        $this->assertContentType('application/pdf');
        $this->assertStringStartsWith('%PDF', (string)$this->_response->getBody());
    }

    /**
     * Test index method with text search via q parameter
     *
     * @return void
     */
    public function testIndexSearch(): void
    {
        $this->login(USER_ADMIN);

        // 'Zagreb' appears in fixture title 'Business trip to Zagreb'
        $this->get('/documents/travel-orders/index?counter=' . self::COUNTER_ID . '&q=Zagreb');
        $this->assertResponseOk();
        $this->assertResponseContains('Business trip to Zagreb');
    }

    /**
     * Test index search with a term that matches no records
     *
     * @return void
     */
    public function testIndexSearchNoResults(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders/index?counter=' . self::COUNTER_ID . '&q=zzznomatch999');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Business trip to Zagreb');
    }

    /**
     * Test view method
     *
     * @return void
     */
    public function testView(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders/view/' . self::TRAVEL_ORDER_ID);
        $this->assertResponseOk();
    }

    /**
     * Test edit GET - show form for new travel order
     *
     * @return void
     */
    public function testEditNew(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders/edit?counter=' . self::COUNTER_ID);
        $this->assertResponseOk();
    }

    /**
     * Test edit GET - show form for existing travel order
     *
     * @return void
     */
    public function testEditExisting(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders/edit/' . self::TRAVEL_ORDER_ID);
        $this->assertResponseOk();
        $html = new DOMDocument();
        $html->loadHTML((string)$this->_response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($html);
        $group = '//fieldset[@class="travel-transport"]';
        $this->assertSame(1, $xpath->query($group . '/legend')->length);
        $this->assertSame(7, $xpath->query($group . '//label[input[@type="checkbox"] and span]')->length);
    }

    /**
     * Test add new travel order via POST
     *
     * @return void
     */
    public function testAdd(): void
    {
        $this->login(USER_ADMIN);

        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counter = $counters->get(self::COUNTER_ID);

        $data = [
            'id' => '',
            'owner_id' => COMPANY_FIRST,
            'counter_id' => self::COUNTER_ID,
            'doc_type' => 'TO',
            'title' => 'New Business Trip',
            'descript' => 'Travel to Vienna for conference',
            'dat_issue' => '2015-03-01',
            'location' => 'Ljubljana',
            'taskee' => 'John Doe',
            'dat_task' => '2015-03-05',
            'departure' => '2015-03-05 07:00:00',
            'arrival' => '2015-03-05 22:00:00',
            'vehicle_registration' => 'LJ BC-002',
            'vehicle_owner' => 'Company',
            'advance' => null,
            'dat_advance' => null,
            'total' => 80.00,
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/travel-orders/edit?counter=' . self::COUNTER_ID, $data);

        $TravelOrders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $newOrder = $TravelOrders
            ->find()
            ->where(['counter_id' => self::COUNTER_ID])
            ->orderBy(['created DESC'])
            ->first();

        $this->assertRedirect(['action' => 'view', $newOrder->id]);

        $this->assertEquals('New Business Trip', $newOrder->title);
        $this->assertEquals($counter->counter + 1, $newOrder->counter);
        $this->assertEquals(TravelOrder::STATUS_DRAFT, $newOrder->status);

        // verify counter incremented
        $updatedCounter = $counters->get(self::COUNTER_ID);
        $this->assertEquals($counter->counter + 1, $updatedCounter->counter);
    }

    /**
     * Test edit existing travel order via POST
     *
     * @return void
     */
    public function testEditPost(): void
    {
        $this->login(USER_ADMIN);

        $data = [
            'id' => self::TRAVEL_ORDER_ID,
            'revision' => 0,
            'owner_id' => COMPANY_FIRST,
            'counter_id' => self::COUNTER_ID,
            'doc_type' => 'TO',
            'title' => 'Updated Business Trip',
            'descript' => 'Updated description',
            'dat_issue' => '2015-02-08',
            'location' => 'Ljubljana',
            'taskee' => 'Jane Doe',
            'dat_task' => '2015-02-10',
            'departure' => '2015-02-10 06:00:00',
            'arrival' => '2015-02-10 20:00:00',
            'vehicle_registration' => 'LJ AB-001',
            'vehicle_owner' => 'Company',
            'total' => 55.00,
        ];

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post(
            '/documents/travel-orders/edit/' . self::TRAVEL_ORDER_ID . '?counter=' . self::COUNTER_ID,
            $data,
        );
        $this->assertRedirect(['action' => 'view', self::TRAVEL_ORDER_ID]);

        $TravelOrders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $order = $TravelOrders->get(self::TRAVEL_ORDER_ID);

        $this->assertEquals('Updated Business Trip', $order->title);
        $this->assertEquals('Jane Doe', $order->taskee);
        $this->assertSame(TravelOrder::STATUS_DRAFT, $order->status);
        $this->assertNull($order->approved_by_id);
        $this->assertEquals(45.50, $order->total);
    }

    /**
     * Test delete method
     *
     * @return void
     */
    public function testDelete(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post('/documents/travel-orders/delete/' . self::TRAVEL_ORDER_ID);
        $this->assertResponseCode(403);
        $this->assertTrue($this->fetchTable('Documents.TravelOrders')->exists(['id' => self::TRAVEL_ORDER_ID]));
    }

    /**
     * Test sign GET - show sign confirmation page for a draft order
     *
     * @return void
     */
    public function testSignGet(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/documents/travel-orders/sign/' . self::DRAFT_ORDER_ID);
        $this->assertResponseOk();
        $html = new DOMDocument();
        $html->loadHTML((string)$this->_response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($html);
        $form = $xpath->query('//form[.//input[@name="revision"]]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame('post', strtolower($form->getAttribute('method')));
        $fields = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) {
            $fields[] = urlencode($input->getAttribute('name')) . '=' . urlencode($input->getAttribute('value'));
        }
        parse_str(implode('&', $fields), $payload);
        unset($payload['_csrfToken']);
        $this->assertSame('POST', $payload['_method'] ?? 'POST');
        $this->enableCsrfToken();
        $this->post($form->getAttribute('action'), $payload);
        $this->assertRedirect(['action' => 'view', self::DRAFT_ORDER_ID]);
        $order = $this->fetchTable('Documents.TravelOrders')->get(self::DRAFT_ORDER_ID);
        $this->assertSame(USER_ADMIN, $order->signed_by_id);
        $this->assertNotNull($order->signed_at);
    }

    /**
     * Test sign POST - moves draft travel order to waiting_approval
     *
     * @return void
     */
    public function testSignPost(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/travel-orders/sign/' . self::DRAFT_ORDER_ID);
        $this->assertRedirect(['action' => 'view', self::DRAFT_ORDER_ID]);

        $TravelOrders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $order = $TravelOrders->get(self::DRAFT_ORDER_ID);
        $this->assertEquals(TravelOrder::STATUS_WAITING_APPROVAL, $order->status);
    }

    /**
     * Test decline POST - admin declines a waiting_approval travel order
     *
     * @return void
     */
    public function testDecline(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/documents/travel-orders/decline/' . self::WAITING_APPROVAL_ORDER_ID);
        $this->assertRedirect(['action' => 'view', self::WAITING_APPROVAL_ORDER_ID]);

        $TravelOrders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $order = $TravelOrders->get(self::WAITING_APPROVAL_ORDER_ID);
        $this->assertEquals(TravelOrder::STATUS_DECLINED, $order->status);
    }

    /**
     * Templates stay editable on a completed order, but only the template fields are saved.
     *
     * @return void
     */
    public function testTemplatesOnCompletedOrder(): void
    {
        $table = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $order = $table->get(self::TRAVEL_ORDER_ID);
        $table->updateAll(['status' => TravelOrder::STATUS_COMPLETED], ['id' => self::TRAVEL_ORDER_ID]);

        $this->login(USER_ADMIN);
        $this->get('/documents/travel-orders/templates/' . self::TRAVEL_ORDER_ID);
        $this->assertResponseOk();

        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post('/documents/travel-orders/templates/' . self::TRAVEL_ORDER_ID, [
            'id' => self::TRAVEL_ORDER_ID,
            'tpl_header_id' => '',
            'tpl_body_id' => '',
            'tpl_footer_id' => '',
            'status' => TravelOrder::STATUS_DRAFT,
            'title' => 'Changed',
        ]);
        $this->assertRedirectContains('/documents/travel-orders/view/' . self::TRAVEL_ORDER_ID);

        $saved = $table->get(self::TRAVEL_ORDER_ID);
        $this->assertSame(TravelOrder::STATUS_COMPLETED, $saved->status);
        $this->assertSame($order->title, $saved->title);
    }

    /**
     * A user who did not enter the order cannot change its templates.
     *
     * @return void
     */
    public function testTemplatesDeniedForOtherUser(): void
    {
        $this->login(USER_COMMON);
        $this->get('/documents/travel-orders/templates/' . self::TRAVEL_ORDER_ID);
        $this->assertResponseCode(403);
    }

    /**
     * A new travel order inherits the counter's default templates.
     *
     * @return void
     */
    public function testNewOrderInheritsCounterTemplates(): void
    {
        $headerId = 'a08d3c00-7443-40e0-ac62-0caca1747e24';
        $counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counter = $counters->get(self::COUNTER_ID);
        $counter->tpl_header_id = $headerId;
        $counters->saveOrFail($counter);

        $table = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $order = $table->newEntity([
            'owner_id' => COMPANY_FIRST,
            'counter_id' => self::COUNTER_ID,
            'no' => 'TPL-1',
            'title' => 'Template test',
            'dat_issue' => '2015-03-01',
            'status' => TravelOrder::STATUS_DRAFT,
        ]);
        $table->saveOrFail($order);

        $this->assertSame($headerId, $table->get($order->id)->tpl_header_id);
    }

    public function testStaleEditCannotOverwriteNewerRevision(): void
    {
        $this->login(USER_ADMIN);
        $orders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $revision = $orders->get(self::TRAVEL_ORDER_ID)->revision;
        $orders->updateAll(['revision' => $revision + 1, 'title' => 'Newer'], ['id' => self::TRAVEL_ORDER_ID]);
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->post('/documents/travel-orders/edit/' . self::TRAVEL_ORDER_ID . '?counter=' . self::COUNTER_ID, [
            'title' => 'Stale', 'revision' => $revision,
        ]);
        $this->assertRedirect(['action' => 'edit', self::TRAVEL_ORDER_ID]);
        $this->assertSame('Newer', $orders->get(self::TRAVEL_ORDER_ID)->title);
    }

    public function testScopedCountsAndDatesUseTheSameVisibleOrders(): void
    {
        $orders = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
        $visible = $orders->find()->where(['TravelOrders.id' => self::DRAFT_ORDER_ID]);
        $order = $orders->get(self::DRAFT_ORDER_ID);
        $counts = $orders->statusCounts(['counter_id' => self::COUNTER_ID], clone $visible);
        $span = $orders->maxSpan(self::COUNTER_ID, clone $visible);
        $this->assertSame([$order->status => 1], $counts);
        $this->assertEquals($order->dat_task, $span['start']);
        $this->assertEquals($order->dat_task, $span['end']);
    }
}
