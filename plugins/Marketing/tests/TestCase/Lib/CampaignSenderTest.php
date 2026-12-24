<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Lib;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Marketing\Lib\CampaignSender;
use Marketing\Lib\Feedback;
use Marketing\Lib\Sender\SenderFactory;
use Marketing\Lib\Sender\SendException;
use Marketing\Lib\SendLock;
use Marketing\Lib\Tracking;
use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingMessage;
use Marketing\Test\TestSuite\FakeSender;
use Marketing\Test\TestSuite\SignedSnsTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Queueing, rate limits, retries and bounce notifications.
 */
class CampaignSenderTest extends TestCase
{
    use SignedSnsTrait;

    /**
     * @var array<string>
     */
    protected array $fixtures = [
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

    /**
     * @var array<float>
     */
    private array $sleeps = [];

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
     * @return \Marketing\Lib\CampaignSender
     */
    private function campaignSender(): CampaignSender
    {
        return new CampaignSender(function (float $seconds): void {
            $this->sleeps[] = $seconds;
        });
    }

    /**
     * @return \Marketing\Model\Entity\MarketingCampaign
     */
    private function campaign(): MarketingCampaign
    {
        /** @var \Marketing\Model\Entity\MarketingCampaign */
        return TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns')->get(MARKETING_CAMPAIGN_1);
    }

    /**
     * Subscribed subscribers with "news" are queued once; the links of the content are tracked.
     *
     * @return void
     */
    public function testStartQueuesRecipients(): void
    {
        $count = $this->campaignSender()->start($this->campaign());
        $this->assertSame(2, $count);

        $messages = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')->find()
            ->orderBy(['email' => 'ASC'])->all()->extract('email')->toList();
        $this->assertSame(['ana@example.com', 'bojan@example.com'], $messages);

        $links = TableRegistry::getTableLocator()->get('Marketing.MarketingLinks')->find()
            ->orderBy(['position' => 'ASC'])->all()->extract('url')->toList();
        $this->assertSame(['https://example.com/a?x=1&y=2', 'https://example.com/b'], $links);
        $this->assertSame(MarketingCampaign::SENDING, $this->campaign()->status);
    }

    /**
     * @return void
     */
    public function testQueueUsesMatchingTagIdsAfterRename(): void
    {
        $tables = TableRegistry::getTableLocator();
        $campaigns = $tables->get('Marketing.MarketingCampaigns');
        $campaign = $campaigns->patchEntity($this->campaign(), ['tag_match' => 'all', 'tags' => 'news,vip']);
        $campaigns->saveOrFail($campaign);
        $tables->get('Marketing.MarketingTags')->updateAll(['name' => 'renamed'], ['name' => 'vip']);
        $this->assertSame(1, $this->campaignSender()->start($this->campaign()));
        $message = $tables->get('Marketing.MarketingMessages')->find()->firstOrFail();
        $this->assertSame('bojan@example.com', $message->email);
    }

    /**
     * @return void
     */
    public function testRunSends(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $totals = $sender->run(30);

        $this->assertSame(2, $totals['sent']);
        $this->assertSame(1, $totals['finished']);
        $this->assertSame(MarketingCampaign::SENT, $this->campaign()->status);
        $this->assertCount(2, $this->sender->sent);

        $email = $this->sender->sent[0];
        $this->assertSame('ana@example.com', $email->toEmail);
        $this->assertSame('News Ana Novak', $email->subject);
        $this->assertSame('List-Unsubscribe=One-Click', $email->headers['List-Unsubscribe-Post']);
        $this->assertSame('<' . Tracking::unsubscribeUrl((string)$email->reference) . '>', $email->headers['List-Unsubscribe']);
        $this->assertStringContainsString('/marketing/t/c/' . $email->reference . '/', $email->html);
        $this->assertStringNotContainsString('https://example.com/b"', $email->html);
        $this->assertStringContainsString('href="mailto:info@example.com"', $email->html);
        $this->assertStringContainsString('Hello Ana Novak,', $email->text);

        $message = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')->get($email->reference);
        $this->assertSame('sent', $message->status);
        $this->assertSame('provider-1', $message->provider_message_id);
        $this->assertSame(MARKETING_PROVIDER_1, $message->provider_id);
    }

    /**
     * The daily quota of the provider counts the messages sent in the last 24 hours.
     *
     * @return void
     */
    public function testDailyQuota(): void
    {
        $Messages = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages');
        // Two messages of another campaign already sent today through the same provider (quota 3).
        foreach (['x@example.com', 'y@example.com'] as $email) {
            $Messages->saveOrFail($Messages->newEntity([
                'campaign_id' => '00000009-0000-0023-0000-000000000009', 'email' => $email, 'status' => 'sent',
                'provider_id' => MARKETING_PROVIDER_1, 'sent' => DateTime::now()->subHours(2),
            ]));
        }

        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $totals = $sender->run(30);

        $this->assertSame(1, $totals['sent']);
        $this->assertSame(0, $totals['finished']);
        $this->assertSame(MarketingCampaign::SENDING, $this->campaign()->status);

        // The next run has no quota left.
        $this->assertSame(0, $this->campaignSender()->run(30)['sent']);
    }

    /**
     * A temporary error is retried later; a permanent one fails the message; a stop ends the provider's run.
     *
     * @return void
     */
    public function testErrors(): void
    {
        $this->sender->failures = [
            new SendException('HTTP 500', temporary: true),
            new SendException('HTTP 400 rejected'),
        ];
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $totals = $sender->run(30);
        $this->assertSame(['sent' => 0, 'failed' => 1, 'retried' => 1, 'skipped' => 0, 'finished' => 0], $totals);

        $Messages = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages');
        $retry = $Messages->find()->where(['status' => 'queued'])->firstOrFail();
        $this->assertSame(1, $retry->attempts);
        $this->assertTrue($retry->next_attempt->isFuture());
        $this->assertSame('ana@example.com', $retry->email);

        // Not yet due: nothing is sent.
        $this->assertSame(0, $this->campaignSender()->run(30)['sent']);

        $retry->next_attempt = DateTime::now()->subMinutes(1);
        $Messages->saveOrFail($retry);
        // Bad credentials: the message stays queued as it was and the campaign pauses.
        $this->sender->failures = [new SendException('HTTP 401', temporary: false, stopProvider: true)];
        $totals = $this->campaignSender()->run(30);
        $this->assertSame(['sent' => 0, 'failed' => 0, 'retried' => 1, 'skipped' => 0, 'finished' => 0], $totals);
        $this->assertSame(MarketingCampaign::PAUSED, $this->campaign()->status);
        $retry = $Messages->get($retry->id);
        $this->assertSame('queued', $retry->status);
        $this->assertSame(1, $retry->attempts);
        $this->assertSame('HTTP 401', $retry->error);

        // Resumed with working credentials, the message goes out and the campaign is sent.
        TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns')
            ->updateAll(['status' => 'sending'], ['id' => MARKETING_CAMPAIGN_1]);
        $this->assertSame(1, $this->campaignSender()->run(30)['sent']);
        $this->assertSame(MarketingCampaign::SENT, $this->campaign()->status);
    }

    /**
     * A subscriber who unsubscribes during the campaign is skipped.
     *
     * @return void
     */
    public function testUnsubscribedDuringSending(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers')
            ->updateAll(['status' => 'unsubscribed'], ['id' => MARKETING_SUBSCRIBER_2]);

        $totals = $sender->run(30);
        $this->assertSame(1, $totals['sent']);
        $this->assertSame(1, $totals['skipped']);
    }

    /**
     * Messages are spaced by the rate of the provider.
     *
     * @return void
     */
    public function testRate(): void
    {
        TableRegistry::getTableLocator()->get('Marketing.MarketingProviders')
            ->updateAll(['per_second' => 2, 'per_day' => null], ['id' => MARKETING_PROVIDER_1]);
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $sender->run(30);

        $this->assertCount(1, $this->sleeps);
        $this->assertGreaterThan(0.4, $this->sleeps[0]);
        $this->assertLessThanOrEqual(0.5, $this->sleeps[0]);
    }

    /**
     * @return void
     */
    public function testInvalidImageInScheduledCampaignDoesNotQueueRecipients(): void
    {
        $campaigns = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $campaigns->updateAll([
            'status' => 'scheduled', 'scheduled' => DateTime::now()->subMinutes(1),
            'content' => '<p>{{cid:missing.png}}</p>',
        ], ['id' => MARKETING_CAMPAIGN_1]);
        $this->assertSame(0, $this->campaignSender()->run(30)['sent']);
        $this->assertSame(0, $campaigns->Messages->find()->count());
        $this->assertTrue($this->campaign()->isEditable());
    }

    /**
     * @return void
     */
    public function testScheduledStartsWhenDue(): void
    {
        $Campaigns = TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns');
        $Campaigns->updateAll(
            ['status' => 'scheduled', 'scheduled' => DateTime::now()->subMinutes(1)],
            ['id' => MARKETING_CAMPAIGN_1],
        );
        $this->assertSame(2, $this->campaignSender()->run(30)['sent']);
    }

    /**
     * SES notifications through SNS: a permanent bounce and a complaint stop further campaigns.
     *
     * @return void
     */
    public function testSesFeedback(): void
    {
        $this->mockSnsCertificate();
        $provider = TableRegistry::getTableLocator()->get('Marketing.MarketingProviders')->get(MARKETING_PROVIDER_1);
        $provider->setCredentials(['sns_topic_arn' => self::TOPIC]);
        $feedback = new Feedback($provider);
        $sns = fn(array $message) => (string)json_encode($this->signedSns(['Message' => json_encode($message)]));

        $this->assertSame(0, $feedback->handle($sns([
            'notificationType' => 'Bounce',
            'bounce' => ['bounceType' => 'Transient', 'bouncedRecipients' => [['emailAddress' => 'ana@example.com']]],
        ])));
        $this->assertSame(1, $feedback->handle($sns([
            'eventType' => 'Bounce',
            'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'Ana@Example.com']]],
        ])));
        $this->assertSame(1, $feedback->handle($sns([
            'notificationType' => 'Complaint',
            'complaint' => ['complainedRecipients' => [['emailAddress' => 'bojan@example.com']]],
        ])));
        // A subscriber of another company is not touched; unknown addresses are ignored.
        $this->assertSame(0, $feedback->handle($sns([
            'notificationType' => 'Complaint',
            'complaint' => ['complainedRecipients' => [['emailAddress' => 'nobody@example.com']]],
        ])));

        $Subscribers = TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers');
        $this->assertSame('bounced', $Subscribers->get(MARKETING_SUBSCRIBER_1)->status);
        $this->assertSame('complained', $Subscribers->get(MARKETING_SUBSCRIBER_2)->status);

        $this->assertSame(0, $this->campaignSender()->start($this->campaign()));
        $this->assertSame(MarketingCampaign::SENT, $this->campaign()->status);
    }

    /**
     * Mailgun notifications are accepted only with a valid signature when a signing key is set.
     *
     * @return void
     */
    public function testMailgunSignature(): void
    {
        $Providers = TableRegistry::getTableLocator()->get('Marketing.MarketingProviders');
        $provider = $Providers->get(MARKETING_PROVIDER_1);
        $provider->kind = 'mailgun';
        $provider->setCredentials(['domain' => 'mg.example.com', 'api_key' => 'k', 'signing_key' => 'sign']);
        $Providers->saveOrFail($provider);

        $payload = fn(string $signature) => (string)json_encode([
            'signature' => ['timestamp' => '1700000000', 'token' => 'tok', 'signature' => $signature],
            'event-data' => ['event' => 'failed', 'severity' => 'permanent', 'recipient' => 'cene@example.com'],
        ]);
        $feedback = new Feedback($provider);
        $this->assertSame(0, $feedback->handle($payload('wrong')));
        $this->assertSame(1, $feedback->handle($payload(hash_hmac('sha256', '1700000000tok', 'sign'))));
        $this->assertSame('bounced', TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers')
            ->get(MARKETING_SUBSCRIBER_3)->status);
    }

    /**
     * Credentials are stored encrypted and read back.
     *
     * @return void
     */
    public function testCredentials(): void
    {
        $provider = TableRegistry::getTableLocator()->get('Marketing.MarketingProviders')->get(MARKETING_PROVIDER_1);
        $provider->setCredentials(['secret_key' => 'very-secret']);
        $this->assertStringNotContainsString('very-secret', (string)$provider->settings);
        $this->assertSame(['secret_key' => 'very-secret'], $provider->credentials());
    }

    /**
     * @return array<string, array<string>>
     */
    public static function midBatchChanges(): array
    {
        return [
            'cancel' => ['cancelled', 'cancelled', 'skipped'],
            'pause' => ['paused', 'paused', 'queued'],
            'unsubscribe' => ['unsubscribed', 'sent', 'skipped'],
            'bounce' => ['bounced', 'sent', 'skipped'],
            'delete' => ['delete', 'sent', 'skipped'],
            'change address' => ['email', 'sent', 'skipped'],
        ];
    }

    /**
     * @param string $change Change during rate limiting.
     * @param string $campaignStatus Expected campaign state.
     * @param string $messageStatus Expected state of the second message.
     * @return void
     */
    #[DataProvider('midBatchChanges')]
    public function testMidBatchChange(string $change, string $campaignStatus, string $messageStatus): void
    {
        $tables = TableRegistry::getTableLocator();
        $tables->get('Marketing.MarketingProviders')->updateAll(['per_second' => 1], ['id' => MARKETING_PROVIDER_1]);
        $messages = $tables->get('Marketing.MarketingMessages');
        $subscribers = $tables->get('Marketing.MarketingSubscribers');
        $sender = new CampaignSender(function () use ($change, $tables, $messages, $subscribers): void {
            $where = ['id' => MARKETING_SUBSCRIBER_2];
            if (in_array($change, ['paused', 'cancelled'], true)) {
                $tables->get('Marketing.MarketingCampaigns')
                    ->updateAll(['status' => $change], ['id' => MARKETING_CAMPAIGN_1]);
                if ($change === 'cancelled') {
                    $messages->updateAll(['status' => 'skipped'], ['status' => 'queued']);
                }
            } elseif ($change === 'delete') {
                $subscribers->deleteAll($where);
            } elseif ($change === 'email') {
                $subscribers->updateAll(['email' => 'other@example.com'], $where);
            } else {
                $subscribers->updateAll(['status' => $change], $where);
            }
        });
        $sender->start($this->campaign());
        $sender->run(10);
        $this->assertSame(['ana@example.com'], array_column($this->sender->sent, 'toEmail'));
        $this->assertSame($campaignStatus, $this->campaign()->status);
        $second = $messages->find()->where(['email' => 'bojan@example.com'])->firstOrFail();
        $this->assertSame($messageStatus, $second->status);
    }

    /**
     * @return void
     */
    public function testDeletedBeforeRun(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        TableRegistry::getTableLocator()->get('Marketing.MarketingSubscribers')
            ->deleteAll(['id' => MARKETING_SUBSCRIBER_2]);
        $this->assertSame(1, $sender->run(10)['skipped']);
        $this->assertSame(['ana@example.com'], array_column($this->sender->sent, 'toEmail'));
    }

    /**
     * @return void
     */
    public function testInterruptedClaimRequiresReviewAndCannotBeReclaimed(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $messages = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages');
        $message = $messages->find()->where(['email' => 'bojan@example.com'])->firstOrFail();
        $this->assertSame(MarketingMessage::PROCESSING, $messages->claim($this->campaign(), $message, MARKETING_PROVIDER_1));
        $this->assertNotSame(MarketingMessage::PROCESSING, $messages->claim($this->campaign(), $message, MARKETING_PROVIDER_1));
        $this->assertSame(1, $sender->run(10)['sent']);
        $this->assertSame('sending', $this->campaign()->status);
        $messages->updateAll(['claimed_at' => DateTime::now()->subMinutes(16)], ['id' => $message->id]);
        $this->assertSame(0, $sender->run(10)['sent']);
        $this->assertSame('unknown', $messages->get($message->id)->status);
        $this->assertSame('review', $this->campaign()->status);
        $this->assertSame(['ana@example.com'], array_column($this->sender->sent, 'toEmail'));

        $this->expectException(RuntimeException::class);
        $messages->complete($message, ['status' => MarketingMessage::SENT]);
    }

    /**
     * @return void
     */
    public function testCancellationDuringRetry(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $messages = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages');
        $message = $messages->find()->firstOrFail();
        $messages->claim($this->campaign(), $message, MARKETING_PROVIDER_1);
        TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns')
            ->updateAll(['status' => 'cancelled'], ['id' => MARKETING_CAMPAIGN_1]);
        $messages->complete($message, ['status' => 'queued']);
        $this->assertSame('skipped', $messages->get($message->id)->status);
    }

    /**
     * @return void
     */
    public function testAllFailed(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $this->sender->failures = [new SendException('Rejected'), new SendException('Rejected')];
        $this->assertSame(2, $sender->run(10)['failed']);
        $this->assertSame(MarketingCampaign::FAILED, $this->campaign()->status);
    }

    /**
     * @return void
     */
    public function testTemplateIsFrozenAcrossRuns(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $tables = TableRegistry::getTableLocator();
        $providers = $tables->get('Marketing.MarketingProviders');
        $providers->updateAll(['per_day' => 1], ['id' => MARKETING_PROVIDER_1]);
        $this->assertSame(1, $sender->run(10)['sent']);
        $tables->get('Marketing.MarketingTemplates')->updateAll(
            ['body' => '<article>{{content}}</article>', 'styles' => 'article { color: red; }'],
            ['id' => MARKETING_TEMPLATE_1],
        );
        $providers->updateAll(['per_day' => 2], ['id' => MARKETING_PROVIDER_1]);
        $this->assertSame(1, $this->campaignSender()->run(10)['sent']);
        foreach ($this->sender->sent as $email) {
            $this->assertStringContainsString('<div class="wrap">', $email->html);
            $this->assertStringContainsString('.wrap { color: #333; }', $email->html);
        }
    }

    /**
     * @return void
     */
    public function testInvalidBaseUrlLeavesQueueIntact(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $original = Configure::read('Marketing.baseUrl');
        try {
            foreach (['/relative', 'ftp://example.com', 'https://example.com?x=1'] as $url) {
                Configure::write('Marketing.baseUrl', $url);
                try {
                    $sender->run(10);
                    $this->fail('Invalid URL accepted');
                } catch (SendException $e) {
                    $this->assertStringContainsString('Marketing.baseUrl', $e->getMessage());
                }
            }
        } finally {
            Configure::write('Marketing.baseUrl', $original);
        }
        $this->assertCount(0, $this->sender->sent);
        $this->assertSame(2, $sender->run(10)['sent']);
    }

    /**
     * @return void
     */
    public function testConcurrentSendIsSkippedUntilUnlock(): void
    {
        $this->campaignSender()->start($this->campaign());
        $file = tempnam(TMP, 'marketing-test-');
        $handle = fopen($file, 'c');
        Configure::write('Marketing.lockFile', $file);
        try {
            $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            $this->assertNull(SendLock::run(10));
            $this->assertCount(0, $this->sender->sent);
            flock($handle, LOCK_UN);
            $this->assertSame(2, SendLock::run(10)['sent']);
        } finally {
            fclose($handle);
            unlink($file);
            Configure::delete('Marketing.lockFile');
        }
    }

    /**
     * @return void
     */
    public function testMissingLockDirectoryPreventsSending(): void
    {
        $this->campaignSender()->start($this->campaign());
        Configure::write('Marketing.lockFile', TMP . 'missing-' . bin2hex(random_bytes(6)) . DS . 'send.lock');
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('marketing send lock');
            SendLock::run(10);
        } finally {
            Configure::delete('Marketing.lockFile');
            $this->assertCount(0, $this->sender->sent);
        }
    }

