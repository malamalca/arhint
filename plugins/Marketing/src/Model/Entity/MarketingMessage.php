<?php
declare(strict_types=1);

namespace Marketing\Model\Entity;

use Cake\ORM\Entity;

/**
 * One e-mail of a campaign to one subscriber; the queue of the sender.
 *
 * @property string $id
 * @property string $campaign_id
 * @property string|null $subscriber_id
 * @property string|null $contact_id
 * @property string $email
 * @property string|null $name
 * @property string $status
 * @property int $attempts
 * @property \Cake\I18n\DateTime|null $claimed_at
 * @property \Cake\I18n\DateTime|null $next_attempt
 * @property string|null $error
 * @property string|null $provider_id
 * @property string|null $provider_message_id
 * @property \Cake\I18n\DateTime|null $sent
 * @property \Cake\I18n\DateTime|null $unsubscribed_at
 * @property int $clicks
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 * @property \Marketing\Model\Entity\MarketingCampaign|null $campaign
 * @property \Marketing\Model\Entity\MarketingSubscriber|null $subscriber
 */
class MarketingMessage extends Entity
{
    public const QUEUED = 'queued';
    public const PROCESSING = 'processing';
    public const UNKNOWN = 'unknown';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';
    public const BOUNCED = 'bounced';
    public const COMPLAINED = 'complained';

    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
    ];

    /**
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return [
            self::QUEUED => __d('marketing', 'Queued'),
            self::PROCESSING => __d('marketing', 'Sending'),
            self::UNKNOWN => __d('marketing', 'Delivery unknown'),
            self::SENT => __d('marketing', 'Sent'),
            self::FAILED => __d('marketing', 'Failed'),
            self::SKIPPED => __d('marketing', 'Skipped'),
            self::BOUNCED => __d('marketing', 'Bounced'),
            self::COMPLAINED => __d('marketing', 'Complained'),
        ];
    }
}
