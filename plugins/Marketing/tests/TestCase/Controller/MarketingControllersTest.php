<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Controller;

use App\Policy\AttachmentPolicy;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Cake\Utility\Text;
use Laminas\Diactoros\UploadedFile;
use Marketing\Lib\CampaignSender;
use Marketing\Lib\Feedback;
use Marketing\Lib\Sender\SenderFactory;
use Marketing\Lib\Tracking;
use Marketing\Model\Entity\MarketingProvider;
use Marketing\Test\TestSuite\FakeSender;
use Marketing\Test\TestSuite\SignedSnsTrait;

/**
 * Admin pages, public tracking links and provider notifications.
 */
class MarketingControllersTest extends TestCase
{
    use IntegrationTestTrait;
    use SignedSnsTrait;

    /**
     * @var array<string>
     */
    protected array $fixtures = [
        'app.Users',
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

    private FakeSender $sender;

    private string $uploadFolder;

    private ?string $testUploads = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->uploadFolder = Configure::read('App.uploadFolder');
        $this->sender = new FakeSender();
        SenderFactory::$overrides = [MARKETING_PROVIDER_1 => $this->sender];
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        SenderFactory::$overrides = [];
        $root = $this->testUploads;
        if ($root && is_dir($root . 'MarketingCampaign')) {
            foreach (glob($root . 'MarketingCampaign' . DS . '*') as $path) {
                unlink($path);
            }
            rmdir($root . 'MarketingCampaign');
        }
        if ($root && is_dir($root)) {
            rmdir($root);
        }
        Configure::write('App.uploadFolder', $this->uploadFolder);
        parent::tearDown();
    }

