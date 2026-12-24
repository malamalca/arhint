<?php
declare(strict_types=1);

namespace Marketing\Lib;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Utility\Text;
use Marketing\Lib\Sender\OutgoingEmail;
use Marketing\Lib\Sender\SenderFactory;
use Marketing\Lib\Sender\SendException;
use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingMessage;
use Marketing\Model\Entity\MarketingProvider;
use Marketing\Model\Table\MarketingCampaignsTable;
use Marketing\Model\Table\MarketingMessagesTable;
use RuntimeException;
use Throwable;

/**
 * Starts campaigns and sends their queued messages within the rate limits of the providers.
 *
 * Every message goes to one recipient, with List-Unsubscribe and List-Unsubscribe-Post (one click, RFC 8058)
 * as Google and Yahoo require of bulk senders. A run sends for at most Marketing.maxSeconds, no faster than the
 * provider allows per second, and no more than what is left of its hourly and daily quota (counted from the
 * messages sent through it). Temporary errors are retried later with a growing pause, up to
 * Marketing.maxAttempts.
 */
class CampaignSender
{
    use LocatorAwareTrait;

    /**
     * @var \Marketing\Model\Table\MarketingCampaignsTable
     */
    private MarketingCampaignsTable $Campaigns;

    /**
     * @var \Marketing\Model\Table\MarketingMessagesTable
     */
    private MarketingMessagesTable $Messages;

    /**
     * Providers stopped in this run by an error.
     *
     * @var array<string, string>
     */
    private array $stopped = [];

    /**
     * Earliest time of the next message, by provider key (microtime).
     *
     * @var array<string, float>
     */
    private array $nextSend = [];

    /**
     * @var callable(float): void
     */
    private $sleep;