    /**
     * @return void
     */
    public function testUnknownDeliveryIsNeverAutomaticallyRetried(): void
    {
        $sender = $this->campaignSender();
        $sender->start($this->campaign());
        $this->sender->failures = [SendException::noResponse('SES', new RuntimeException('Timeout'))];
        $this->assertSame(0, $sender->run(10)['sent']);
        $this->assertSame('paused', $this->campaign()->status);
        $tables = TableRegistry::getTableLocator();
        $tables->get('Marketing.MarketingCampaigns')->updateAll(['status' => 'sending'], ['id' => MARKETING_CAMPAIGN_1]);
        $tables->get('Marketing.MarketingProviders')->updateAll(['per_day' => 1], ['id' => MARKETING_PROVIDER_1]);
        $this->assertSame(0, $this->campaignSender()->run(10)['sent']);
        $tables->get('Marketing.MarketingProviders')->updateAll(['per_day' => 2], ['id' => MARKETING_PROVIDER_1]);
        $this->assertSame(1, $this->campaignSender()->run(10)['sent']);
        $this->assertSame('review', $this->campaign()->status);
        $this->assertSame(['bojan@example.com'], array_column($this->sender->sent, 'toEmail'));
    }

    /**
     * @return void
     */
    public function testEarlyBounceSurvivesCompletion(): void
    {
        $this->campaignSender()->start($this->campaign());
        $tables = TableRegistry::getTableLocator();
        $messages = $tables->get('Marketing.MarketingMessages');
        $message = $messages->find()->firstOrFail();
        $provider = $tables->get('Marketing.MarketingProviders')->get(MARKETING_PROVIDER_1);
        $messages->claim($this->campaign(), $message, $provider->id);
        $this->mockSnsCertificate();
        $provider->setCredentials(['sns_topic_arn' => self::TOPIC]);
        $diagnostic = 'smtp; 550 5.1.1 <' . $message->email . '> User unknown';
        $event = [
            'eventType' => 'Bounce',
            'mail' => ['tags' => ['marketing_message' => [$message->id]]],
            'bounce' => [
                'bounceType' => 'Permanent',
                'bouncedRecipients' => [['emailAddress' => $message->email, 'diagnosticCode' => $diagnostic]],
            ],
        ];
        $body = (string)json_encode($this->signedSns(['Message' => json_encode($event)]));
        $this->assertSame(1, (new Feedback($provider))->handle($body));
        $messages->complete($message, [
            'status' => 'sent', 'sent' => DateTime::now(), 'provider_message_id' => 'accepted', 'error' => null,
        ]);
        $stored = $messages->get($message->id);
        $this->assertSame('bounced', $stored->status);
        $this->assertSame('SES bounce ' . $diagnostic, $stored->error);
        $this->assertSame('accepted', $stored->provider_message_id);
        $this->assertNotNull($stored->sent);
    }

    /**
     * @return void
     */
    public function testDuplicateStartDoesNotFinishActiveCampaign(): void
    {
        $sender = $this->campaignSender();
        $before = $this->campaign();
        $this->assertSame(2, $sender->start($this->campaign()));
        $this->assertSame(0, $sender->start($before));
        $this->assertSame('sending', $this->campaign()->status);
        $this->assertSame(2, $sender->run(10)['sent']);
    }
}
