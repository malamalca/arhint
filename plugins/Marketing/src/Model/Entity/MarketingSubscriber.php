<?php
declare(strict_types=1);

namespace Marketing\Model\Entity;

use Cake\ORM\Entity;
use Marketing\Lib\Tags;

/**
 * A recipient of campaigns.
 *
 * @property string $id
 * @property string $owner_id
 * @property string|null $contact_id
 * @property string $email
 * @property string|null $name
 * @property string|null $tags Form input only.
 * @property array<\Marketing\Model\Entity\MarketingTag> $marketing_tags
 * @property string $status
 * @property \Cake\I18n\DateTime|null $status_changed
 * @property string|null $status_reason
 * @property string|null $consent_source
 * @property \Cake\I18n\DateTime|null $consent_at
 * @property string|null $notes
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class MarketingSubscriber extends Entity
{
    public const SUBSCRIBED = 'subscribed';
    public const UNSUBSCRIBED = 'unsubscribed';
    public const BOUNCED = 'bounced';
    public const COMPLAINED = 'complained';

    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
        'owner_id' => false,
        'marketing_tags' => false,
    ];

    /**
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return [
            self::SUBSCRIBED => __d('marketing', 'Subscribed'),
            self::UNSUBSCRIBED => __d('marketing', 'Unsubscribed'),
            self::BOUNCED => __d('marketing', 'Bounced'),
            self::COMPLAINED => __d('marketing', 'Complained'),
        ];
    }

    /**
     * @return array<string>
     */
    public function tagList(): array
    {
        return Tags::toList(array_column($this->marketing_tags ?? [], 'name'));
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->name ? sprintf('%s <%s>', $this->name, $this->email) : (string)$this->email;
    }
}
