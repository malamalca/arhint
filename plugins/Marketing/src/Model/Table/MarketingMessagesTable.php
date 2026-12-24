<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingMessage;
use Marketing\Model\Entity\MarketingSubscriber;
use RuntimeException;

/**
 * @property \Marketing\Model\Table\MarketingCampaignsTable&\Cake\ORM\Association\BelongsTo $Campaigns
 * @property \Marketing\Model\Table\MarketingSubscribersTable&\Cake\ORM\Association\BelongsTo $Subscribers
 * @method \Marketing\Model\Entity\MarketingMessage newEmptyEntity()
 * @method \Marketing\Model\Entity\MarketingMessage get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 */
class MarketingMessagesTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('marketing_messages');
        $this->setDisplayField('email');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Campaigns', [
            'className' => 'Marketing.MarketingCampaigns',
            'foreignKey' => 'campaign_id',
            'propertyName' => 'campaign',
        ]);
        $this->belongsTo('Subscribers', [
            'className' => 'Marketing.MarketingSubscribers',
            'foreignKey' => 'subscriber_id',
            'propertyName' => 'subscriber',
        ]);
    }

    /**
     * Lock the campaign first, in the same order as cancellation. Never hold a lock across network I/O.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @param \Marketing\Model\Entity\MarketingMessage $message Queued message.
     * @param string|null $providerId Provider.
     * @return string|null Processing, skipped, empty if handled elsewhere, or null to stop the batch.
     */
    public function claim(MarketingCampaign $campaign, MarketingMessage $message, ?string $providerId): ?string
    {
        return $this->getConnection()->transactional(function () use ($campaign, $message, $providerId): ?string {
            if ($this->lockedStatus($campaign->id) !== MarketingCampaign::SENDING) {
                return null;
            }

            $crm = $campaign->crm_contacts;
            $subscriber = !$crm && !$message->subscriber_id ? null : $this->Subscribers->find()
                ->select(['id', 'email', 'status'])
                ->where(['owner_id' => $campaign->owner_id])
                ->where($crm ? ['email' => $message->email] : ['id' => $message->subscriber_id])
                ->epilog('FOR UPDATE')
                ->first();
            $now = DateTime::now();
            $eligible = $subscriber && $subscriber->status === MarketingSubscriber::SUBSCRIBED
                && $subscriber->email === $message->email;
            if ($crm) {
                $contact = $message->contact_id
                    ? $this->Subscribers->crmRows($campaign->owner_id, [$message->contact_id], 'T')[0] ?? null
                    : null;
                $eligible = $contact && $contact['email'] === $message->email
                    && (!$subscriber || $subscriber->status === MarketingSubscriber::SUBSCRIBED)
                    && (!$message->subscriber_id || $message->subscriber_id === $subscriber?->id);
            }
            $values = $eligible ? [
                'status' => MarketingMessage::PROCESSING,
                'claimed_at' => $now,
                'provider_id' => $providerId,
            ] : [
                'status' => MarketingMessage::SKIPPED,
                'error' => $subscriber && $subscriber->email === $message->email
                    && $subscriber->status !== MarketingSubscriber::SUBSCRIBED
                    ? $subscriber->status : 'Recipient deleted or address changed',
            ];
            $affected = $this->updateAll($values + ['modified' => $now], [
                'id' => $message->id,
                'campaign_id' => $campaign->id,
                'status' => MarketingMessage::QUEUED,
                'attempts' => $message->attempts,
                'OR' => ['next_attempt IS' => null, 'next_attempt <=' => $now],
            ]);

            return $affected === 1 ? $values['status'] : '';
        });
    }

    /**
     * Persist the result only for the current claim. A cancellation during a send must also stop retries.
     *
     * @param \Marketing\Model\Entity\MarketingMessage $message Claimed message.
     * @param array<string, mixed> $values Provider result.
     * @return void
     */
    public function complete(MarketingMessage $message, array $values): void
    {
        $this->getConnection()->transactional(function () use ($message, $values): void {
            $status = $this->lockedStatus($message->campaign_id);
            if ($values['status'] === MarketingMessage::QUEUED && $status === MarketingCampaign::CANCELLED) {
                $values = ['status' => MarketingMessage::SKIPPED, 'error' => 'cancelled'];
            }
            $affected = $this->updateAll($values + ['modified' => DateTime::now()], [
                'id' => $message->id,
                'status' => MarketingMessage::PROCESSING,
            ]);
            if ($affected !== 1) {
                // A webhook may arrive before the send response. Keep its more specific status.
                $feedback = ['id' => $message->id, 'status IN' => [
                    MarketingMessage::BOUNCED, MarketingMessage::COMPLAINED,
                ]];
                if ($this->exists($feedback)) {
                    unset($values['status'], $values['error']);
                    $this->updateAll($values + ['sent' => DateTime::now()], $feedback);

                    return;
                }
                throw new RuntimeException('Cannot record delivery for message ' . $message->id);
            }
        });
    }

    /**
     * @param string $id Campaign.
     * @return string|null
     */
    private function lockedStatus(string $id): ?string
    {
        return $this->Campaigns->find()->select(['status'])->where(['id' => $id])
            ->epilog('FOR UPDATE')->first()?->status;
    }

    /**
     * Attribute only a confirmed change of subscription to its original message.
     * A provider can also unsubscribe an address without identifying the message.
     *
     * @param string $ownerId Company.
     * @param string $email Recipient.
     * @param string $reason Source of the unsubscribe.
     * @param bool $crm Whether the recipient was targeted through CRM.
     * @param string|null $messageId Signed link or provider reference.
     * @param string|null $providerId Provider reporting an unsubscribe.
     * @return bool Whether the subscription changed.
     */
    public function unsubscribe(
        string $ownerId,
        string $email,
        string $reason,
        bool $crm,
        ?string $messageId,
        ?string $providerId = null,
    ): bool {
        return $this->getConnection()->transactional(function () use (
            $ownerId,
            $email,
            $reason,
            $crm,
            $messageId,
            $providerId,
        ): bool {
            $changed = $this->Subscribers->suppress($ownerId, $email, MarketingSubscriber::UNSUBSCRIBED, $reason, $crm);
            if ($changed && $messageId) {
                $conditions = ['id' => $messageId, 'email' => $email, 'unsubscribed_at IS' => null];
                if ($providerId !== null) {
                    $conditions['provider_id'] = $providerId;
                    $conditions['status IN'] = [
                        MarketingMessage::SENT, MarketingMessage::PROCESSING, MarketingMessage::UNKNOWN,
                    ];
                }
                $this->updateAll(['unsubscribed_at' => DateTime::now()], $conditions);
            }

            return $changed;
        });
    }

    /**
     * @param \Marketing\Model\Entity\MarketingSubscriber $subscriber Subscriber.
     * @return array
     */
    public function historyConditions(MarketingSubscriber $subscriber): array
    {
        return [
            'Campaigns.owner_id' => $subscriber->owner_id,
            'OR' => [
                'MarketingMessages.subscriber_id' => $subscriber->id,
                // A CRM unsubscribe can create the subscriber after the message was sent.
                [
                    'MarketingMessages.subscriber_id IS' => null,
                    'MarketingMessages.contact_id IS NOT' => null,
                    'MarketingMessages.email' => $subscriber->email,
                    'MarketingMessages.unsubscribed_at IS NOT' => null,
                ],
            ],
        ];
    }

    /**
     * Page over all event types together, independently of the campaign history page.
     *
     * @param \Marketing\Model\Entity\MarketingSubscriber $subscriber Subscriber.
     * @param bool $hasUnsubscribe The current status change already has a message event.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function activity(MarketingSubscriber $subscriber, bool $hasUnsubscribe): SelectQuery
    {
        $db = $this->getConnection();
        $history = $db->selectQuery()->from(['MarketingMessages' => $this->getTable()])
            ->innerJoin(['Campaigns' => 'marketing_campaigns'], 'Campaigns.id = MarketingMessages.campaign_id')
            ->where($this->historyConditions($subscriber));
        $null = $history->expr('NULL');
        $message = [
            'id' => 'MarketingMessages.id', 'campaign_id' => 'Campaigns.id',
            'title' => 'Campaigns.name', 'detail' => $null,
        ];
        $events = (clone $history)->select([
            'created' => 'MarketingMessages.sent', 'kind' => "'sent'",
        ] + $message)->where(['MarketingMessages.sent IS NOT' => null]);
        $events->unionAll((clone $history)->select([
            'created' => 'MarketingMessages.unsubscribed_at', 'kind' => "'unsubscribed'",
        ] + $message)->where(['MarketingMessages.unsubscribed_at IS NOT' => null]));
        $events->unionAll((clone $history)->select([
            'created' => 'MarketingMessages.modified', 'kind' => "'failed'",
        ] + $message)->where([
            'MarketingMessages.status' => MarketingMessage::FAILED, 'MarketingMessages.modified IS NOT' => null,
        ]));
        $events->unionAll((clone $history)->select([
            'created' => 'Clicks.created', 'kind' => "'click'", 'id' => 'Clicks.id',
            'campaign_id' => 'Campaigns.id', 'title' => 'Campaigns.name', 'detail' => 'Links.url',
        ])->innerJoin(['Clicks' => 'marketing_clicks'], [
            'Clicks.message_id = MarketingMessages.id', 'Clicks.campaign_id = Campaigns.id',
        ])->innerJoin(['Links' => 'marketing_links'], [
            'Links.id = Clicks.link_id', 'Links.campaign_id = Campaigns.id',
        ])->where(['Clicks.is_bot' => false, 'Clicks.created IS NOT' => null]));

        $profile = ['created' => "'added'", 'consent_at' => "'consent'"];
        if (!$hasUnsubscribe && $subscriber->status_changed) {
            $profile['status_changed'] = 'status';
        }
        foreach ($profile as $time => $kind) {
            $events->unionAll($db->selectQuery()->from('marketing_subscribers')->select([
                'created' => $time, 'kind' => $kind, 'id' => 'id',
                'campaign_id' => $null, 'title' => $null, 'detail' => $time === 'consent_at' ? 'consent_source' : $null,
            ])->where(['id' => $subscriber->id, 'owner_id' => $subscriber->owner_id, $time . ' IS NOT' => null]));
        }

        return $this->find()->from(['MarketingMessages' => $events], true)
            ->select(['id', 'created', 'kind', 'campaign_id', 'title', 'detail'])
            ->orderByDesc('created')
            ->orderByAsc($history->expr(
                "CASE kind WHEN 'unsubscribed' THEN 1 WHEN 'click' THEN 2 WHEN 'sent' THEN 3 ELSE 4 END",
            ))
            ->orderBy(['kind' => 'DESC', 'id' => 'DESC'])->disableHydration();
    }

    /**
     * Aggregate per status so the sent denominator matches the campaign detail.
     * Multiple clicks in one message count once.
     *
     * @param string $ownerId Company.
     * @param \Cake\I18n\DateTime|null $since First included campaign start.
     * @return array<string, array>
     */
    public function comparison(string $ownerId, ?DateTime $since): array
    {
        $query = $this->find()->innerJoinWith('Campaigns');
        $fields = [
            'Campaigns.id', 'Campaigns.name', 'Campaigns.started', 'Campaigns.track_clicks', 'MarketingMessages.status',
        ];
        $query->select([
            'campaign' => 'Campaigns.id', 'title' => 'Campaigns.name', 'started' => 'Campaigns.started',
            'tracking' => 'Campaigns.track_clicks', 'status' => 'MarketingMessages.status',
            'amount' => $query->func()->count('*'),
            'clicked' => $query->func()->sum($query->expr('CASE WHEN MarketingMessages.clicks > 0 THEN 1 ELSE 0 END')),
            'optouts' => $query->func()->count('MarketingMessages.unsubscribed_at'),
        ])->where(['Campaigns.owner_id' => $ownerId, 'Campaigns.started IS NOT' => null])
            ->groupBy($fields)->orderByDesc('Campaigns.started')->orderByAsc('Campaigns.id')->disableHydration();
        if ($since) {
            $query->where(['Campaigns.started >=' => $since]);
        }
        $result = [];
        $sentStatuses = [MarketingMessage::SENT, MarketingMessage::BOUNCED, MarketingMessage::COMPLAINED];
        foreach ($query as $item) {
            $id = $item['campaign'];
            $result[$id] ??= [
                'name' => $item['title'], 'started' => $item['started'], 'tracking' => $item['tracking'],
                'sent' => 0, 'tracked' => 0, 'clicked' => 0, 'bounced' => 0, 'unsubscribed' => 0, 'failed' => 0,
            ];
            $status = $item['status'];
            $amount = (int)$item['amount'];
            if (in_array($status, $sentStatuses, true)) {
                $result[$id]['sent'] += $amount;
                if ($item['tracking']) {
                    $result[$id]['tracked'] += $amount;
                    $result[$id]['clicked'] += (int)$item['clicked'];
                }
            }
            if ($status === MarketingMessage::BOUNCED || $status === MarketingMessage::FAILED) {
                $result[$id][$status] += $amount;
            }
            $result[$id]['unsubscribed'] += (int)$item['optouts'];
        }

        return $result;
    }

    /**
     * Number of messages of each status of a campaign.
     *
     * @param string $campaignId Campaign.
     * @return array<string, int>
     */
    public function statusCounts(string $campaignId): array
    {
        $rows = $this->find()
            ->select(['status', 'cnt' => $this->find()->func()->count('*')])
            ->where(['campaign_id' => $campaignId])
            ->groupBy(['status'])
            ->disableHydration()
            ->all();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string)$row['status']] = (int)$row['cnt'];
        }

        return $counts;
    }
}
