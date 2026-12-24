<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Event;

use App\Mcp\McpContext;
use App\Mcp\Server;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use App\Test\TestCase\Mcp\McpTestTrait;
use Cake\Event\EventManager;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Marketing\Event\MarketingMcpEvents;
use Marketing\Lib\CampaignSender;
use Marketing\MarketingPlugin;

/**
 * The Marketing tools of the MCP server: campaigns, recipients and subscribers.
 */
class MarketingMcpEventsTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = [
        'app.Users',
        'app.McpClients',
        'app.McpGrants',
        'app.McpTokens',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsEmails',
        'plugin.Marketing.MarketingSubscribers',
        'plugin.Marketing.MarketingTemplates',
        'plugin.Marketing.MarketingProviders',
        'plugin.Marketing.MarketingCampaigns',
        'app.Attachments',
        'plugin.Marketing.MarketingTags',
        'plugin.Marketing.MarketingSubscribersTags',
        'plugin.Marketing.MarketingCampaignsTags',
        'plugin.Marketing.MarketingMessages',
        'plugin.Marketing.MarketingLinks',
        'plugin.Marketing.MarketingClicks',
    ];

    private EventManager $previousEvents;

    public function setUp(): void
    {
        parent::setUp();
        $this->previousEvents = EventManager::instance();
        $events = new EventManager();
        (new MarketingPlugin())->events($events);
        EventManager::instance($events);
    }

    public function tearDown(): void
    {
        EventManager::instance($this->previousEvents);
        parent::tearDown();
    }

    /**
     * @param string $tool Tool.
     * @param array<string, mixed> $arguments Arguments.
     * @param string $userId User.
     * @return array{error: bool, text: string, data: mixed}
     */
    private function callTool(string $tool, array $arguments = [], string $userId = USER_ADMIN): array
    {
        $response = (new Server(new ToolRegistry()))->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
                'name' => $tool,
                'arguments' => $arguments,
            ]],
            new McpContext($this->access($userId, McpGrant::SCOPE_WRITE)),
        );
        $result = $response['result'];
        $text = $result['content'][0]['text'];

        return ['error' => $result['isError'], 'text' => $text, 'data' => json_decode($text, true)];
    }

    /**
     * @return void
     */
    public function testAdminsOnly(): void
    {
        $result = $this->callTool('list_marketing_subscribers', [], USER_COMMON);
        $this->assertTrue($result['error']);
        $this->assertStringContainsString('Unknown tool', $result['text']);
    }

    /**
     * @return void
     */
    public function testCreateAndUpdateCampaign(): void
    {
        $Campaigns = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $before = $Campaigns->find()->count();
        $args = ['name' => 'Winter', 'subject' => 'Hello {{name}}', 'from_email' => 'news@example.com',
            'tags' => 'news, VIP', 'template_id' => MARKETING_TEMPLATE_1, 'content' => '<p>Hi</p>'];

        $dry = $this->callTool('create_marketing_campaign', $args);
        $this->assertFalse($dry['error'], $dry['text']);
        $this->assertTrue($dry['data']['dry_run']);
        $this->assertSame($before, $Campaigns->find()->count());

        $saved = $this->callTool('create_marketing_campaign', $args + ['dry_run' => false]);
        $this->assertFalse($saved['error'], $saved['text']);
        $campaign = $saved['data']['result'];
        $this->assertSame('draft', $campaign['status']);
        $this->assertSame(['news', 'vip'], $campaign['tags']);
        $this->assertSame(3, $campaign['recipients_now']);

        $updated = $this->callTool('update_marketing_campaign', [
            'id' => $campaign['id'], 'subject' => 'New subject', 'dry_run' => false,
        ]);
        $this->assertFalse($updated['error'], $updated['text']);
        $this->assertSame('New subject', $Campaigns->get($campaign['id'])->subject);

        $foreign = $this->callTool('update_marketing_campaign', [
            'id' => $campaign['id'], 'provider_id' => '00000000-0000-0000-0000-000000000099', 'dry_run' => false,
        ]);
        $this->assertTrue($foreign['error']);

        $Campaigns->updateAll(['status' => 'sent'], ['id' => $campaign['id']]);
        $locked = $this->callTool('update_marketing_campaign', ['id' => $campaign['id'], 'name' => 'X']);
        $this->assertTrue($locked['error']);
        $this->assertStringContainsString('draft', $locked['text']);
    }

    /**
     * @return void
     */
    public function testSubscribers(): void
    {
        $Subscribers = TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers');

        $list = $this->callTool('list_marketing_subscribers', ['tag' => 'news', 'status' => 'subscribed']);
        $this->assertSame(2, $list['data']['total']);

        $added = $this->callTool('add_marketing_subscriber', [
            'email' => ' Eva@Example.com ', 'name' => 'Eva', 'tags' => 'news',
            'consent_source' => 'Web form', 'consent_at' => '2026-12-01 10:00', 'dry_run' => false,
        ]);
        $this->assertFalse($added['error'], $added['text']);
        $eva = $added['data']['result'];
        $this->assertSame('eva@example.com', $eva['email']);
        $this->assertSame('subscribed', $eva['status']);

        $noConsent = $this->callTool('add_marketing_subscriber', ['email' => 'filip@example.com', 'dry_run' => false]);
        $this->assertTrue($noConsent['error']);
        $this->assertFalse($Subscribers->exists(['email' => 'filip@example.com']));

        $duplicate = $this->callTool('add_marketing_subscriber', [
            'email' => 'eva@example.com', 'consent_source' => 'Form', 'consent_at' => '2026-12-02 10:00',
            'dry_run' => false,
        ]);
        $this->assertTrue($duplicate['error']);
        $this->assertStringContainsString('uniqueEmail', $duplicate['text']);

        $changed = $this->callTool('update_marketing_subscriber', [
            'id' => $eva['id'], 'add_tags' => 'vip', 'remove_tags' => 'news', 'status' => 'unsubscribed',
            'dry_run' => false,
        ]);
        $this->assertFalse($changed['error'], $changed['text']);
        $this->assertSame(['vip'], $changed['data']['result']['tags']);
        $this->assertSame('unsubscribed', $changed['data']['result']['status']);

        $again = $this->callTool('update_marketing_subscriber', [
            'id' => $eva['id'], 'status' => 'subscribed', 'dry_run' => false,
        ]);
        $this->assertTrue($again['error']);
        $this->assertStringContainsString('consent', $again['text']);

        $deleted = $this->callTool('delete_marketing_subscriber', ['id' => $eva['id'], 'dry_run' => false]);
        $this->assertFalse($deleted['error'], $deleted['text']);
        $this->assertFalse($Subscribers->exists(['id' => $eva['id']]));
    }

    /**
     * @return void
     */
    public function testRecipientStatusByCampaign(): void
    {
        $Messages = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages');
        TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns')
            ->updateAll(['status' => 'sent'], ['id' => MARKETING_CAMPAIGN_1]);
        $Messages->saveManyOrFail($Messages->newEntities([
            ['campaign_id' => MARKETING_CAMPAIGN_1, 'subscriber_id' => MARKETING_SUBSCRIBER_1,
                'email' => 'ana@example.com', 'status' => 'sent', 'clicks' => 2],
            ['campaign_id' => MARKETING_CAMPAIGN_1, 'subscriber_id' => MARKETING_SUBSCRIBER_2,
                'email' => 'bojan@example.com', 'status' => 'failed', 'error' => 'Mailbox full'],
        ], ['accessibleFields' => ['*' => true]]));

        $all = $this->callTool('list_marketing_campaign_recipients', ['campaign_id' => MARKETING_CAMPAIGN_1]);
        $this->assertFalse($all['error'], $all['text']);
        $this->assertSame(2, $all['data']['total']);
        $this->assertSame(1, $all['data']['totals']['failed']);
        $this->assertSame(1, $all['data']['totals']['sent']);

        $failed = $this->callTool('list_marketing_campaign_recipients', [
            'campaign_id' => MARKETING_CAMPAIGN_1, 'status' => 'failed',
        ]);
        $this->assertSame('Mailbox full', $failed['data']['recipients'][0]['error']);

        $clicked = $this->callTool('list_marketing_campaign_recipients', [
            'campaign_id' => MARKETING_CAMPAIGN_1, 'clicked' => true,
        ]);
        $this->assertSame('ana@example.com', $clicked['data']['recipients'][0]['email']);

        $ana = $this->callTool('get_marketing_subscriber', ['email' => 'ANA@example.com']);
        $this->assertFalse($ana['error'], $ana['text']);
        $this->assertSame(MARKETING_CAMPAIGN_1, $ana['data']['campaigns'][0]['campaign_id']);
        $this->assertSame('sent', $ana['data']['campaigns'][0]['status']);
        $this->assertSame(2, $ana['data']['campaigns'][0]['clicks']);

        $campaign = $this->callTool('get_marketing_campaign', ['id' => MARKETING_CAMPAIGN_1]);
        $this->assertFalse($campaign['data']['editable']);
        $this->assertArrayNotHasKey('recipients_now', $campaign['data']);

        $providers = $this->callTool('list_marketing_providers');
        $this->assertStringNotContainsString('settings', $providers['text']);
        $this->assertStringNotContainsString('webhook_token', $providers['text']);
    }

    /**
     * @return void
     */
    public function testToolDiscoveryAndGrantScope(): void
    {
        $registry = new ToolRegistry();
        $reader = new McpContext($this->access(USER_ADMIN, McpGrant::SCOPE_READ));
        $admin = new McpContext($this->access(USER_ADMIN));
        $common = new McpContext($this->access(USER_COMMON));
        $names = fn($context) => array_column($registry->descriptors($context), 'name');
        $read = $names($reader);
        $write = $names($admin);
        $other = $names($common);
        foreach ((new MarketingMcpEvents())->definitions() as $tool) {
            $this->assertContains($tool->name(), $write);
            $this->assertNotContains($tool->name(), $other);
            $this->assertSame($tool->isReadOnly(), in_array($tool->name(), $read, true));
            if (!$tool->isReadOnly()) {
                $this->assertTrue($tool->inputSchema()['properties']['dry_run']['default']);
            }
        }
        $this->assertContains('get_marketing_provider', $read);
        $this->assertContains('preview_marketing_campaign', $read);
        $this->assertNotContains('bulk_marketing_subscribers', $read);
        $this->assertNotContains('create_marketing_template', $read);
        $this->assertNotContains('start_marketing_campaign', $write);
        $this->assertNotContains('send_marketing_campaign', $write);
        $response = (new Server($registry))->handle([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => [
                'name' => 'delete_marketing_campaign',
                'arguments' => ['id' => MARKETING_CAMPAIGN_1, 'dry_run' => false],
            ],
        ], $reader);
        $this->assertTrue($response['result']['isError']);
        $this->assertTrue(TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns')
            ->exists(['id' => MARKETING_CAMPAIGN_1]));
    }

    /**
     * @return void
     */
    public function testTagCatalogAndRename(): void
    {
        $catalog = $this->callTool('list_marketing_tags');
        $this->assertFalse($catalog['error'], $catalog['text']);
        $news = $catalog['data']['items'][0];
        $this->assertSame('news', $news['name']);
        $this->assertSame(3, $news['subscribers']);
        $this->assertSame(1, $news['campaigns']);
        $id = ['id' => $news['id']];
        $write = ['dry_run' => false];
        $this->assertTrue($this->callTool('delete_marketing_tag', $id + $write)['error']);
        $this->assertTrue($this->callTool('update_marketing_tag', $id + ['name' => 'VIP'] + $write)['error']);
        $rename = $id + ['name' => '  New   Name ', 'color' => '#1a3749'];
        $dry = $this->callTool('update_marketing_tag', $rename);
        $this->assertFalse($dry['error'], $dry['text']);
        $this->assertSame('new name', $dry['data']['result']['name']);
        $this->assertSame('news', $this->callTool('get_marketing_tag', $id)['data']['name']);
        $this->callTool('update_marketing_tag', $rename + $write);
        $this->assertSame('#1a3749', $this->callTool('get_marketing_tag', $id)['data']['color']);
        $campaign = $this->callTool('get_marketing_campaign', ['id' => MARKETING_CAMPAIGN_1]);
        $this->assertSame(['new name'], $campaign['data']['tags']);
        $this->assertSame(2, $campaign['data']['recipients_now']);
        $subscriber = $this->callTool('get_marketing_subscriber', ['id' => MARKETING_SUBSCRIBER_2]);
        $this->assertSame(['new name', 'vip'], $subscriber['data']['tags']);
        $this->assertTrue($this->callTool('create_marketing_tag', ['name' => 'NEW NAME'] + $write)['error']);
        $this->assertTrue($this->callTool('create_marketing_tag', ['name' => 'a,b'] + $write)['error']);
        $this->assertTrue($this->callTool('create_marketing_tag', ['name' => 'x', 'color' => 'red'])['error']);
        $created = $this->callTool('create_marketing_tag', ['name' => 'solo'] + $write);
        $this->assertFalse($created['error'], $created['text']);
        $this->assertSame(0, $created['data']['result']['subscribers']);
        $id = ['id' => $created['data']['result']['id']];
        $this->assertFalse($this->callTool('delete_marketing_tag', $id + $write)['error']);
        $this->assertTrue($this->callTool('get_marketing_tag', $id)['error']);
    }

    /**
     * @return void
     */
    public function testCrmAudienceNeverFallsBackToAllSubscribers(): void
    {
        $updated = $this->callTool('update_marketing_campaign', [
            'id' => MARKETING_CAMPAIGN_1, 'crm_contacts' => true, 'dry_run' => false,
        ]);
        $this->assertFalse($updated['error'], $updated['text']);
        $this->assertTrue($updated['data']['result']['crm_contacts']);
        $this->assertSame([], $updated['data']['result']['tags']);
        $this->assertSame(0, $updated['data']['result']['recipients_now']);
        $tables = TableRegistry::getTableLocator();
        $tables->get('Crm.ContactsEmails')->updateAll([
            'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a42', 'email' => 'ana@example.com',
        ], ['contact_id' => COMPANY_FIRST]);
        $preview = $this->callTool('preview_marketing_campaign_recipients', ['campaign_id' => MARKETING_CAMPAIGN_1]);
        $this->assertFalse($preview['error'], $preview['text']);
        $this->assertSame(1, $preview['data']['total']);
        $this->assertSame(MARKETING_SUBSCRIBER_1, $preview['data']['recipients'][0]['subscriber_id']);
        $this->assertSame('Nahtigal Miha', $preview['data']['recipients'][0]['name']);
    }

    /**
     * @return void
     */
    public function testTagSelection(): void
    {
        $campaign = ['id' => MARKETING_CAMPAIGN_1, 'dry_run' => false];
        $cases = [
            ['news,news,vip', 'any', 3],
            ['news,vip', 'all', 1],
            ['news', 'none', 1],
            ['news,vip', 'none', 0],
            ['', 'any', 3],
        ];
        foreach ($cases as [$tags, $mode, $expected]) {
            $updated = $this->callTool('update_marketing_campaign', $campaign + [
                'tags' => $tags, 'tag_match' => $mode,
            ]);
            $this->assertFalse($updated['error'], $updated['text']);
            $this->assertSame($expected, $updated['data']['result']['recipients_now']);
            $preview = $this->callTool('preview_marketing_campaign_recipients', [
                'campaign_id' => MARKETING_CAMPAIGN_1,
            ]);
            $this->assertSame($expected, $preview['data']['total']);
            $list = $this->callTool('list_marketing_subscribers', [
                'tag' => $tags, 'tag_match' => $mode, 'status' => 'subscribed',
            ]);
            $this->assertFalse($list['error'], $list['text']);
            $this->assertSame($expected, $list['data']['total']);
        }
    }

    /**
     * @return void
     */
    public function testTagCompanyIsolation(): void
    {
        $table = TableRegistry::getTableLocator()->get('Marketing.MarketingTags');
        $tag = $table->newEntity(['name' => 'news']);
        $tag->set('owner_id', '00000000-0000-0000-0000-000000000099');
        $table->saveOrFail($tag);
        $id = ['id' => $tag->id];
        $this->assertTrue($this->callTool('get_marketing_tag', $id)['error']);
        $this->assertTrue($this->callTool('update_marketing_tag', $id + ['name' => 'x', 'dry_run' => false])['error']);
        $this->assertTrue($this->callTool('delete_marketing_tag', $id + ['dry_run' => false])['error']);
        $this->assertCount(2, $this->callTool('list_marketing_tags')['data']['items']);
        $this->assertSame('news', $table->get($tag->id)->name);
    }

    /**
     * @return void
     */
    public function testTemplatesAndPreview(): void
    {
        $tags = $this->callTool('list_marketing_tags', ['status' => 'subscribed']);
        $this->assertSame(['news' => 2, 'vip' => 2], $tags['data']['tags']);
        $preview = $this->callTool('preview_marketing_template', [
            'id' => MARKETING_TEMPLATE_1, 'content' => '<b>Welcome {{name}}</b>',
        ]);
        $this->assertFalse($preview['error'], $preview['text']);
        $this->assertStringContainsString('<b>Welcome Janez Novak</b>', $preview['data']['html']);
        $this->assertStringContainsString('href="#"', $preview['data']['html']);
        $table = TableRegistry::getTableLocator()->get('Marketing.MarketingTemplates');
        $args = ['title' => 'New template', 'body' => '<main>{{content}}</main>', 'styles' => 'main{color:red}'];
        $bad = $this->callTool('create_marketing_template', ['body' => 'Missing placeholder'] + $args);
        $this->assertTrue($bad['error']);
        $dry = $this->callTool('create_marketing_template', $args);
        $this->assertFalse($dry['error'], $dry['text']);
        $this->assertFalse($table->exists(['title' => 'New template']));
        $new = $this->callTool('create_marketing_template', $args + ['dry_run' => false]);
        $this->assertFalse($new['error'], $new['text']);
        $id = $new['data']['result']['id'];
        $updated = $this->callTool('update_marketing_template', [
            'id' => $id, 'title' => 'Changed', 'dry_run' => false,
        ]);
        $this->assertFalse($updated['error'], $updated['text']);
        $read = $this->callTool('get_marketing_template', ['id' => $id]);
        $this->assertSame('Changed', $read['data']['title']);
        $this->assertSame($args['body'], $read['data']['body']);
        $this->assertSame($args['styles'], $read['data']['styles']);
        $this->assertTrue($this->callTool('delete_marketing_template', ['id' => MARKETING_TEMPLATE_1])['error']);
        $this->assertFalse($this->callTool('delete_marketing_template', ['id' => $id])['error']);
        $this->assertTrue($table->exists(['id' => $id]));
        $this->callTool('delete_marketing_template', ['id' => $id, 'dry_run' => false]);
        $this->assertFalse($table->exists(['id' => $id]));

        $preview = $this->callTool('preview_marketing_campaign', ['id' => MARKETING_CAMPAIGN_1, 'name' => 'Ana']);
        $this->assertFalse($preview['error'], $preview['text']);
        $this->assertSame('News Ana', $preview['data']['subject']);
        $this->assertStringContainsString('Hello Ana', $preview['data']['text']);
        $this->assertStringContainsString('href="#"', $preview['data']['html']);
        $this->assertStringNotContainsString('/marketing/t/', $preview['data']['html']);
        $audience = $this->callTool('preview_marketing_campaign_recipients', [
            'campaign_id' => MARKETING_CAMPAIGN_1, 'limit' => 1, 'offset' => 1,
        ]);
        $this->assertFalse($audience['error'], $audience['text']);
        $this->assertSame(2, $audience['data']['total']);
        $this->assertSame([MARKETING_SUBSCRIBER_2], array_column($audience['data']['recipients'], 'subscriber_id'));
        $this->assertSame(0, TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')->find()->count());
    }

    /**
     * @return void
     */
    public function testCampaignCopyArchiveAndDraftDeletion(): void
    {
        $table = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $id = ['id' => MARKETING_CAMPAIGN_1];
        $this->assertTrue($this->callTool('archive_marketing_campaign', $id)['error']);
        $table->updateAll([
            'status' => 'sent', 'scheduled' => '2025-01-01 10:00:00', 'template_body' => 'Frozen {{content}}',
        ], $id);
        $this->assertTrue($this->callTool('delete_marketing_campaign', $id + ['dry_run' => false])['error']);
        $preview = $this->callTool('preview_marketing_campaign', $id);
        $this->assertStringContainsString('Frozen', $preview['data']['html']);
        $draft = $this->callTool('duplicate_marketing_campaign', $id + ['name' => 'New copy', 'dry_run' => false]);
        $this->assertFalse($draft['error'], $draft['text']);
        $copy = $draft['data']['result'];
        $this->assertSame('draft', $copy['status']);
        $this->assertSame(['news'], $copy['tags']);
        $this->assertSame('New copy', $copy['name']);
        $this->assertNull($copy['scheduled']);
        $this->assertNull($table->get($copy['id'])->template_body);
        $page = $this->callTool('list_marketing_campaigns', ['limit' => 1, 'offset' => 1]);
        $this->assertSame(2, $page['data']['total']);
        $this->assertSame(1, $page['data']['count']);
        $this->assertFalse($this->callTool('archive_marketing_campaign', $id)['error']);
        $this->assertNull($table->get(MARKETING_CAMPAIGN_1)->archived);
        $this->callTool('archive_marketing_campaign', $id + ['dry_run' => false]);
        $archive = $this->callTool('list_marketing_campaigns', ['archived' => true]);
        $this->assertSame([MARKETING_CAMPAIGN_1], array_column($archive['data']['campaigns'], 'id'));
        $this->callTool('delete_marketing_campaign', ['id' => $copy['id']]);
        $this->assertTrue($table->exists(['id' => $copy['id']]));
        $this->callTool('delete_marketing_campaign', ['id' => $copy['id'], 'dry_run' => false]);
        $this->assertFalse($table->exists(['id' => $copy['id']]));
    }

    /**
     * @return void
     */
    public function testImportAndBulkChanges(): void
    {
        $table = TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers');
        $consent = ['consent_source' => 'Event signup', 'consent_at' => '2025-03-10 14:30'];
        $csv = ['csv' => "email;name;tags\neva@example.com;Eva;event\ndana@example.com;;event"];
        $this->assertTrue($this->callTool('import_marketing_subscribers', $csv)['error']);
        $this->assertTrue($this->callTool('import_marketing_subscribers', [
            'consent_at' => '2099-12-01 10:00',
        ] + $consent + $csv)['error']);
        $dry = $this->callTool('import_marketing_subscribers', $consent + $csv);
        $this->assertFalse($dry['error'], $dry['text']);
        $this->assertSame(1, $dry['data']['result']['added']);
        $this->assertFalse($table->exists(['email' => 'eva@example.com']));
        $this->callTool('import_marketing_subscribers', $consent + $csv + ['dry_run' => false]);
        $this->assertSame('unsubscribed', $table->get(MARKETING_SUBSCRIBER_4)->status);
        $this->assertNull($table->get(MARKETING_SUBSCRIBER_4)->consent_at);
        $eva = $table->find()->where(['email' => 'eva@example.com'])->firstOrFail();
        $this->assertSame('Event signup', $eva->consent_source);
        $this->assertTrue($this->callTool('update_marketing_subscriber', [
            'id' => $eva->id, 'email' => 'another@example.com', 'dry_run' => false,
        ])['error']);
        $this->assertTrue($this->callTool('update_marketing_subscriber', [
            'id' => $eva->id, 'consent_source' => '', 'consent_at' => '', 'dry_run' => false,
        ])['error']);
        $changed = $this->callTool('update_marketing_subscriber', [
            'id' => $eva->id, 'email' => 'another@example.com', 'dry_run' => false,
        ] + $consent);
        $this->assertFalse($changed['error'], $changed['text']);
        $this->assertSame($consent['consent_at'], $changed['data']['result']['consent_at']);
        $this->assertSame($consent['consent_source'], $changed['data']['result']['consent_source']);
        $crm = $this->callTool('import_marketing_subscribers', [
            'contact_ids' => [COMPANY_FIRST], 'tags' => 'crm', 'dry_run' => false,
        ] + $consent);
        $this->assertFalse($crm['error'], $crm['text']);
        $this->assertTrue($table->exists(['contact_id' => COMPANY_FIRST, 'email' => 'info@arhim.si']));
        $bulk = ['ids' => [$eva->id, MARKETING_SUBSCRIBER_4], 'action' => 'unsubscribe'];
        $result = $this->callTool('bulk_marketing_subscribers', $bulk);
        $this->assertFalse($result['error'], $result['text']);
        $this->assertSame(1, $result['data']['result']['changed']);
        $this->assertSame('subscribed', $table->get($eva->id)->status);
        $this->callTool('bulk_marketing_subscribers', $bulk + ['dry_run' => false]);
        $this->assertSame('unsubscribed', $table->get($eva->id)->status);
        $this->assertTrue($this->callTool('bulk_marketing_subscribers', ['action' => 'subscribe'] + $bulk)['error']);
        $this->assertTrue($this->callTool('bulk_marketing_subscribers', ['ids' => []] + $bulk)['error']);
        $this->assertTrue($this->callTool('bulk_marketing_subscribers', [
            'ids' => array_fill(0, 201, $eva->id),
        ] + $bulk)['error']);
        $this->callTool('bulk_marketing_subscribers', ['ids' => [$eva->id], 'action' => 'delete', 'dry_run' => false]);
        $this->assertFalse($table->exists(['id' => $eva->id]));
    }

    /**
     * @return void
     */
    public function testCompanyBoundaries(): void
    {
        $tables = TableRegistry::getTableLocator();
        $foreign = ['owner_id' => '00000000-0000-0000-0000-000000000099'];
        $tables->get('Marketing.MarketingTemplates')->updateAll($foreign, ['id' => MARKETING_TEMPLATE_1]);
        $tables->get('Marketing.MarketingProviders')->updateAll($foreign, ['id' => MARKETING_PROVIDER_1]);
        $subscribers = $tables->get('Marketing.MarketingSubscribers');
        $subscribers->updateAll($foreign, ['id' => MARKETING_SUBSCRIBER_2]);
        $this->assertTrue($this->callTool('get_marketing_provider', ['id' => MARKETING_PROVIDER_1])['error']);
        $this->assertTrue($this->callTool('get_marketing_template', ['id' => MARKETING_TEMPLATE_1])['error']);
        $this->assertTrue($this->callTool('update_marketing_template', [
            'id' => MARKETING_TEMPLATE_1, 'title' => 'Other', 'dry_run' => false,
        ])['error']);
        $this->assertTrue($this->callTool('preview_marketing_campaign', ['id' => MARKETING_CAMPAIGN_1])['error']);
        $this->assertTrue($this->callTool('bulk_marketing_subscribers', [
            'ids' => [MARKETING_SUBSCRIBER_1, MARKETING_SUBSCRIBER_2], 'action' => 'delete', 'dry_run' => false,
        ])['error']);
        $this->assertSame(4, $subscribers->find()->count());
        $tables->get('Marketing.MarketingCampaigns')->updateAll($foreign, ['id' => MARKETING_CAMPAIGN_1]);
        $this->assertTrue($this->callTool('duplicate_marketing_campaign', ['id' => MARKETING_CAMPAIGN_1])['error']);
        $this->assertTrue($this->callTool('delete_marketing_campaign', [
            'id' => MARKETING_CAMPAIGN_1, 'dry_run' => false,
        ])['error']);
        $this->assertTrue($this->callTool('import_marketing_subscribers', [
            'contact_ids' => ['49a90cfe-fda4-49ca-b7ec-ca50783b5a43'], 'consent_source' => 'Form',
            'consent_at' => '2025-03-10 14:30', 'dry_run' => false,
        ])['error']);
    }

    /**
     * @return void
     */
    public function testProviderUsageAndClicks(): void
    {
        $tables = TableRegistry::getTableLocator();
        $campaign = $tables->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1);
        (new CampaignSender())->start($campaign);
        $messages = $tables->get('Marketing.MarketingMessages');
        $message = $messages->find()->where(['subscriber_id' => MARKETING_SUBSCRIBER_1])->firstOrFail();
        $messages->updateAll([
            'status' => 'unknown', 'claimed_at' => DateTime::now(), 'provider_id' => MARKETING_PROVIDER_1,
        ], ['id' => $message->id]);
        $provider = $this->callTool('get_marketing_provider', ['id' => MARKETING_PROVIDER_1]);
        $this->assertFalse($provider['error'], $provider['text']);
        $this->assertSame(1, $provider['data']['used_hour']);
        $this->assertSame(2, $provider['data']['remaining_day']);
        $this->assertArrayNotHasKey('settings', $provider['data']);
        $this->assertStringNotContainsString('secret-token-1', $provider['text']);
        $detail = $this->callTool('get_marketing_campaign', ['id' => MARKETING_CAMPAIGN_1]);
        $link = $detail['data']['links'][0]['id'];
        $clicks = $tables->get('Marketing.MarketingClicks');
        $other = $messages->find()->where(['subscriber_id' => MARKETING_SUBSCRIBER_2])->firstOrFail();
        $clicks->saveOrFail($clicks->newEntity([
            'campaign_id' => MARKETING_CAMPAIGN_1, 'link_id' => $link, 'message_id' => $other->id,
            'user_agent' => 'python-requests/2.34.2',
        ]));
        foreach ([1, 2] as $i) {
            $clicks->saveOrFail($clicks->newEntity([
                'campaign_id' => MARKETING_CAMPAIGN_1, 'link_id' => $link, 'message_id' => $message->id,
            ]));
        }
        $result = $this->callTool('list_marketing_campaign_recipients', [
            'campaign_id' => MARKETING_CAMPAIGN_1, 'link_id' => $link,
        ]);
        $this->assertFalse($result['error'], $result['text']);
        $this->assertSame(1, $result['data']['total']);
        $this->assertSame($message->id, $result['data']['recipients'][0]['message_id']);
        $this->assertSame('unknown', $result['data']['recipients'][0]['status']);
        $detail = $this->callTool('get_marketing_campaign', ['id' => MARKETING_CAMPAIGN_1]);
        $this->assertSame(1, $detail['data']['links'][0]['bot_clicks']);
        $this->assertSame(2, $detail['data']['links'][0]['clicks']);
    }
}
