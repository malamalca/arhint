<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use Cake\I18n\DateTime;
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