    /**
     * @param callable(float): void|null $sleep Pause in seconds; tests pass one that does not wait.
     */
    public function __construct(?callable $sleep = null)
    {
        /** @var \Marketing\Model\Table\MarketingCampaignsTable $Campaigns */
        $Campaigns = $this->fetchTable('Marketing.MarketingCampaigns');
        /** @var \Marketing\Model\Table\MarketingMessagesTable $Messages */
        $Messages = $this->fetchTable('Marketing.MarketingMessages');
        $this->Campaigns = $Campaigns;
        $this->Messages = $Messages;
        $this->sleep = $sleep ?? function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int)round($seconds * 1000000));
            }
        };
    }

    /**
     * Queues the recipients of a campaign and marks it as sending.
     *
     * Resolve the selected audience at start, including for scheduled campaigns.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return int Number of queued messages.
     */
    public function start(MarketingCampaign $campaign): int
    {
        if (!in_array($campaign->status, [MarketingCampaign::DRAFT, MarketingCampaign::SCHEDULED], true)) {
            throw new RuntimeException('Only a draft or scheduled campaign can start.');
        }

        $queued = $this->Campaigns->getConnection()->transactional(function () use ($campaign): ?int {
            /** @var \Marketing\Model\Entity\MarketingCampaign|null $current */
            $current = $this->Campaigns->find()->contain(['MarketingTags'])
                ->where(['id' => $campaign->id, 'status' => $campaign->status, 'archived IS' => null])
                ->epilog('FOR UPDATE')->first();
            if (!$current || $current->scheduled?->isFuture()) {
                return null;
            }
            $campaign = $current;
            $template = $campaign->template_id ? $this->fetchTable('Marketing.MarketingTemplates')->find()
                ->where(['id' => $campaign->template_id, 'owner_id' => $campaign->owner_id])->firstOrFail() : null;
            $campaign->template_body = (string)$template?->body;
            $campaign->template_styles = $template?->styles;
            $renderer = $this->renderer($campaign, false);
            $renderer->checkImages();
            $count = $this->queueRecipients($campaign);
            $this->prepareLinks($campaign, $renderer);

            $campaign->set('status', MarketingCampaign::SENDING);
            $campaign->set('started', DateTime::now());
            $this->Campaigns->saveOrFail($campaign);

            return $count;
        });

        if ($queued === 0) {
            $this->finish($campaign);
        }

        return $queued ?? 0;
    }

    /**
     * Inserts a queued message for every recipient not queued yet.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return int
     */
    private function queueRecipients(MarketingCampaign $campaign): int
    {
        /** @var \Marketing\Model\Table\MarketingSubscribersTable $Subscribers */
        $Subscribers = $this->fetchTable('Marketing.MarketingSubscribers');
        $now = DateTime::now();
        $count = 0;
        $rows = [];
        foreach ($Subscribers->recipientRows($campaign, unqueued: true) as $subscriber) {
            $rows[] = [
                'id' => Text::uuid(),
                'campaign_id' => $campaign->id,
                'subscriber_id' => $subscriber['subscriber_id'],
                'contact_id' => $subscriber['contact_id'] ?? null,
                'email' => $subscriber['email'],
                'name' => $subscriber['name'],
                'status' => MarketingMessage::QUEUED,
                'attempts' => 0,
                'clicks' => 0,
                'created' => $now,
                'modified' => $now,
            ];
            if (count($rows) >= 500) {
                $count += $this->insertMessages($rows);
                $rows = [];
            }
        }

        return $count + $this->insertMessages($rows);
    }

    /**
     * @param array<array<string, mixed>> $rows Rows.
     * @return int
     */
    private function insertMessages(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $insert = $this->Messages->insertQuery()->insert(array_keys($rows[0]), [
            'created' => 'datetime', 'modified' => 'datetime',
        ]);
        foreach ($rows as $row) {
            $insert->values($row);
        }
        $insert->execute();

        return count($rows);
    }

    /**
     * Creates the tracked links of a campaign that tracks clicks.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @param \Marketing\Lib\CampaignRenderer $renderer Renderer.
     * @return array<string, \Marketing\Model\Entity\MarketingLink>
     */
    private function prepareLinks(MarketingCampaign $campaign, CampaignRenderer $renderer): array
    {
        if (!$campaign->track_clicks) {
            return [];
        }
        /** @var \Marketing\Model\Table\MarketingLinksTable $Links */
        $Links = $this->fetchTable('Marketing.MarketingLinks');

        return $Links->forUrls($campaign->id, $renderer->trackableUrls());
    }

    /**
     * Starts the scheduled campaigns that are due and sends queued messages for at most $maxSeconds.
     *
     * @param int|null $maxSeconds Longest run; null: Marketing.maxSeconds.
     * @param callable(string): void|null $log Progress messages.
     * @return array{sent: int, failed: int, retried: int, skipped: int, finished: int}
     */
    public function run(?int $maxSeconds = null, ?callable $log = null): array
    {
        $log ??= fn(string $line) => null;
        $deadline = microtime(true) + ($maxSeconds ?? (int)Configure::read('Marketing.maxSeconds', 50));
        $totals = ['sent' => 0, 'failed' => 0, 'retried' => 0, 'skipped' => 0, 'finished' => 0];

        Tracking::baseUrl();
        $this->Campaigns->purgeUploads();
        // A crash after provider acceptance is indistinguishable from a crash before sending.
        // Preserve the claim for quota accounting and flag it for review instead of sending twice.
        $interrupted = $this->Messages->updateAll([
            'status' => MarketingMessage::UNKNOWN,
            'error' => 'Interrupted delivery. Check the provider before resending.',
            'modified' => DateTime::now(),
        ], [
            'status' => MarketingMessage::PROCESSING,
            'claimed_at <=' => DateTime::now()->subMinutes(15),
        ]);
        if ($interrupted) {
            Log::warning(sprintf('Marketing: check delivery of %d interrupted messages.', $interrupted));
        }

        $due = $this->Campaigns->find()
            ->where(['status' => MarketingCampaign::SCHEDULED, 'scheduled <=' => DateTime::now()])
            ->all();
        foreach ($due as $campaign) {
            /** @var \Marketing\Model\Entity\MarketingCampaign $campaign */
            if (microtime(true) >= $deadline) {
                break;
            }
            try {
                $count = $this->start($campaign);
            } catch (SendException $e) {
                // A scheduled draft or its template can change after scheduling.
                $log(sprintf('Campaign "%s": %s', $campaign->name, $e->getMessage()));
                continue;
            }
            $log(sprintf('Started campaign "%s" with %d recipients.', $campaign->name, $count));
        }

        $campaigns = $this->Campaigns->find()
            ->contain(['Providers'])
            ->where(['MarketingCampaigns.status' => MarketingCampaign::SENDING])
            ->orderBy(['MarketingCampaigns.started' => 'ASC'])
            ->all();

        foreach ($campaigns as $campaign) {
            /** @var \Marketing\Model\Entity\MarketingCampaign $campaign */
            if (microtime(true) >= $deadline) {
                break;
            }
            $result = $this->sendCampaign($campaign, $deadline, $log);
            foreach ($result as $key => $value) {
                $totals[$key] += $value;
            }
        }

        return $totals;
    }

    /**
     * Sends queued messages of one campaign until the deadline or the quota of its provider.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign with template and provider.
     * @param float $deadline End of the run (microtime).
     * @param callable(string): void $log Progress.
     * @return array{sent: int, failed: int, retried: int, skipped: int, finished: int}
     */
    private function sendCampaign(MarketingCampaign $campaign, float $deadline, callable $log): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'retried' => 0, 'skipped' => 0, 'finished' => 0];
        if ($this->finish($campaign)) {
            $result['finished']++;

            return $result;
        }
        $provider = $this->provider($campaign);
        if ($provider === false) {
            $log(sprintf('Campaign "%s": its provider is inactive; paused.', $campaign->name));
            $this->pause($campaign);

            return $result;
        }
        $key = $provider->id ?? '';
        if (isset($this->stopped[$key])) {
            return $result;
        }

        $budget = $this->budget($provider, $deadline);
        if ($budget <= 0) {
            $log(sprintf('Campaign "%s": the quota of the provider is used up for now.', $campaign->name));

            return $result;
        }

        $messages = $this->Messages->find()
            ->where([
                'MarketingMessages.campaign_id' => $campaign->id,
                'MarketingMessages.status' => MarketingMessage::QUEUED,
                'OR' => [
                    'MarketingMessages.next_attempt IS' => null,
                    'MarketingMessages.next_attempt <=' => DateTime::now(),
                ],
            ])
            ->orderBy(['MarketingMessages.created' => 'ASC', 'MarketingMessages.email' => 'ASC'])
            ->limit($budget)
            ->all();

        try {
            $sender = SenderFactory::create($provider);
            $renderer = $this->renderer($campaign);
            $renderer->checkImages();
        } catch (SendException $e) {
            $this->pause($campaign);
            $log($e->getMessage());

            return $result;
        }
        $limits = SenderFactory::limits($provider);
        $interval = 1 / $limits['perSecond'];
        $links = $this->prepareLinks($campaign, $renderer);
        $pause = false;

        foreach ($messages as $message) {
            /** @var \Marketing\Model\Entity\MarketingMessage $message */
            if (microtime(true) >= $deadline || isset($this->stopped[$key])) {
                break;
            }
            $wait = ($this->nextSend[$key] ?? 0) - microtime(true);
            if ($wait >= $deadline - microtime(true)) {
                break;
            }
            if ($wait > 0) {
                ($this->sleep)($wait);
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            $email = $this->compose($campaign, $renderer, $message, $links);
            $claim = $this->Messages->claim($campaign, $message, $provider->id ?? null);
            if ($claim === null) {
                break;
            }
            if ($claim !== MarketingMessage::PROCESSING) {
                if ($claim === MarketingMessage::SKIPPED) {
                    $result['skipped']++;
                }
                continue;
            }
            $this->nextSend[$key] = microtime(true) + $interval;
            try {
                $providerMessageId = $sender->send($email);
                $values = [
                    'status' => MarketingMessage::SENT,
                    'sent' => DateTime::now(),
                    'provider_id' => $provider->id ?? null,
                    'provider_message_id' => $providerMessageId,
                    'attempts' => $message->attempts + 1,
                    'error' => null,
                    'next_attempt' => null,
                ];
                $result['sent']++;
            } catch (SendException $e) {
                $attempts = $message->attempts + 1;
                if ($e->uncertain) {
                    $pause = true;
                    $this->stopped[$key] = $e->getMessage();
                    $values = [
                        'status' => MarketingMessage::UNKNOWN,
                        'attempts' => $attempts,
                        'error' => mb_substr($e->getMessage(), 0, 1000),
                    ];
                    $warning = 'Delivery uncertain for ' . $message->id . '. Check the provider before resending.';
                    Log::warning($warning);
                    $log($warning);
                } elseif ($e->stopProvider) {
                    // The provider refuses everything (quota, throttling, credentials): not the fault of the
                    // message, which stays queued as it is. Bad credentials pause the campaign until someone acts.
                    $this->stopped[$key] = $e->getMessage();
                    $log(sprintf('Provider stopped for this run: %s', $e->getMessage()));
                    $values = [
                        'status' => MarketingMessage::QUEUED,
                        'error' => mb_substr($e->getMessage(), 0, 1000),
                    ];
                    $pause = $pause || !$e->temporary;
                    $result['retried']++;
                } elseif ($e->temporary && $attempts < (int)Configure::read('Marketing.maxAttempts', 5)) {
                    $values = [
                        'status' => MarketingMessage::QUEUED,
                        'attempts' => $attempts,
                        'error' => mb_substr($e->getMessage(), 0, 1000),
                        // 2, 4, 8, 16 ... minutes
                        'next_attempt' => DateTime::now()->addMinutes(2 ** max(1, $attempts)),
                    ];
                    $result['retried']++;
                } else {
                    $values = [
                        'status' => MarketingMessage::FAILED,
                        'attempts' => $attempts,
                        'error' => mb_substr($e->getMessage(), 0, 1000),
                    ];
                    $result['failed']++;
                }
            } catch (Throwable $e) {
                Log::error('Marketing: ' . $e->getMessage());
                $values = [
                    'status' => MarketingMessage::FAILED,
                    'attempts' => $message->attempts + 1,
                    'error' => mb_substr($e->getMessage(), 0, 1000),
                ];
                $result['failed']++;
            }
            $this->Messages->complete($message, $values);
        }

        if ($this->finish($campaign)) {
            $result['finished']++;
            $log(sprintf('Campaign "%s" finished.', $campaign->name));
        } elseif ($pause) {
            $this->pause($campaign);
            $log(sprintf('Campaign "%s" paused. Check the provider.', $campaign->name));
        }

        return $result;
    }

    /**
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return void
     */
    private function pause(MarketingCampaign $campaign): void
    {
        $this->Campaigns->updateAll(
            ['status' => MarketingCampaign::PAUSED, 'modified' => DateTime::now()],
            ['id' => $campaign->id, 'status' => MarketingCampaign::SENDING],
        );
    }

    /**
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return bool Whether this run finished the campaign.
     */
    private function finish(MarketingCampaign $campaign): bool
    {
        $counts = $this->Messages->statusCounts($campaign->id);
        if (isset($counts[MarketingMessage::QUEUED]) || isset($counts[MarketingMessage::PROCESSING])) {
            return false;
        }
        $status = MarketingCampaign::SENT;
        if (isset($counts[MarketingMessage::UNKNOWN])) {
            $status = MarketingCampaign::REVIEW;
        } elseif (
            isset($counts[MarketingMessage::FAILED]) &&
            !array_intersect_key($counts, array_flip([
                MarketingMessage::SENT, MarketingMessage::BOUNCED, MarketingMessage::COMPLAINED,
            ]))
        ) {
            $status = MarketingCampaign::FAILED;
        }

        return $this->Campaigns->updateAll(
            ['status' => $status, 'finished' => DateTime::now(), 'modified' => DateTime::now()],
            ['id' => $campaign->id, 'status' => MarketingCampaign::SENDING],
        ) === 1;
    }

    /**
     * Provider of a campaign: its own, else the owner's default, else null for CakePHP e-mail.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return \Marketing\Model\Entity\MarketingProvider|false|null False when the chosen provider is inactive.
     */
    public function provider(MarketingCampaign $campaign): MarketingProvider|false|null
    {
        $Providers = $this->fetchTable('Marketing.MarketingProviders');
        if ($campaign->provider_id) {
            /** @var \Marketing\Model\Entity\MarketingProvider|null $provider */
            $provider = $campaign->provider ?? $Providers->find()
                ->where(['id' => $campaign->provider_id, 'owner_id' => $campaign->owner_id])
                ->first();
            if ($provider && $provider->owner_id !== $campaign->owner_id) {
                return false;
            }

            return $provider && $provider->active ? $provider : false;
        }

        /** @var \Marketing\Model\Entity\MarketingProvider|null $default */
        $default = $Providers->find()
            ->where(['owner_id' => $campaign->owner_id, 'is_default' => true, 'active' => true])
            ->first();

        return $default;
    }

    /**
     * How many messages the provider may still send in this run.
     *
     * @param \Marketing\Model\Entity\MarketingProvider|null $provider Provider.
     * @param float $deadline End of the run.
     * @return int
     */
    private function budget(?MarketingProvider $provider, float $deadline): int
    {
        $limits = SenderFactory::limits($provider);
        $seconds = max(0.0, $deadline - microtime(true));
        $budget = (int)max(1, floor($seconds * $limits['perSecond']));

        if ($limits['perHour'] !== null) {
            $budget = min($budget, $limits['perHour'] - $this->sentSince($provider, DateTime::now()->subHours(1)));
        }
        if ($limits['perDay'] !== null) {
            $budget = min($budget, $limits['perDay'] - $this->sentSince($provider, DateTime::now()->subDays(1)));
        }

        return max(0, $budget);
    }

    /**
     * Usage of a named provider including pending and uncertain deliveries.
     *
     * @param \Marketing\Model\Entity\MarketingProvider $provider Company provider.
     * @return array<string, int|null>
     */
    public function usage(MarketingProvider $provider): array
    {
        $hour = $this->sentSince($provider, DateTime::now()->subHours(1));
        $day = $this->sentSince($provider, DateTime::now()->subDays(1));

        return [
            'used_hour' => $hour,
            'used_day' => $day,
            'remaining_hour' => $provider->per_hour === null ? null : max(0, $provider->per_hour - $hour),
            'remaining_day' => $provider->per_day === null ? null : max(0, $provider->per_day - $day),
        ];
    }

    /**
     * Messages sent through the provider since the time.
     *
     * @param \Marketing\Model\Entity\MarketingProvider|null $provider Provider; null: CakePHP e-mail.
     * @param \Cake\I18n\DateTime $since Time.
     * @return int
     */
    private function sentSince(?MarketingProvider $provider, DateTime $since): int
    {
        return $this->Messages->find()
            ->where([
                $provider ? ['provider_id' => $provider->id] : ['provider_id IS' => null],
                'OR' => [
                    'sent >=' => $since,
                    [
                        'status IN' => [MarketingMessage::PROCESSING, MarketingMessage::UNKNOWN],
                        'claimed_at >=' => $since,
                    ],
                ],
            ])
            ->count();
    }

    /**
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @param bool $withData Include file bytes for delivery.
     * @return \Marketing\Lib\CampaignRenderer
     */
    private function renderer(MarketingCampaign $campaign, bool $withData = true): CampaignRenderer
    {
        $template = $campaign->template;
        if ($campaign->template_body === null && $template === null && $campaign->template_id) {
            /** @var \Marketing\Model\Entity\MarketingTemplate|null $template */
            $template = $this->fetchTable('Marketing.MarketingTemplates')->find()
                ->where(['id' => $campaign->template_id, 'owner_id' => $campaign->owner_id])
                ->first();
        }

        $files = $this->Campaigns->files($campaign->id, $withData);

        return new CampaignRenderer($campaign, $template, $files);
    }

    /**
     * The e-mail of a queued message.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @param \Marketing\Lib\CampaignRenderer $renderer Renderer.
     * @param \Marketing\Model\Entity\MarketingMessage $message Message.
     * @param array<string, \Marketing\Model\Entity\MarketingLink> $links Tracked links by URL.
     * @return \Marketing\Lib\Sender\OutgoingEmail
     */
    private function compose(
        MarketingCampaign $campaign,
        CampaignRenderer $renderer,
        MarketingMessage $message,
        array $links,
    ): OutgoingEmail {
        $unsubscribeUrl = Tracking::unsubscribeUrl($message->id);
        $track = $links === [] ? null : fn(string $url): ?string => isset($links[$url])
            ? Tracking::clickUrl($message->id, $links[$url]->id)
            : null;
        $rendered = $renderer->render(['email' => $message->email, 'name' => $message->name], $unsubscribeUrl, $track);

        return new OutgoingEmail(
            fromEmail: $campaign->from_email,
            fromName: $campaign->from_name,
            toEmail: $message->email,
            toName: $message->name,
            replyTo: $campaign->reply_to,
            subject: $renderer->subject(['email' => $message->email, 'name' => $message->name]),
            html: $rendered['html'],
            text: $rendered['text'],
            headers: self::bulkHeaders($campaign, $unsubscribeUrl),
            reference: $message->id,
            attachments: $renderer->attachments(),
        );
    }

    /**
     * Headers of bulk e-mail: one-click unsubscribe (RFC 8058) and the Feedback-ID of Gmail.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @param string $unsubscribeUrl Unsubscribe URL.
     * @return array<string, string>
     */
    public static function bulkHeaders(MarketingCampaign $campaign, string $unsubscribeUrl): array
    {
        return [
            'List-Unsubscribe' => '<' . $unsubscribeUrl . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            'Feedback-ID' => sprintf('%s:%s:marketing', substr($campaign->id, 0, 8), substr($campaign->owner_id, 0, 8)),
        ];
    }

    /**
     * Sends a test with working click redirects that do not affect campaign statistics.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @param string $email Address.
     * @return void
     * @throws \Marketing\Lib\Sender\SendException
     */
    public function sendTest(MarketingCampaign $campaign, string $email): void
    {
        $provider = $this->provider($campaign);
        if ($provider === false) {
            throw new SendException(__d('marketing', 'The provider of the campaign is inactive.'));
        }
        $unsubscribeUrl = Tracking::unsubscribeUrl(Tracking::TEST_MESSAGE);
        $renderer = $this->renderer($campaign);
        $renderer->checkImages();
        $rendered = $renderer->render(
            ['email' => $email, 'name' => null],
            $unsubscribeUrl,
            $campaign->track_clicks ? Tracking::testClickUrl(...) : null,
        );

        SenderFactory::create($provider)->send(new OutgoingEmail(
            fromEmail: $campaign->from_email,
            fromName: $campaign->from_name,
            toEmail: $email,
            toName: null,
            replyTo: $campaign->reply_to,
            subject: '[TEST] ' . $renderer->subject(['email' => $email, 'name' => null]),
            html: $rendered['html'],
            text: $rendered['text'],
            headers: self::bulkHeaders($campaign, $unsubscribeUrl),
            attachments: $renderer->attachments(),
        ));
    }
}