    /**
     * @param string $userId User.
     * @return void
     */
    private function login(string $userId = USER_ADMIN): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get($userId)]);
        $this->enableCsrfToken();
        $this->enableSecurityToken();
    }

    /**
     * @return void
     */
    public function testPagesForAdmins(): void
    {
        $this->login();
        foreach (
            [
            '/marketing', '/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1,
            '/marketing/campaigns/edit/' . MARKETING_CAMPAIGN_1, '/marketing/campaigns/edit',
            '/marketing/subscribers', '/marketing/subscribers?q=' . urlencode('tag:news status:subscribed sort:name ana'),
            '/marketing/subscribers?q=status:inactive', '/marketing/campaigns?q=status:finished',
            '/marketing/campaigns?q=' . urlencode('status:active sort:name News'), '/marketing/campaigns?archive=1',
            '/marketing/templates?q=x', '/marketing/providers?q=SES', '/marketing/tags', '/marketing/tags/edit',
            '/marketing/subscribers/edit/' . MARKETING_SUBSCRIBER_1, '/marketing/subscribers/import',
            '/marketing/templates', '/marketing/templates/edit/' . MARKETING_TEMPLATE_1,
            '/marketing/templates/preview/' . MARKETING_TEMPLATE_1,
            '/marketing/campaigns/preview/' . MARKETING_CAMPAIGN_1,
            '/marketing/providers', '/marketing/providers/edit/' . MARKETING_PROVIDER_1,
            '/marketing/providers/edit?kind=mailgun',
            ] as $url
        ) {
            $this->get($url);
            $this->assertResponseOk($url);
            if (str_contains($url, '/edit')) {
                $this->assertResponseContains('type="submit" value="' . __d('marketing', 'Save') . '"', $url);
            } elseif ($url === '/marketing/subscribers/import') {
                $this->assertResponseContains('type="submit" value="' . __d('marketing', 'Import') . '"', $url);
            }
        }
    }

    /**
     * @return void
     */
    public function testNoAccessForOthers(): void
    {
        $this->login(USER_COMMON);
        $this->get('/marketing/dashboard');
        $this->assertResponseCode(403);
        $this->get('/marketing/campaigns');
        $this->assertResponseCode(403);
        $this->get('/marketing/tags');
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testDashboardComparison(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $campaigns = $tables->get('Marketing.MarketingCampaigns');
        $messages = $tables->get('Marketing.MarketingMessages');
        $sender = new CampaignSender();
        $sender->start($campaigns->get(MARKETING_CAMPAIGN_1));
        $sender->run(10);
        $messages->updateAll(['clicks' => 3, 'unsubscribed_at' => DateTime::now()], ['email' => 'ana@example.com']);
        $messages->updateAll(['status' => 'bounced'], ['email' => 'bojan@example.com']);
        $this->post('/marketing/campaigns/duplicate/' . MARKETING_CAMPAIGN_1);
        $copy = $campaigns->find()->where(['status' => 'draft'])->firstOrFail();
        $sender->start($copy);
        $campaigns->updateAll([
            'name' => 'No tracking', 'track_clicks' => false, 'started' => DateTime::now()->subDays(100),
        ], ['id' => $copy->id]);
        $messages->updateAll(['status' => 'sent'], ['campaign_id' => $copy->id]);
        $this->get('/marketing/dashboard?sort=clicked');
        $this->assertResponseOk();
        $this->assertResponseContains('No tracking');
        $this->assertResponseContains('December news');
        $totals = $this->viewVariable('totals');
        $this->assertSame(4, $totals['sent']);
        $this->assertSame(1, $totals['clicked']);
        $this->assertSame(50.0, (float)$totals['rates']['clicked']);
        $this->assertSame(25.0, (float)$totals['rates']['bounced']);
        $this->assertSame(25.0, (float)$totals['rates']['unsubscribed']);
        $this->get('/marketing/dashboard?days=30');
        $this->assertResponseOk();
        $this->assertResponseNotContains('No tracking');
        $this->assertSame(2, $this->viewVariable('totals')['sent']);
        $this->get('/marketing/dashboard?campaigns[]=' . $copy->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('December news');
        $this->assertNull($this->viewVariable('totals')['rates']['clicked']);
        $campaigns->updateAll(['owner_id' => Text::uuid()], ['id' => $copy->id]);
        $this->get('/marketing/dashboard?days=0');
        $this->assertResponseNotContains('No tracking');
        $this->assertSame(2, $this->viewVariable('totals')['sent']);
    }

    /**
     * @return void
     */
    public function testManageTags(): void
    {
        $this->login();
        $tags = TableRegistry::getTableLocator()->get('Marketing.MarketingTags');
        $this->post('/marketing/tags/edit', ['name' => ' Partner ', 'color' => '#135abc']);
        $this->assertRedirect();
        $tag = $tags->find()->where(['name' => 'partner', 'owner_id' => COMPANY_FIRST])->firstOrFail();
        $this->get('/marketing/tags?q=PARTNER');
        $this->assertResponseContains('#135abc');
        $this->assertResponseContains('>edit</i>');
        $this->assertResponseContains('action="/marketing/tags/delete/' . $tag->id . '"');
        $this->get('/marketing/tags/edit/' . $tag->id);
        $this->assertResponseOk();
        $this->post('/marketing/tags/edit/' . $tag->id, ['name' => 'Client']);
        $this->assertSame('client', $tags->get($tag->id)->name);
        $this->post('/marketing/tags/delete/' . $tag->id);
        $this->assertFalse($tags->exists(['id' => $tag->id]));
        $news = $tags->find()->where(['name' => 'news'])->firstOrFail();
        $this->get('/marketing/tags?q=news');
        $this->assertResponseContains('>edit</i>');
        $this->assertResponseNotContains('/marketing/tags/delete/' . $news->id);
        $this->post('/marketing/tags/delete/' . $news->id);
        $this->assertTrue($tags->exists(['id' => $news->id]));
    }

    /**
     * @return void
     */
    public function testTagLinksPersistAndCascade(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $subscribers = $tables->get('Marketing.MarketingSubscribers');
        $edit = '/marketing/subscribers/edit/' . MARKETING_SUBSCRIBER_1;
        $this->get($edit);
        $this->assertResponseContains('data-tag="vip"');
        $this->assertResponseContains('id="marketing-tag-names"');
        $this->post($edit, ['tags' => 'VIP, vip, Special']);
        $this->assertRedirect();
        $get = fn() => $subscribers->get(MARKETING_SUBSCRIBER_1, contain: ['MarketingTags'])->tagList();
        $this->assertSame(['special', 'vip'], $get());
        $this->post($edit, ['name' => 'New name']);
        $this->assertSame(['special', 'vip'], $get());
        $this->post($edit, ['tags' => '']);
        $this->assertSame([], $get());
        $subscribers->bulk(COMPANY_FIRST, [MARKETING_SUBSCRIBER_2], 'delete');
        $this->assertSame(['news' => 1, 'special' => 0, 'vip' => 1], $subscribers->tagCounts(COMPANY_FIRST));
        $this->assertSame(
            ['news' => 0, 'special' => 0, 'vip' => 1],
            $subscribers->tagCounts(COMPANY_FIRST, 'subscribed'),
        );
    }

    /**
     * @return void
     */
    public function testCampaignMenuAndTestDialog(): void
    {
        $this->login();
        $this->get('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1);
        $this->assertResponseOk();
        $this->assertResponseRegExp(
            '~<nav\b.*?/campaigns/duplicate/.*?/campaigns/delete/.*?/campaigns/test/.*?/campaigns/start/.*?</nav>~s',
        );
        $this->assertResponseNotContains('name="email"');
        $this->assertResponseContains('$(".campaign-test").modalPopup(');

        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/marketing/campaigns/test/' . MARKETING_CAMPAIGN_1);
        $this->assertResponseOk();
        $this->assertResponseNotContains('<nav');
        $this->assertResponseContains('name="email"');
        $this->assertResponseContains('value="admin@arhim.si"');
        $this->assertResponseContains('action="/marketing/campaigns/test/' . MARKETING_CAMPAIGN_1 . '"');
        $this->assertCount(0, $this->sender->sent);
    }

    /**
     * @return void
     */
    public function testSendingPanel(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $campaign = $tables->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1);
        (new CampaignSender())->start($campaign);
        $messages = $tables->get('Marketing.MarketingMessages');
        $messages->updateAll(['status' => 'sent'], ['subscriber_id' => MARKETING_SUBSCRIBER_1]);
        $messages->updateAll(['status' => 'processing'], ['subscriber_id' => MARKETING_SUBSCRIBER_2]);

        $url = '/marketing/campaigns/view/' . $campaign->id;
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseRegExp(
            '~id="campaign-sending".*?/campaigns/pause/.*?/campaigns/cancel/.*?role="progressbar".*?News {{name}}~s',
        );
        $this->assertResponseContains('aria-valuenow="1" aria-valuemax="2"');
        $this->assertResponseContains('<strong>1 / 2</strong>');
        $this->assertResponseContains('id="campaign-preview"');

        $messages->updateAll(['status' => 'failed'], ['subscriber_id' => MARKETING_SUBSCRIBER_2]);
        $this->get($url);
        $this->assertResponseContains('aria-valuenow="2" aria-valuemax="2"');
        $this->assertResponseContains('<strong>1 / 2</strong>');
        $this->assertResponseContains('<strong>0</strong>');

        $this->post('/marketing/campaigns/pause/' . $campaign->id);
        $this->get($url);
        $this->assertResponseNotContains('id="campaign-sending"');
        $this->assertResponseContains('/campaigns/resume/');
    }

    /**
     * @return void
     */
    public function testLegacyDeliveryReason(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $messages = $tables->get('Marketing.MarketingMessages');
        $subscribers = $tables->get('Marketing.MarketingSubscribers');
        $message = $messages->saveOrFail($messages->newEntity([
            'campaign_id' => MARKETING_CAMPAIGN_1,
            'subscriber_id' => MARKETING_SUBSCRIBER_1,
            'email' => 'ana@example.com',
            'status' => 'bounced',
        ]));
        $subscriber = ['id' => MARKETING_SUBSCRIBER_1];
        $subscribers->updateAll([
            'status' => 'bounced', 'status_reason' => 'SES bounce smtp; 550 <ana@example.com> User unknown',
        ], $subscriber);
        $url = '/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1;
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains(__d('marketing', 'Subscriber status reason'));
        $this->assertResponseContains('550 &lt;ana@example.com&gt; User unknown');
        $this->assertNull($messages->get($message->id)->error);

        $messages->updateAll(['error' => 'Original report'], ['id' => $message->id]);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->get($url . '?email=ana');
        $this->assertResponseContains('data-error="Original report"');
        $this->assertResponseNotContains('User unknown');

        $messages->updateAll(['error' => null], ['id' => $message->id]);
        $subscribers->updateAll(['email' => 'changed@example.com'], $subscriber);
        $this->get($url);
        $this->assertResponseContains(__d('marketing', 'No error message available.'));
        $this->assertResponseNotContains('User unknown');
        $subscribers->updateAll(['email' => 'ana@example.com', 'status' => 'complained'], $subscriber);
        $this->get($url);
        $this->assertResponseNotContains('User unknown');
    }

    /**
     * @return void
     */
    public function testDeliveryProblemPages(): void
    {
        $this->login();
        $messages = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages');
        for ($i = 1; $i <= 21; $i++) {
            $messages->saveOrFail($messages->newEntity([
                'campaign_id' => MARKETING_CAMPAIGN_1,
                'email' => "failed$i@example.com",
                'status' => 'failed',
                'error' => $i === 21 ? 'Rejected <550>' : null,
                'modified' => sprintf('2026-12-01 10:00:%02d', $i),
            ]));
        }
        $url = '/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1;
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseRegExp('~<thead>.*?type="search" name="email".*?</thead>~s');
        $this->assertResponseRegExp('~<tfoot>.*?page=2#campaign-errors.*?</tfoot>~s');
        $this->assertResponseContains('1–10 / 21');
        $this->assertResponseContains('data-error="Rejected &lt;550&gt;"');
        $this->assertResponseContains('id="delivery-dialog"');
        $this->assertSame(10, substr_count((string)$this->_response->getBody(), 'aria-haspopup="dialog"'));
        $this->assertResponseContains('failed20@example.com</td>');
        $this->assertResponseNotContains('failed11@example.com');
        $this->get($url . '?page=2');
        $this->assertResponseOk();
        $this->assertResponseContains('failed11@example.com');
        $this->assertResponseNotContains('failed21@example.com');

        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        $this->configRequest($ajax);
        $this->get($url . '?email=failed1&limit=100');
        $this->assertResponseOk();
        $this->assertResponseContains('id="delivery-problems"');
        $this->assertResponseNotContains('id="campaign-preview"');
        $this->assertResponseNotContains('id="delivery-dialog"');
        $this->assertResponseContains('1–10 / 11');
        $this->assertResponseContains('email=failed1&amp;page=2#campaign-errors');
        $this->assertResponseContains('failed19@example.com');
        $this->assertResponseNotContains('failed20@example.com');
        $this->configRequest($ajax);
        $this->get($url . '?email=failed1&page=2');
        $this->assertResponseOk();
        $this->assertResponseContains('failed1@example.com');
        $this->assertResponseContains('11–11 / 11');
        $this->configRequest($ajax);
        $this->get($url . '?email=%25');
        $this->assertResponseOk();
        $this->assertResponseContains(__d('marketing', 'No delivery problems found.'));
        $this->assertResponseNotContains('failed1@example.com');
    }

    /**
     * @return void
     */
    public function testLinkClickers(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $campaign = $tables->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1);
        (new CampaignSender())->start($campaign);
        $messages = $tables->get('Marketing.MarketingMessages')->find()->all()->combine('subscriber_id', 'id')->toArray();
        [$first, $second] = $tables->get('Marketing.MarketingLinks')->find()->all()->toList();
        $longUrl = 'https://example.com/marketing/news/2026/december/products/our-latest-offer';
        $tables->get('Marketing.MarketingLinks')->updateAll(['url' => $longUrl], ['id' => $first->id]);
        $url = '/marketing/campaigns/clickers/' . $campaign->id . '/';
        $this->get('/marketing/campaigns/view/' . $campaign->id);
        $this->assertResponseContains('href="' . $longUrl . '"');
        $this->assertResponseContains('title="' . $longUrl . '"');
        $this->assertResponseContains('>…' . mb_substr($longUrl, -40) . '</a>');
        $this->assertResponseContains($url . $first->id);
        $this->assertResponseContains($url . $second->id);
        $this->get($url . $second->id);
        $this->assertResponseContains(__d('marketing', 'No subscribers found.'));

        $click = Tracking::clickUrl($messages[MARKETING_SUBSCRIBER_1], $first->id);
        $this->get(parse_url($click, PHP_URL_PATH));
        $this->get(parse_url($click, PHP_URL_PATH));
        $this->get(parse_url(Tracking::clickUrl($messages[MARKETING_SUBSCRIBER_2], $second->id), PHP_URL_PATH));
        $this->get($url . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('/marketing/subscribers/view/' . MARKETING_SUBSCRIBER_1);
        $this->assertSame(1, substr_count((string)$this->_response->getBody(), 'ana@example.com'));
        $this->assertResponseNotContains('bojan@example.com');
        $this->get($url . MARKETING_CAMPAIGN_1);
        $this->assertResponseCode(404);
    }

    /**
     * @return void
     */
    public function testBotFilteringAndLaterRealClick(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $campaign = $tables->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1);
        (new CampaignSender())->start($campaign);
        $clicks = $tables->get('Marketing.MarketingClicks');
        $messages = $tables->get('Marketing.MarketingMessages');
        $links = $tables->get('Marketing.MarketingLinks');
        $first = $links->find()->firstOrFail();
        $ana = $messages->find()->where(['subscriber_id' => MARKETING_SUBSCRIBER_1])->firstOrFail();
        $url = parse_url(Tracking::clickUrl($ana->id, $first->id), PHP_URL_PATH);
        $this->configRequest(['headers' => ['User-Agent' => 'python-requests/2.34.2']]);
        $this->get($url);
        $this->assertRedirect($first->url);
        $this->assertSame(0, $links->get($first->id)->unique_clicks);
        $this->assertSame(1, $links->get($first->id)->bot_clicks);

        foreach ($messages->find() as $message) {
            foreach ($links->find() as $link) {
                $this->configRequest(['headers' => ['User-Agent' => 'Example Browser/113']]);
                $this->get(parse_url(Tracking::clickUrl($message->id, $link->id), PHP_URL_PATH));
                $this->assertRedirect();
            }
        }
        $this->get('/marketing/dashboard');
        $this->assertResponseOk();
        $this->assertSame(0, $messages->get($ana->id)->clicks);
        $this->get('/marketing/subscribers/view/' . MARKETING_SUBSCRIBER_1);
        $this->assertResponseOk();
        $this->assertResponseNotContains('class="event-click"');
        $this->post('/marketing/campaigns/tag-clickers/' . $campaign->id, ['name' => 'robots']);
        $this->assertFalse($tables->get('Marketing.MarketingTags')->exists(['name' => 'robots']));
        $this->assertSame(4, $clicks->find()->where(['bot_reason' => 'repeated_scan'])->count());
        $this->assertSame(0, $messages->get($ana->id)->clicks);
        $this->assertSame(0, $links->get($first->id)->unique_clicks);
        $this->assertSame(3, $links->get($first->id)->bot_clicks);
        $list = '/marketing/campaigns/clickers/' . $campaign->id . '/' . $first->id;
        $this->get($list);
        $this->assertResponseNotContains('ana@example.com');
        $this->get($list . '?bots=1');
        $this->assertResponseContains('ana@example.com');

        $this->configRequest(['headers' => ['User-Agent' => 'Mobile Browser/159']]);
        $this->get($url);
        $this->assertSame(1, $links->get($first->id)->unique_clicks);
        $this->assertSame(1, $clicks->analyzeCampaigns());
        $this->assertSame(0, $clicks->analyzeCampaigns());
        $this->assertSame(1, $clicks->analyzeCampaigns(all: true));
        $this->assertSame(6, $clicks->find()->count());
        $this->assertSame(1, $messages->get($ana->id)->clicks);
        $this->assertSame(1, $links->get($first->id)->clicks);
        $this->assertSame(1, $links->get($first->id)->unique_clicks);
        $this->get($list);
        $this->assertResponseContains('ana@example.com');
        $this->assertResponseNotContains('bojan@example.com');
    }

    /**
     * @return void
     */
    public function testTagClickers(): void
    {
        $tables = TableRegistry::getTableLocator();
        $campaigns = $tables->get('Marketing.MarketingCampaigns');
        $tags = $tables->get('Marketing.MarketingTags');
        $subscribers = $tables->get('Marketing.MarketingSubscribers');
        (new CampaignSender())->start($campaigns->get(MARKETING_CAMPAIGN_1));
        $messages = $tables->get('Marketing.MarketingMessages')->find()->all()->combine('subscriber_id', 'id')->toArray();
        $url = '/marketing/campaigns/tag-clickers/' . MARKETING_CAMPAIGN_1;
        $this->login();
        $this->post($url, ['name' => 'empty']);
        $this->assertFalse($tags->exists(['name' => 'empty']));

        foreach ($tables->get('Marketing.MarketingLinks')->find() as $link) {
            $click = Tracking::clickUrl($messages[MARKETING_SUBSCRIBER_1], $link->id);
            $this->get(parse_url($click, PHP_URL_PATH));
            $this->assertRedirect();
        }
        $unsubscribe = Tracking::unsubscribeUrl($messages[MARKETING_SUBSCRIBER_2]);
        $this->post(parse_url($unsubscribe, PHP_URL_PATH), ['List-Unsubscribe' => 'One-Click']);
        $this->get('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1);
        $this->assertResponseContains($url);
        $this->assertResponseContains('$(".campaign-tag-clickers").modalPopup(');

        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        $this->configRequest($ajax);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseNotContains('<nav');
        $this->assertResponseContains('name="name"');
        $this->assertResponseContains('action="' . $url . '"');

        $this->configRequest($ajax);
        $this->post($url, ['name' => ' Interested ']);
        $this->assertResponseOk();
        $this->assertResponseEquals('{"count":1}');
        $first = $subscribers->get(MARKETING_SUBSCRIBER_1, contain: ['MarketingTags']);
        $this->assertSame(['interested', 'news'], $first->tagList());
        $second = $subscribers->get(MARKETING_SUBSCRIBER_2, contain: ['MarketingTags']);
        $this->assertSame(['news', 'vip'], $second->tagList());
        $this->assertSame('unsubscribed', $second->status);

        $this->post($url, ['name' => 'VIP']);
        $this->assertResponseContains('name="name"');
        $first = $subscribers->get(MARKETING_SUBSCRIBER_1, contain: ['MarketingTags']);
        $this->assertSame(['interested', 'news'], $first->tagList());
        $campaigns->updateAll(['owner_id' => MARKETING_SUBSCRIBER_1], ['id' => MARKETING_CAMPAIGN_1]);
        $this->post($url, ['name' => 'foreign']);
        $this->assertResponseCode(404);
        $this->assertFalse($tags->exists(['name' => 'foreign']));
    }

    /**
     * @return void
     */
    public function testCampaignEditProviderChoices(): void
    {
        $this->login();
        $providers = TableRegistry::getTableLocator()->get('Marketing.MarketingProviders');
        $url = '/marketing/campaigns/edit/' . MARKETING_CAMPAIGN_1;
        $this->get($url);
        $this->assertResponseContains('name="provider_id"');
        $this->assertResponseContains('id="marketing-html"');
        $this->assertResponseNotContains('for="marketing-html"');
        $providers->updateAll(['is_default' => true], ['id' => MARKETING_PROVIDER_1]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseNotContains('name="provider_id"');
        $providers->updateAll(['active' => false], ['id' => MARKETING_PROVIDER_1]);
        $this->get('/marketing/campaigns/edit');
        $this->assertResponseOk();
        $this->assertResponseNotContains('name="provider_id"');
    }

    /**
     * @return void
     */
    public function testMarketingEditorsAndFilteredFormSubmissions(): void
    {
        $this->login();
        $templateUrl = '/marketing/templates/edit/' . MARKETING_TEMPLATE_1;
        $campaignUrl = '/marketing/campaigns/edit/' . MARKETING_CAMPAIGN_1;
        foreach ([$templateUrl, $campaignUrl] as $url) {
            $this->get($url);
            $this->assertResponseOk();
            $this->assertResponseContains('tiptap.bundle.min.js');
            $this->assertResponseContains('tiptap-init.js');
            $this->assertResponseContains('data-command="cellProperties"');
            $this->assertResponseContains('data-command="tableProperties"');
            $this->assertResponseContains('data-for="link image"');
        }

        $this->post($templateUrl, [
            'body' => '<div class="wrap" onclick="bad()">{{content}}'
                . '<a href="{{unsubscribe_url}}">Odjava</a></div>',
        ]);
        $this->assertRedirect();
        $templates = TableRegistry::getTableLocator()->get('Marketing.MarketingTemplates');
        $this->assertSame(
            '<div class="wrap">{{content}}<a href="{{unsubscribe_url}}">Odjava</a></div>',
            $templates->get(MARKETING_TEMPLATE_1)->body,
        );
        $this->post($campaignUrl, [
            'content' => '<p style="text-align:right" onclick="bad()">Hello {{name}}</p><script>bad()</script>',
        ]);
        $this->assertRedirect();
        $campaigns = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $this->assertSame(
            '<p style="text-align:right;">Hello {{name}}</p>',
            $campaigns->get(MARKETING_CAMPAIGN_1)->content,
        );
    }

    /**
     * @return void
     */
    public function testTestLinksRedirectWithoutCampaignStatistics(): void
    {
        $tables = TableRegistry::getTableLocator();
        $campaign = $tables->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1);
        $sender = new CampaignSender();
        $sender->sendTest($campaign, 'test@example.com');
        $url = Tracking::testClickUrl('https://example.com/a?x=1&y=2');
        $this->assertStringContainsString($url, $this->sender->sent[0]->html);
        $this->assertStringContainsString($url, $this->sender->sent[0]->text);
        $this->assertStringContainsString('href="mailto:info@example.com"', $this->sender->sent[0]->html);
        $path = (string)parse_url($url, PHP_URL_PATH);
        $this->get($path);
        $this->assertRedirect('https://example.com/a?x=1&y=2');
        $this->get($path . 'x');
        $this->assertResponseCode(404);

        $unsubscribe = Tracking::unsubscribeUrl(Tracking::TEST_MESSAGE);
        $this->assertSame('<' . $unsubscribe . '>', $this->sender->sent[0]->headers['List-Unsubscribe']);
        $this->assertStringContainsString($unsubscribe, $this->sender->sent[0]->html);
        $path = (string)parse_url($unsubscribe, PHP_URL_PATH);
        $this->get($path);
        $this->assertResponseOk();
        $this->assertResponseNotContains('<form');
        $this->post($path, ['List-Unsubscribe' => 'One-Click']);
        $this->assertResponseOk();
        $this->get($path . 'x');
        $this->assertResponseCode(404);
        $this->assertSame(0, $tables->get('Marketing.MarketingSubscribers')->find()
            ->where(['status_reason IN' => ['one-click', 'link']])->count());
        foreach (['MarketingMessages', 'MarketingLinks', 'MarketingClicks'] as $table) {
            $this->assertSame(0, $tables->get('Marketing.' . $table)->find()->count());
        }

        $campaign->track_clicks = false;
        $sender->sendTest($campaign, 'test@example.com');
        $this->assertStringNotContainsString('/marketing/t/c/', $this->sender->sent[1]->html);
    }

    /**
     * @param string $url Campaign image URL.
     * @param string $expected Expected image bytes.
     * @return void
     */
    private function assertCampaignImage(string $url, string $expected): void
    {
        $this->get($url);
        $body = $this->_response->getBody();
        try {
            $this->assertResponseOk();
            $this->assertSame($expected, (string)$body);
        } finally {
            // Windows keeps the upload directory in use while the file stream is open.
            $body->close();
        }
    }

    /**
     * @return void
     */
    public function testUploadBeforeSavingCampaign(): void
    {
        $this->testUploads = TMP . 'marketing-' . Text::uuid() . DS;
        mkdir($this->testUploads);
        Configure::write('App.uploadFolder', $this->testUploads);
        $this->login();
        $this->get('/marketing/campaigns/edit');
        $this->assertResponseContains('data-command="attachment"');
        $this->assertResponseContains('id="campaign-files" hidden');
        $this->assertResponseNotContains('id="campaign-width"');
        $this->assertResponseContains('data-documents=".pdf,.docx,.xlsx,.pptx"');
        $this->assertResponseContains('data-images=".jpg,.jpeg,.png,.gif"');
        $this->assertResponseRegExp('~<form[^>]+id="campaign-upload"[^>]*>.*?name="_Token\[fields\]".*?</form>~s');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $file = function (string $name, string $data): UploadedFile {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $data);
            rewind($stream);

            return new UploadedFile($stream, strlen($data), UPLOAD_ERR_OK, $name, 'application/octet-stream');
        };
        $pdf = "%PDF-1.7\n%%EOF";
        $upload = '/marketing/campaigns/upload';
        $this->post($upload, ['kind' => 'image', 'uploads' => [$file('info.pdf', $pdf)]]);
        $this->assertResponseCode(422);
        $this->post($upload, ['kind' => 'attachment', 'uploads' => [$file('cover.png', $png)]]);
        $this->assertResponseCode(422);
        $this->post($upload, ['kind' => 'image', 'uploads' => [$file('one.png', $png), $file('two.png', $png)]]);
        $this->assertResponseCode(422);
        $this->post($upload, ['kind' => 'image', 'uploads' => [$file('cover.png', $png)]]);
        $this->assertResponseOk();
        $image = json_decode((string)$this->_response->getBody(), true)['files'][0];
        $session = $this->getSession()->read('Marketing');
        $this->assertNotEmpty($session);
        $campaigns = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $this->assertSame(1, $campaigns->find()->count());
        $this->assertNull($campaigns->Attachments->get($image['id'])->foreign_id);
        $this->session(['Marketing' => []]);
        $this->get($image['url']);
        $this->assertResponseCode(404);
        $this->session(['Marketing' => $session]);
        $this->assertCampaignImage($image['url'], $png);
        $this->post($upload, [
            'kind' => 'attachment', 'uploads' => [$file('info.pdf', $pdf), $file('more.pdf', $pdf)],
        ]);
        $this->assertResponseOk();
        $files = json_decode((string)$this->_response->getBody(), true)['files'];
        $this->session(['Marketing' => $this->getSession()->read('Marketing')]);
        $this->assertCount(2, $files);
        $draft = [
            'subject' => 'Image', 'from_email' => 'info@example.com',
            'content' => '<p>{{cid:cover.png;width=240;height=160;align=center;alt=A%20%26%20B}}</p>'
                . '<p><img src="https://example.com/a.png" alt="A" width="180" height="90" style="float:left"></p>',
            'staged_files' => [$image['id'], $files[0]['id']],
        ];
        $this->post('/marketing/campaigns/edit', $draft + ['name' => '']);
        $this->assertResponseOk();
        $this->assertResponseContains('name="staged_files[]"');
        $this->assertResponseContains('cover.png');
        $this->post('/marketing/campaigns/edit', $draft + ['name' => 'Staged']);
        $this->assertResponseCode(302);
        $campaign = $campaigns->find()->where(['name' => 'Staged'])->firstOrFail();
        $this->assertCount(2, $campaigns->files($campaign->id));
        $this->assertSame($campaign->id, $campaigns->Attachments->get($image['id'])->foreign_id);
        $this->get($image['url']);
        $this->assertResponseCode(404);
        $this->get('/marketing/campaigns/preview/' . $campaign->id);
        $this->assertResponseContains('alt="A &amp; B" width="240" height="160"');
        $this->assertResponseContains('margin:8px auto');
        $this->assertResponseContains('width="180" height="90"');
        $this->assertResponseContains('float:left');
        $campaigns->Attachments->updateAll(['created' => DateTime::now()->subDays(2)], ['model' => 'MarketingCampaign']);
        $campaigns->purgeUploads();
        $this->assertFalse($campaigns->Attachments->exists(['id' => $files[1]['id']]));
        $this->assertCount(2, $campaigns->files($campaign->id));
    }

    /**
     * @return void
     */
    public function testCampaignAttachments(): void
    {
        $this->testUploads = TMP . 'marketing-' . Text::uuid() . DS;
        mkdir($this->testUploads);
        Configure::write('App.uploadFolder', $this->testUploads);
        $this->login();
        $this->get('/marketing/campaigns/edit');
        $this->assertResponseContains('multipart/form-data');
        $this->assertResponseContains('name="uploads[]"');
        $this->assertResponseContains('campaign-attachments.js');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $pdf = "%PDF-1.7\n%%EOF";
        $file = function (string $name, string $data): UploadedFile {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $data);
            rewind($stream);

            return new UploadedFile($stream, strlen($data), UPLOAD_ERR_OK, $name, 'application/octet-stream');
        };
        $this->post('/marketing/campaigns/edit', [
            'name' => 'Files', 'subject' => 'Files', 'from_email' => 'info@example.com',
            'provider_id' => MARKETING_PROVIDER_1, 'tags' => 'vip',
            'content' => '<p>{{cid:Logo.png;width=400;align=center}} {{cid:logo.png}}</p>',
            'uploads' => [$file('Logo.png', $png), $file('offer.pdf', $pdf), $file('extra.png', $png)],
        ]);
        $this->assertResponseCode(302);
        $campaigns = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $id = $campaigns->find()->where(['name' => 'Files'])->firstOrFail()->id;
        $files = $campaigns->files($id);
        $attachment = TableRegistry::getTableLocator()->get('Attachments')->get($files['Logo.png']['id']);
        $this->assertSame('MarketingCampaign', $attachment->model);
        $this->assertSame($id, $attachment->foreign_id);
        $this->assertSame('Logo.png', $attachment->filename);
        $policy = new AttachmentPolicy();
        $admin = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $this->assertTrue($policy->canDownload($admin, $attachment));
        $this->assertFalse($policy->canEdit($admin, $attachment));
        $this->assertFalse($policy->canDelete($admin, $attachment));
        $other = clone $admin;
        $other->company_id = Text::uuid();
        $this->assertFalse($policy->canDownload($other, $attachment));
        $user = TableRegistry::getTableLocator()->get('Users')->get(USER_COMMON);
        $this->assertFalse($policy->canDownload($user, $attachment));
        $this->assertCount(3, $files);
        $image = '/marketing/campaigns/attachment/' . $id . '/' . $files['Logo.png']['id'];
        $this->get('/marketing/campaigns/view/' . $id);
        $this->assertResponseContains('offer.pdf');
        $this->assertResponseContains('extra.png');
        $this->assertResponseNotContains('Logo.png');
        $this->get('/marketing/campaigns/preview/' . $id);
        $this->assertResponseContains('src="' . $image . '"');
        $this->assertResponseContains('width="400"');
        $this->assertResponseContains('margin:8px auto');
        $this->assertCampaignImage($image, $png);
        $this->get(str_replace($id, MARKETING_CAMPAIGN_1, $image));
        $this->assertResponseCode(404);
        $this->post('/marketing/campaigns/duplicate/' . $id);
        $copy = $campaigns->find()->where(['id NOT IN' => [$id, MARKETING_CAMPAIGN_1]])->firstOrFail();
        $copyFiles = $campaigns->files($copy->id, true);
        $this->assertSame($png, $copyFiles['Logo.png']['data']);
        $this->assertNotSame($files['Logo.png']['id'], $copyFiles['Logo.png']['id']);
        $this->post('/marketing/campaigns/edit/' . $copy->id, [
            'uploads' => [$file('news.pdf', $pdf), $file('spoof.png', $pdf)],
            'remove_files' => [$copyFiles['Logo.png']['id']],
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('spoof.png');
        $this->assertSame($copyFiles, $campaigns->files($copy->id, true));
        $this->post('/marketing/campaigns/edit/' . $copy->id, [
            'remove_files' => [$copyFiles['Logo.png']['id']], 'content' => '{{cid:Logo.png}}',
        ]);
        $this->assertCount(2, $campaigns->files($copy->id));
        $this->get('/marketing/campaigns/view/' . $copy->id);
        $this->assertResponseContains('role="alert"');
        $this->assertResponseNotContains('/marketing/campaigns/start/');
        $this->post('/marketing/campaigns/test/' . $copy->id, ['email' => 'me@example.com']);
        $this->assertCount(0, $this->sender->sent);
        $this->post('/marketing/campaigns/start/' . $copy->id);
        $this->assertSame('draft', $campaigns->get($copy->id)->status);
        $this->post('/marketing/campaigns/delete/' . $copy->id);
        $this->assertSame([], $campaigns->files($copy->id));

        $this->post('/marketing/campaigns/test/' . $id, ['email' => 'me@example.com']);
        $this->post('/marketing/campaigns/start/' . $id);
        $this->assertSame(2, (new CampaignSender())->run()['sent']);
        $this->assertCount(3, $this->sender->sent);
        foreach ($this->sender->sent as $sent) {
            $cid = $sent->attachments['Logo.png']['contentId'];
            $this->assertSame(2, substr_count($sent->html, 'src="cid:' . $cid . '"'));
            $this->assertStringNotContainsString('{{cid:', $sent->text);
            $mime = $sent->toMime();
            $this->assertSame(1, substr_count($mime, 'Content-ID: <' . $cid . '>'));
            $this->assertSame(1, substr_count($mime, 'Content-Disposition: inline'));
            $this->assertSame(2, substr_count($mime, 'Content-Disposition: attachment'));
            $this->assertStringContainsString(base64_encode($pdf), $mime);
        }
    }

    /**
     * @return void
     */
    public function testCampaignLifecycle(): void
    {
        $this->login();
        $this->post('/marketing/campaigns/edit', [
            'name' => 'New', 'subject' => 'Subject', 'from_email' => 'info@example.com', 'from_name' => 'Info',
            'reply_to' => '', 'template_id' => MARKETING_TEMPLATE_1, 'provider_id' => MARKETING_PROVIDER_1,
            'tags' => 'VIP', 'track_clicks' => '1', 'content' => '<p>Hi <a href="https://example.com">x</a></p>',
            'scheduled' => '',
        ]);
        $Campaigns = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $campaign = $Campaigns->find()->where(['name' => 'New'])->firstOrFail();
        $this->assertRedirect(['plugin' => 'Marketing', 'controller' => 'Campaigns', 'action' => 'view', $campaign->id]);
        $this->assertSame(['vip'], $Campaigns->get($campaign->id, contain: ['MarketingTags'])->tagList());
        $this->assertSame(COMPANY_FIRST, $campaign->owner_id);

        $this->post('/marketing/campaigns/test/' . $campaign->id, ['email' => 'me@example.com']);
        $this->assertCount(1, $this->sender->sent);
        $this->assertSame('[TEST] Subject', $this->sender->sent[0]->subject);

        $this->post('/marketing/campaigns/start/' . $campaign->id);
        $this->assertSame('sending', $Campaigns->get($campaign->id)->status);
        $this->assertSame(2, TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')
            ->find()->where(['campaign_id' => $campaign->id])->count());

        $this->post('/marketing/campaigns/pause/' . $campaign->id);
        $this->assertSame('paused', $Campaigns->get($campaign->id)->status);
        $this->post('/marketing/campaigns/cancel/' . $campaign->id);
        $this->assertSame('cancelled', $Campaigns->get($campaign->id)->status);
        $this->assertSame(2, TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')
            ->find()->where(['campaign_id' => $campaign->id, 'status' => 'skipped'])->count());
    }

    /**
     * @return void
     */
    public function testSubscriberImport(): void
    {
        $this->login();
        $this->post('/marketing/subscribers/import', [
            'source' => 'csv',
            'csv' => "ana@example.com;;vip\nnew@example.com;New One;news\nbad@;x\ndana@example.com;Dana;vip",
            'tags' => 'imported',
        ]);
        $this->assertRedirect(['plugin' => 'Marketing', 'controller' => 'Subscribers', 'action' => 'index']);

        $Subscribers = TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers');
        $this->assertSame(
            ['imported', 'news', 'vip'],
            $Subscribers->get(MARKETING_SUBSCRIBER_1, contain: ['MarketingTags'])->tagList(),
        );
        $new = $Subscribers->find()->where(['email' => 'new@example.com'])->firstOrFail();
        $this->assertSame('New One', $new->name);
        $this->assertSame(['imported', 'news'], $Subscribers->get($new->id, contain: ['MarketingTags'])->tagList());
        // An import never subscribes again someone who has unsubscribed.
        $this->assertSame('unsubscribed', $Subscribers->get(MARKETING_SUBSCRIBER_4)->status);
    }

    /**
     * @return void
     */
    public function testProviderCredentialsKeepSecrets(): void
    {
        $this->login();
        $data = [
            'title' => 'SES', 'kind' => 'ses', 'per_second' => '14', 'per_hour' => '', 'per_day' => '50000',
            'is_default' => '1', 'active' => '1',
            'credentials' => ['ses' => ['region' => 'eu-west-1', 'access_key' => 'AK', 'secret_key' => 'SK1',
                'configuration_set' => '']],
        ];
        $this->post('/marketing/providers/edit/' . MARKETING_PROVIDER_1, $data);
        $Providers = TableRegistry::getTableLocator()->get('Marketing.MarketingProviders');
        $this->assertSame('SK1', $Providers->get(MARKETING_PROVIDER_1)->credentials()['secret_key']);

        $data['credentials']['ses']['secret_key'] = '';
        $data['credentials']['ses']['region'] = 'eu-central-1';
        $data['credentials']['ses']['sns_topic_arn'] = self::TOPIC;
        $this->post('/marketing/providers/edit/' . MARKETING_PROVIDER_1, $data);
        $credentials = $Providers->get(MARKETING_PROVIDER_1)->credentials();
        $this->assertSame('SK1', $credentials['secret_key']);
        $this->assertSame('eu-central-1', $credentials['region']);
        $this->assertSame(self::TOPIC, $credentials['sns_topic_arn']);
        $this->assertNull($Providers->get(MARKETING_PROVIDER_1)->per_hour);

        $this->get('/marketing/providers/edit/' . MARKETING_PROVIDER_1);
        $this->assertResponseNotContains('SK1');
        $this->assertResponseContains('credentials-ses-sns_topic_arn');
        $this->assertResponseContains(self::TOPIC);

        foreach (['wrong', str_replace('eu-central-1', 'eu-west-1', self::TOPIC)] as $invalid) {
            $data['credentials']['ses']['sns_topic_arn'] = $invalid;
            $this->post('/marketing/providers/edit/' . MARKETING_PROVIDER_1, $data);
            $this->assertResponseOk();
            $this->assertSame(self::TOPIC, $Providers->get(MARKETING_PROVIDER_1)->credentials()['sns_topic_arn']);
        }
    }

    /**
     * Clicks are counted per link and recipient; the redirect goes only to the stored URL.
     *
     * @return void
     */
    public function testClickAndUnsubscribe(): void
    {
        $Campaigns = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        (new CampaignSender())->start($Campaigns->get(MARKETING_CAMPAIGN_1));
        $message = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')->find()
            ->where(['email' => 'ana@example.com'])->firstOrFail();
        $link = TableRegistry::getTableLocator()->get('Marketing.MarketingLinks')->find()
            ->where(['url' => 'https://example.com/a?x=1&y=2'])->firstOrFail();

        $url = parse_url(Tracking::clickUrl($message->id, $link->id), PHP_URL_PATH);
        $this->get($url);
        $this->assertRedirect('https://example.com/a?x=1&y=2');
        $this->get($url);

        $link = TableRegistry::getTableLocator()->get('Marketing.MarketingLinks')->get($link->id);
        $this->assertSame(2, $link->clicks);
        $this->assertSame(1, $link->unique_clicks);
        $this->assertSame(2, TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')
            ->get($message->id)->clicks);
        $this->assertSame(2, TableRegistry::getTableLocator()->get('Marketing.MarketingClicks')->find()->count());

        $this->get(substr((string)$url, 0, -3) . 'xyz');
        $this->assertResponseCode(404);

        // Unsubscribe: the page asks, the one-click POST of mail clients unsubscribes without a session.
        $unsubscribe = (string)parse_url(Tracking::unsubscribeUrl($message->id), PHP_URL_PATH);
        $this->get($unsubscribe);
        $this->assertResponseOk();
        $this->assertResponseContains('ana@example.com');

        $this->post($unsubscribe, ['List-Unsubscribe' => 'One-Click']);
        $this->assertResponseOk();
        $subscriber = TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers')->get(MARKETING_SUBSCRIBER_1);
        $this->assertSame('unsubscribed', $subscriber->status);
        $this->assertSame('one-click', $subscriber->status_reason);
    }

    /**
     * The link of a message that is no longer in the database only shows that the recipient has unsubscribed.
     *
     * @return void
     */
    public function testUnsubscribeOfLostMessage(): void
    {
        $subscribers = TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers');
        $count = $subscribers->find()->count();
        $path = (string)parse_url(Tracking::unsubscribeUrl(Text::uuid()), PHP_URL_PATH);

        $this->get($path);
        $this->assertResponseOk();
        $this->assertResponseContains('<h1>' . __d('marketing', 'You have unsubscribed') . '</h1>');
        $this->assertResponseNotContains('<form');
        $this->assertResponseNotContains('<p>');
        $this->post($path, ['List-Unsubscribe' => 'One-Click']);
        $this->assertResponseOk();
        $this->assertSame($count, $subscribers->find()->count());

        $this->get(substr($path, 0, -3) . 'xyz');
        $this->assertResponseCode(404);
    }

    /**
     * @return void
     */
    public function testUnsubscribeOfDeletedSubscriberIsKept(): void
    {
        $tables = TableRegistry::getTableLocator();
        $subscribers = $tables->get('Marketing.MarketingSubscribers');
        (new CampaignSender())->start($tables->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1));
        $message = $tables->get('Marketing.MarketingMessages')->find()
            ->where(['email' => 'ana@example.com'])->firstOrFail();
        $subscribers->deleteOrFail($subscribers->get(MARKETING_SUBSCRIBER_1));

        $this->post(parse_url(Tracking::unsubscribeUrl($message->id), PHP_URL_PATH));
        $this->assertResponseOk();
        $this->assertTrue($subscribers->exists([
            'owner_id' => COMPANY_FIRST, 'email' => 'ana@example.com', 'status' => 'unsubscribed',
        ]));
    }

    /**
     * @return void
     */
    public function testCampaignUnsubscribes(): void
    {
        $tables = TableRegistry::getTableLocator();
        $messages = $tables->get('Marketing.MarketingMessages');
        $sender = new CampaignSender();
        $sender->start($tables->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1));
        $this->assertSame(2, $sender->run(10)['sent']);
        $ana = $messages->find()->where(['email' => 'ana@example.com'])->firstOrFail();
        $bojan = $messages->find()->where(['email' => 'bojan@example.com'])->firstOrFail();
        $path = (string)parse_url(Tracking::unsubscribeUrl($ana->id), PHP_URL_PATH);
        $this->get($path);
        $this->assertNull($messages->get($ana->id)->unsubscribed_at);
        $this->post($path);
        $this->assertResponseOk();
        $when = $messages->get($ana->id)->unsubscribed_at;
        $this->assertInstanceOf(DateTime::class, $when);
        $this->assertSame('sent', $messages->get($ana->id)->status);
        $this->post($path, ['List-Unsubscribe' => 'One-Click']);
        $this->assertEquals($when, $messages->get($ana->id)->unsubscribed_at);

        $this->login();
        $view = '/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1;
        $this->get($view);
        $this->assertResponseOk();
        $this->assertResponseContains(__d('marketing', 'Unsubscribes'));
        $this->assertResponseRegExp('~1 \(50[.,]0 %~');
        $this->assertResponseContains('ana@example.com');
        $this->assertResponseContains('Ana Novak');
        $this->assertResponseContains($when->i18nFormat('d. M. yyyy HH:mm'));
        $this->assertResponseNotContains('bojan@example.com');

        $provider = $tables->get('Marketing.MarketingProviders')->get(MARKETING_PROVIDER_1);
        $feedback = new Feedback($provider);
        $this->assertSame(1, $feedback->apply('unsubscribed', $bojan->email, $bojan->id, 'provider'));
        $this->assertSame(0, $feedback->apply('unsubscribed', $bojan->email, $bojan->id, 'provider'));
        $this->get($view . '?unsubscribes[limit]=1');
        $this->assertResponseRegExp('~2 \(100[.,]0 %~');
        $this->assertResponseContains('#campaign-unsubscribes');
        $this->get($view . '?unsubscribes[limit]=1&unsubscribes[page]=2');
        $this->assertResponseOk();
        $this->assertResponseRegExp('~2 \(100[.,]0 %~');
        $this->get($view);
        $this->assertResponseContains('bojan@example.com');
    }

    /**
     * @return void
     */
    public function testUnsubscribeWithoutMatchingMessageIsNotAttributed(): void
    {
        $tables = TableRegistry::getTableLocator();
        $messages = $tables->get('Marketing.MarketingMessages');
        $sender = new CampaignSender();
        $sender->start($tables->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1));
        $sender->run(10);
        $ana = $messages->find()->where(['email' => 'ana@example.com'])->firstOrFail();
        $feedback = new Feedback($tables->get('Marketing.MarketingProviders')->get(MARKETING_PROVIDER_1));
        $this->assertSame(1, $feedback->apply('unsubscribed', 'bojan@example.com', $ana->id, 'provider'));
        $this->assertSame(1, $feedback->apply('unsubscribed', $ana->email, null, 'provider'));
        $this->post(parse_url(Tracking::unsubscribeUrl($ana->id), PHP_URL_PATH), ['List-Unsubscribe' => 'One-Click']);
        $this->assertFalse($messages->exists(['unsubscribed_at IS NOT' => null]));
        $this->login();
        $this->get('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1);
        $this->assertResponseRegExp('~0 \(0[.,]0 %~');
    }

    /**
     * @return void
     */
    private function configureSns(): void
    {
        $providers = TableRegistry::getTableLocator()->get('Marketing.MarketingProviders');
        $provider = $providers->get(MARKETING_PROVIDER_1);
        $provider->setCredentials([
            'region' => 'eu-central-1', 'access_key' => 'AK', 'secret_key' => 'SK', 'sns_topic_arn' => self::TOPIC,
        ]);
        $providers->saveOrFail($provider);
    }

    /**
     * @return void
     */
    public function testWebhook(): void
    {
        $this->mockSnsCertificate();
        $url = '/marketing/hooks/' . MARKETING_PROVIDER_1 . '/secret-token-1';
        $message = (string)json_encode([
            'notificationType' => 'Complaint',
            'complaint' => ['complainedRecipients' => [['emailAddress' => 'cene@example.com']]],
        ]);
        $fields = ['Message' => $message, 'Subject' => 'SES complaint'];
        $signed = $this->signedSns($fields);
        $body = (string)json_encode($signed);

        $this->configRequest(['headers' => ['Content-Type' => 'text/plain']]);
        $this->post('/marketing/hooks/' . MARKETING_PROVIDER_1 . '/wrong-token', $body);
        $this->assertResponseCode(404);

        $this->post($url, $body);
        $this->assertResponseCode(403);
        $this->configureSns();
        $invalidBodies = [
            $message,
            json_encode(['Type' => 'Notification', 'Message' => $message, 'TopicArn' => self::TOPIC]),
            json_encode($this->signedSns($fields + ['TopicArn' => self::TOPIC . '-other'])),
            json_encode(['Subject' => 'changed'] + $signed),
            json_encode(['SigningCertURL' => 'https://example.org/cert.pem'] + $signed),
            json_encode(['SignatureVersion' => '3'] + $signed),
        ];
        foreach ($invalidBodies as $invalid) {
            $this->post($url, $invalid);
            $this->assertResponseCode(403);
        }
        $this->assertSame('subscribed', TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers')
            ->get(MARKETING_SUBSCRIBER_3)->status);
        $this->post($url, $body);
        $this->assertResponseOk();
        $this->assertSame('complained', TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers')
            ->get(MARKETING_SUBSCRIBER_3)->status);
    }

    /**
     * @return void
     */
    public function testSnsConfirmationRequiresValidSignatureAndTopic(): void
    {
        $this->mockSnsCertificate();
        $this->configureSns();
        $url = '/marketing/hooks/' . MARKETING_PROVIDER_1 . '/secret-token-1';
        $subscribe = 'https://sns.eu-central-1.amazonaws.com/?Action=ConfirmSubscription&Token=test&TopicArn='
            . rawurlencode(self::TOPIC);
        $confirmed = 0;
        $this->mockClientGet($subscribe, $this->newClientResponse(), [
            'match' => function () use (&$confirmed) {
                $confirmed++;

                return true;
            },
        ]);
        $fields = [
            'Type' => 'SubscriptionConfirmation', 'SubscribeURL' => $subscribe,
            'Token' => 'test', 'Message' => 'Confirm subscription',
        ];
        $signed = $this->signedSns($fields);
        $this->configRequest(['headers' => ['Content-Type' => 'text/plain']]);
        $invalidConfirmations = [
            ['Token' => 'changed'] + $signed,
            $this->signedSns($fields + ['TopicArn' => self::TOPIC . '-other']),
            $this->signedSns(['SubscribeURL' => 'https://example.org/?Action=ConfirmSubscription'] + $fields),
        ];
        foreach ($invalidConfirmations as $invalid) {
            $this->post($url, (string)json_encode($invalid));
            $this->assertResponseCode(403);
        }
        $this->assertSame(0, $confirmed);
        $this->post($url, (string)json_encode($signed));
        $this->assertResponseOk();
        $this->assertSame(1, $confirmed);
    }

    /**
     * @return void
     */
    public function testDeletionRequiresPostOrDelete(): void
    {
        $this->login();
        foreach (
            [
            'campaigns' => MARKETING_CAMPAIGN_1,
            'providers' => MARKETING_PROVIDER_1,
            'templates' => MARKETING_TEMPLATE_1,
            'subscribers' => MARKETING_SUBSCRIBER_1,
            ] as $controller => $id
        ) {
            $url = '/marketing/' . $controller . '/delete/' . $id;
            $this->get($url);
            $this->assertResponseCode(405);
            $table = TableRegistry::getTableLocator()->get('Marketing.Marketing' . ucfirst($controller));
            $this->assertTrue($table->exists(['id' => $id]));
            $this->post($url);
            $this->assertRedirect();
            $this->assertFalse($table->exists(['id' => $id]));
        }
    }

    /**
     * @return void
     */
    public function testArchivePreservesLinksAndQuota(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $campaigns = $tables->get('Marketing.MarketingCampaigns');
        $sender = new CampaignSender();
        $sender->start($campaigns->get(MARKETING_CAMPAIGN_1));
        $this->assertSame(2, $sender->run(10)['sent']);
        $this->post('/marketing/campaigns/delete/' . MARKETING_CAMPAIGN_1);
        $this->assertRedirect();
        $this->assertNotNull($campaigns->get(MARKETING_CAMPAIGN_1)->archived);
        $this->get('/marketing/campaigns');
        $this->assertResponseNotContains('December news');
        $this->get('/marketing/campaigns?archive=1');
        $this->assertResponseContains('December news');

        $this->post('/marketing/campaigns/duplicate/' . MARKETING_CAMPAIGN_1);
        $copy = $campaigns->find()->where(['status' => 'draft'])->firstOrFail();
        $sender->start($copy);
        $this->assertSame(1, $sender->run(10)['sent']);

        $id = $this->sender->sent[0]->reference;
        $link = $tables->get('Marketing.MarketingLinks')->find()
            ->where(['campaign_id' => MARKETING_CAMPAIGN_1, 'position' => 0])->firstOrFail();
        $this->get(parse_url(Tracking::clickUrl($id, $link->id), PHP_URL_PATH));
        $this->assertRedirect('https://example.com/a?x=1&y=2');
        $this->post(parse_url(Tracking::unsubscribeUrl($id), PHP_URL_PATH), ['List-Unsubscribe' => 'One-Click']);
        $this->assertResponseOk();
        $this->assertSame('unsubscribed', $tables->get('Marketing.MarketingSubscribers')
            ->get(MARKETING_SUBSCRIBER_1)->status);
        $this->get('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1);
        $this->assertResponseOk();
        $this->assertResponseContains('ana@example.com');
        $this->get('/marketing/campaigns/view/' . $copy->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('ana@example.com');
        $this->assertResponseRegExp('~0 \(0[.,]0 %~');
    }

    /**
     * @return void
     */
    public function testMarketingPagination(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $tables->get('Crm.ContactsEmails')->insertQuery()->insert(['id', 'contact_id', 'email', 'primary', 'kind'])
            ->values([
                'id' => Text::uuid(), 'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a42',
                'email' => 'a@example.com', 'primary' => true, 'kind' => 'W',
            ])->values([
                'id' => Text::uuid(), 'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a45',
                'email' => 'b@example.com', 'primary' => true, 'kind' => 'W',
            ])
            ->execute();
        foreach (['subscribers/crm', 'subscribers', 'tags'] as $path) {
            $url = '/marketing/' . $path . '?limit=1';
            $this->get($url);
            $this->assertResponseOk();
            $this->assertResponseRegExp('~id="panel-footer".*?<ul class="paginator">.*?page=2~s');
            $this->get($url . '&page=2');
            $this->assertResponseOk();
            $this->assertResponseRegExp('~<ul class="paginator">.*?class="active".*?2~s');
        }
        $this->get('/marketing/subscribers/crm?q=example&limit=1&page=2');
        $this->assertResponseContains('b@example.com');
        $this->assertResponseNotContains('a@example.com');
        $this->assertResponseContains('q=example');
        $this->assertResponseRegExp('~class="badge">2</span>.*?id="panel-list"~s');
        $this->assertResponseNotRegExp('~id="panel-filter".*?<p>.*?id="panel-list"~s');

        $links = $tables->get('Marketing.MarketingLinks');
        $links->forUrls(MARKETING_CAMPAIGN_1, ['https://example.com/first', 'https://example.com/second']);
        $this->get('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1 . '?links[limit]=1');
        $this->assertResponseContains('links%5Bpage%5D=2');
        $this->assertResponseContains('#campaign-links');
        $this->get('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1 . '?links[limit]=1&links[page]=2');
        $this->assertResponseOk();
        $this->assertResponseContains('https://example.com/second');
        $this->assertResponseNotContains('https://example.com/first');
    }

    /**
     * @return void
     */
    public function testCrmGroupUsesLivePeopleAndRespectsOptOut(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $emails = $tables->get('Crm.ContactsEmails');
        $subscribers = $tables->get('Marketing.MarketingSubscribers');
        $campaigns = $tables->get('Marketing.MarketingCampaigns');
        $person = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
        $second = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';
        $other = '49a90cfe-fda4-49ca-b7ec-ca50783b5a43';
        $tables->get('Crm.Contacts')->updateAll(['kind' => 'T'], ['id' => $other]);
        $insert = $emails->insertQuery()->insert(['id', 'contact_id', 'email', 'primary', 'kind']);
        foreach (
            [
            [$person, ' Person@Example.com ', true],
            [$person, 'secondary@example.com', false],
            [$second, 'person@example.com', true],
            [$other, 'outside@example.com', true],
            ] as [$id, $email, $primary]
        ) {
            $insert->values([
                'id' => Text::uuid(), 'contact_id' => $id,
                'email' => $email, 'primary' => $primary, 'kind' => 'W',
            ]);
        }
        $insert->execute();
        $this->get('/marketing/subscribers');
        $this->assertResponseContains('/marketing/subscribers/crm');
        $this->get('/marketing/subscribers/crm');
        $this->assertResponseOk();
        $this->assertResponseContains('/crm/contacts/view/' . $person);
        $this->assertResponseContains('person@example.com');
        $this->assertResponseNotContains('/marketing/subscribers/edit');
        $this->assertSame(['person@example.com'], array_column($subscribers->crmRecipients(COMPANY_FIRST), 'email'));

        $url = '/marketing/campaigns/edit/' . MARKETING_CAMPAIGN_1;
        $this->post($url, ['crm_contacts' => '1', 'tags' => 'news']);
        $this->assertRedirect();
        $campaign = $campaigns->get(MARKETING_CAMPAIGN_1, contain: ['MarketingTags']);
        $this->assertTrue($campaign->crm_contacts);
        $this->assertSame([], $campaign->tagList());
        $this->assertTrue($campaign->draftData()['crm_contacts']);
        $this->get($url);
        $this->assertResponseContains('name="crm_contacts"');
        $this->get('/marketing/campaigns/view/' . $campaign->id);
        $this->assertResponseContains(__d('marketing', 'CRM contacts (individuals)'));
        $this->assertResponseContains(__d('marketing', '({0} now)', 1));

        $emails->updateAll(['email' => 'dana@example.com'], ['contact_id' => $second]);
        $emails->updateAll(['email' => 'new@example.com'], ['contact_id' => $person, 'primary' => true]);
        $sender = new CampaignSender();
        $this->assertSame(1, $sender->start($campaign));
        $message = $tables->get('Marketing.MarketingMessages')->find()->firstOrFail();
        $this->assertSame($person, $message->contact_id);
        $this->assertNull($message->subscriber_id);
        $this->assertSame('new@example.com', $message->email);
        $this->assertSame(1, $sender->run(30)['sent']);
        $this->assertSame('News Nahtigal Miha', $this->sender->sent[0]->subject);
        $this->assertSame(4, $subscribers->find()->count());

        $link = $tables->get('Marketing.MarketingLinks')->find()->firstOrFail();
        $this->get(parse_url(Tracking::clickUrl($message->id, $link->id), PHP_URL_PATH));
        $this->get('/marketing/campaigns/clickers/' . $campaign->id . '/' . $link->id);
        $this->assertResponseContains('/crm/contacts/view/' . $person);
        $this->post(parse_url(Tracking::unsubscribeUrl($message->id), PHP_URL_PATH), ['List-Unsubscribe' => 'One-Click']);
        $this->assertResponseOk();
        $this->assertSame([], $subscribers->crmRecipients(COMPANY_FIRST));
        $this->assertTrue($subscribers->exists(['email' => 'new@example.com', 'status' => 'unsubscribed']));
        $this->assertNotNull($tables->get('Marketing.MarketingMessages')->get($message->id)->unsubscribed_at);
        $this->assertTrue($emails->exists(['contact_id' => $person, 'email' => 'new@example.com']));
        $subscriber = $subscribers->find()->where(['email' => 'new@example.com'])->firstOrFail();
        $this->get('/marketing/subscribers/view/' . $subscriber->id);
        $this->assertResponseOk();
        $this->assertResponseContains('/marketing/campaigns/view/' . $campaign->id . '#campaign-unsubscribes');
    }

    /**
     * @return void
     */
    public function testCrmQueueChecksCurrentAddressAndProviderFeedback(): void
    {
        $tables = TableRegistry::getTableLocator();
        $emails = $tables->get('Crm.ContactsEmails');
        $insert = $emails->insertQuery()->insert(['id', 'contact_id', 'email', 'primary', 'kind']);
        foreach (
            [
            '49a90cfe-fda4-49ca-b7ec-ca50783b5a42' => 'ana@example.com',
            '49a90cfe-fda4-49ca-b7ec-ca50783b5a45' => 'bounce@example.com',
            ] as $id => $email
        ) {
            $insert->values([
                'id' => Text::uuid(), 'contact_id' => $id,
                'email' => $email, 'primary' => true, 'kind' => 'W',
            ]);
        }
        $insert->execute();
        $campaigns = $tables->get('Marketing.MarketingCampaigns');
        $campaigns->updateAll(['crm_contacts' => true], ['id' => MARKETING_CAMPAIGN_1]);
        $sender = new CampaignSender();
        $this->assertSame(2, $sender->start($campaigns->get(MARKETING_CAMPAIGN_1)));
        $emails->updateAll(['email' => 'invalid'], ['email' => 'ana@example.com']);
        $result = $sender->run(30);
        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, $result['skipped']);
        $provider = $tables->get('Marketing.MarketingProviders')->get(MARKETING_PROVIDER_1);
        $feedback = new Feedback($provider);
        $this->assertSame(1, $feedback->apply('bounced', 'bounce@example.com', null, 'bounce'));
        $this->assertSame(0, $feedback->apply('bounced', 'unknown@example.com', null, 'bounce'));
        $this->assertSame([], $tables->get('Marketing.MarketingSubscribers')->crmRecipients(COMPANY_FIRST));
    }

    /**
     * @return void
     */
    public function testCrmImportOnlyPrimaryWithDocumentedConsent(): void
    {
        $this->login();
        $tables = TableRegistry::getTableLocator();
        $emails = $tables->get('Crm.ContactsEmails');
        $emails->insertQuery()->insert(['id', 'contact_id', 'email', 'primary', 'kind'])->values([
            'id' => '00000009-0000-0000-0000-000000000001',
            'contact_id' => COMPANY_FIRST,
            'email' => 'secondary@example.com',
            'primary' => false,
            'kind' => 'W',
        ])->execute();
        $this->post('/marketing/subscribers/import', [
            'source' => 'crm', 'kind' => 'C', 'tags' => 'clients',
            'consent_source' => 'Signed form', 'consent_at' => '2025-01-03T10:20',
        ]);
        $this->assertRedirect();
        $subscribers = $tables->get('Marketing.MarketingSubscribers');
        $this->assertFalse($subscribers->exists(['email' => 'secondary@example.com']));
        $primary = $subscribers->find()->where(['contact_id' => COMPANY_FIRST])->firstOrFail();
        $this->assertSame('info@arhim.si', $primary->email);
        $this->assertSame('Signed form', $primary->consent_source);
        $this->assertSame('2025-01-03 10:20', $primary->consent_at->format('Y-m-d H:i'));
        $this->post('/marketing/subscribers/import', [
            'source' => 'csv', 'csv' => 'info@arhim.si;;new',
            'consent_source' => 'Another list', 'consent_at' => '2026-01-03T10:20',
        ]);
        $this->assertSame('Signed form', $subscribers->get($primary->id)->consent_source);
    }

    /**
     * @return void
     */
    public function testManualConsentAndAddressChange(): void
    {
        $this->login();
        $table = TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers');
        $url = '/marketing/subscribers/edit/' . MARKETING_SUBSCRIBER_1;
        $this->post($url, ['consent_source' => 'Form', 'consent_at' => '']);
        $this->assertResponseOk();
        $this->assertNull($table->get(MARKETING_SUBSCRIBER_1)->consent_source);
        $this->post($url, ['consent_source' => 'Form', 'consent_at' => '2025-03-01T14:00']);
        $this->assertRedirect();
        $this->assertSame('Form', $table->get(MARKETING_SUBSCRIBER_1)->consent_source);
        $this->post($url, ['email' => 'other@example.com']);
        $this->assertRedirect();
        $this->assertNull($table->get(MARKETING_SUBSCRIBER_1)->consent_at);
        $this->assertNull($table->get(MARKETING_SUBSCRIBER_1)->consent_source);
    }

    /**
     * @return void
     */
    public function testProviderRejectsMissingSettings(): void
    {
        $this->login();
        foreach (array_keys(MarketingProvider::kinds()) as $kind) {
            $this->post('/marketing/providers/edit', [
                'title' => 'Incomplete', 'kind' => $kind, 'per_second' => '1',
                'credentials' => [$kind => []],
            ]);
            $this->assertResponseOk();
        }
        $this->assertFalse(TableRegistry::getTableLocator()->get('Marketing.MarketingProviders')
            ->exists(['title' => 'Incomplete']));
    }

    /**
     * @return void
     */
    public function testIncompleteConsentStopsImport(): void
    {
        $this->login();
        $this->post('/marketing/subscribers/import', [
            'source' => 'csv', 'csv' => 'new@example.com;;new', 'consent_source' => 'Form',
        ]);
        $this->assertResponseOk();
        $this->assertFalse(TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers')
            ->exists(['email' => 'new@example.com']));
    }

    /**
     * @return void
     */
    public function testScheduleAndCancel(): void
    {
        $this->login();
        $table = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $table->updateAll(['scheduled' => DateTime::now()->addDays(1)], ['id' => MARKETING_CAMPAIGN_1]);
        $this->post('/marketing/campaigns/start/' . MARKETING_CAMPAIGN_1);
        $this->assertRedirect();
        $this->assertSame('scheduled', $table->get(MARKETING_CAMPAIGN_1)->status);
        $this->post('/marketing/campaigns/cancel/' . MARKETING_CAMPAIGN_1);
        $this->assertSame('draft', $table->get(MARKETING_CAMPAIGN_1)->status);
    }

    /**
     * The list filters by tag, status and text, and counts subscribed and inactive subscribers.
     *
     * @return void
     */
    public function testSubscribersListFilter(): void
    {
        $this->login();
        $this->get('/marketing/subscribers?q=' . urlencode('tag:news status:subscribed'));
        $this->assertResponseContains('value="' . MARKETING_SUBSCRIBER_1 . '"');
        $this->assertResponseContains('value="' . MARKETING_SUBSCRIBER_2 . '"');
        $this->assertResponseNotContains('value="' . MARKETING_SUBSCRIBER_3 . '"');
        $this->assertResponseNotContains('value="' . MARKETING_SUBSCRIBER_4 . '"');
        $this->assertResponseContains('<span class="badge">3</span>');
        $this->assertResponseContains('<span class="badge">1</span>');

        $this->get('/marketing/subscribers?q=status:inactive');
        $this->assertResponseContains('value="' . MARKETING_SUBSCRIBER_4 . '"');
        $this->assertResponseNotContains('value="' . MARKETING_SUBSCRIBER_1 . '"');

        $this->get('/marketing/subscribers?q=cene');
        $this->assertResponseContains('value="' . MARKETING_SUBSCRIBER_3 . '"');
        $this->assertResponseNotContains('value="' . MARKETING_SUBSCRIBER_2 . '"');
    }

    /**
     * @return void
     */
    public function testRowButtonsAndSubscriberLinks(): void
    {
        $this->login();
        $this->get('/marketing/templates');
        $this->assertResponseContains('>description</i>');
        $this->assertResponseContains('>visibility</i>');
        $this->assertResponseContains('target="_blank"');
        $this->assertResponseContains('action="/marketing/templates/delete/' . MARKETING_TEMPLATE_1 . '"');

        $this->get('/marketing/subscribers');
        $this->assertResponseContains('/marketing/subscribers/view/' . MARKETING_SUBSCRIBER_1 . '">Ana Novak</a>');
        $this->assertResponseContains('/marketing/subscribers/view/' . MARKETING_SUBSCRIBER_2 . '">bojan@example.com</a>');
        $this->assertResponseContains('/marketing/subscribers/edit/' . MARKETING_SUBSCRIBER_1 . '"');
        $this->assertResponseContains('>edit</i>');
        $this->assertResponseContains('>delete</i>');
        $this->assertResponseRegExp('~action="/marketing/subscribers/bulk".*?</form>.*?action="/marketing/subscribers/delete/~s');
        $this->assertResponseNotRegExp('~action="/marketing/subscribers/bulk"(?:(?!</form>).)*<form\b~s');
    }

    /**
     * @return void
     */
    public function testSubscriberCampaignHistory(): void
    {
        $tables = TableRegistry::getTableLocator();
        $campaigns = $tables->get('Marketing.MarketingCampaigns');
        $sender = new CampaignSender();
        $sender->start($campaigns->get(MARKETING_CAMPAIGN_1));
        $sender->run(10);
        $message = $tables->get('Marketing.MarketingMessages')->find()
            ->where(['subscriber_id' => MARKETING_SUBSCRIBER_1])->firstOrFail();
        $link = $tables->get('Marketing.MarketingLinks')->find()->firstOrFail();
        $this->get(parse_url(Tracking::clickUrl($message->id, $link->id), PHP_URL_PATH));
        $this->assertRedirect();
        $this->post(parse_url(Tracking::unsubscribeUrl($message->id), PHP_URL_PATH));
        $this->assertResponseOk();
        $when = $tables->get('Marketing.MarketingMessages')->get($message->id)->unsubscribed_at;
        $campaigns->updateAll(['archived' => DateTime::now()], ['id' => MARKETING_CAMPAIGN_1]);

        $this->login();
        $url = '/marketing/subscribers/view/';
        $this->get($url . MARKETING_SUBSCRIBER_1);
        $this->assertResponseOk();
        $this->assertResponseContains('ana@example.com');
        $this->assertResponseContains('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1);
        $this->assertResponseRegExp('~December news</a>.*?<td[^>]*>1</td>~s');
        $this->assertResponseContains(__d('marketing', 'Unsubscribed from campaign'));
        $this->assertResponseContains(__d('marketing', 'Activity timeline'));
        $this->assertResponseContains(h($link->url));
        $this->assertSame(
            ['unsubscribed', 'click', 'sent', 'added'],
            array_column($this->viewVariable('activity')->toArray(), 'kind'),
        );
        $this->assertResponseContains('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1 . '#campaign-unsubscribes');
        $time = preg_quote($when->i18nFormat('d. M. yyyy HH:mm'), '~');
        $this->assertResponseRegExp('~#campaign-unsubscribes.*?' . $time . '.*?<td[^>]*>1</td>.*?' . $time . '~s');
        $this->get($url . MARKETING_SUBSCRIBER_1 . '?activity[limit]=2&activity[page]=2');
        $this->assertResponseOk();
        $this->assertSame(['sent', 'added'], array_column($this->viewVariable('activity')->toArray(), 'kind'));
        $this->assertCount(1, $this->viewVariable('messages'));
        $this->get($url . MARKETING_SUBSCRIBER_2);
        $this->assertResponseNotContains('#campaign-unsubscribes');
        $this->assertResponseNotContains('class="event-click"');
        $this->assertResponseRegExp('~December news</a>.*?<td[^>]*>0</td>~s');
        $this->get($url . MARKETING_SUBSCRIBER_3);
        $this->assertResponseOk();
        $this->assertResponseNotContains('December news');

        $campaigns->updateAll(['owner_id' => MARKETING_SUBSCRIBER_1], ['id' => MARKETING_CAMPAIGN_1]);
        $this->get($url . MARKETING_SUBSCRIBER_1);
        $this->assertResponseNotContains('December news');
        $this->assertResponseNotContains('#campaign-unsubscribes');
    }

    /**
     * @return void
     */
    public function testLaterManualUnsubscribeKeepsPreviousCampaignInHistoryOnly(): void
    {
        $tables = TableRegistry::getTableLocator();
        $tables->get('Marketing.MarketingSubscribers')->updateAll([
            'status' => 'unsubscribed', 'status_reason' => 'admin', 'status_changed' => '2026-12-10 15:04:00',
        ], ['id' => MARKETING_SUBSCRIBER_1]);
        $messages = $tables->get('Marketing.MarketingMessages');
        $messages->saveOrFail($messages->newEntity([
            'campaign_id' => MARKETING_CAMPAIGN_1, 'subscriber_id' => MARKETING_SUBSCRIBER_1,
            'email' => 'ana@example.com', 'status' => 'sent', 'unsubscribed_at' => '2026-12-04 10:28:00',
        ]));
        $this->login();
        $this->get('/marketing/subscribers/view/' . MARKETING_SUBSCRIBER_1);
        $this->assertResponseOk();
        $this->assertResponseNotContains('#campaign-unsubscribes');
        $this->assertResponseContains('15:04');
        $this->assertResponseContains('10:28');
        $this->assertSame(
            ['unsubscribed', 'unsubscribed', 'added'],
            array_column($this->viewVariable('activity')->toArray(), 'kind'),
        );
    }

    /**
     * Bulk actions change only the selected subscribers of the owner; unsubscribe never touches inactive ones.
     *
     * @return void
     */
    public function testSubscribersBulk(): void
    {
        $this->login();
        $table = TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers');

        $this->post('/marketing/subscribers/bulk', [
            'action' => 'unsubscribe',
            'ids' => [MARKETING_SUBSCRIBER_1, MARKETING_SUBSCRIBER_4],
        ]);
        $this->assertRedirect();
        $this->assertSame('unsubscribed', $table->get(MARKETING_SUBSCRIBER_1)->status);
        $this->assertSame('admin', $table->get(MARKETING_SUBSCRIBER_1)->status_reason);
        $this->assertNotSame('admin', $table->get(MARKETING_SUBSCRIBER_4)->status_reason);
        $this->assertSame('subscribed', $table->get(MARKETING_SUBSCRIBER_2)->status);

        $this->post('/marketing/subscribers/bulk', ['action' => 'delete', 'ids' => [MARKETING_SUBSCRIBER_2]]);
        $this->assertFalse($table->exists(['id' => MARKETING_SUBSCRIBER_2]));
        $this->assertTrue($table->exists(['id' => MARKETING_SUBSCRIBER_3]));

        $this->post('/marketing/subscribers/bulk', ['action' => 'subscribe', 'ids' => [MARKETING_SUBSCRIBER_1]]);
        $this->assertSame('unsubscribed', $table->get(MARKETING_SUBSCRIBER_1)->status);

        $this->login(USER_COMMON);
        $this->post('/marketing/subscribers/bulk', ['action' => 'delete', 'ids' => [MARKETING_SUBSCRIBER_3]]);
        $this->assertTrue($table->exists(['id' => MARKETING_SUBSCRIBER_3]));
    }

    /**
     * The campaign list filters by active and finished campaigns.
     *
     * @return void
     */
    public function testCampaignsListFilter(): void
    {
        $this->login();
        $this->get('/marketing/campaigns?q=status:active');
        $this->assertResponseContains('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1);
        $this->get('/marketing/campaigns?q=status:finished');
        $this->assertResponseNotContains('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1);
        $this->assertResponseContains('id="no-rows-found"');
    }
}
