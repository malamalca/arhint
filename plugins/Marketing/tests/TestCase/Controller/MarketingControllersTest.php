<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Controller;

use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Marketing\Lib\CampaignSender;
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
        'plugin.Marketing.MarketingTags',
        'plugin.Marketing.MarketingSubscribersTags',
        'plugin.Marketing.MarketingCampaignsTags',
        'plugin.Marketing.MarketingMessages',
        'plugin.Marketing.MarketingLinks',
        'plugin.Marketing.MarketingClicks',
    ];

    private FakeSender $sender;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->sender = new FakeSender();
        SenderFactory::$overrides = [MARKETING_PROVIDER_1 => $this->sender];
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        SenderFactory::$overrides = [];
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
        $this->get('/marketing/campaigns');
        $this->assertResponseCode(403);
        $this->get('/marketing/tags');
        $this->assertResponseCode(403);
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
        $campaigns->updateAll(['archived' => DateTime::now()], ['id' => MARKETING_CAMPAIGN_1]);

        $this->login();
        $url = '/marketing/subscribers/view/';
        $this->get($url . MARKETING_SUBSCRIBER_1);
        $this->assertResponseOk();
        $this->assertResponseContains('ana@example.com');
        $this->assertResponseContains('/marketing/campaigns/view/' . MARKETING_CAMPAIGN_1);
        $this->assertResponseRegExp('~December news</a>.*?<td[^>]*>1</td>~s');
        $this->get($url . MARKETING_SUBSCRIBER_2);
        $this->assertResponseRegExp('~December news</a>.*?<td[^>]*>0</td>~s');
        $this->get($url . MARKETING_SUBSCRIBER_3);
        $this->assertResponseOk();
        $this->assertResponseNotContains('December news');

        $campaigns->updateAll(['owner_id' => MARKETING_SUBSCRIBER_1], ['id' => MARKETING_CAMPAIGN_1]);
        $this->get($url . MARKETING_SUBSCRIBER_1);
        $this->assertResponseNotContains('December news');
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
