<?php
declare(strict_types=1);

namespace Marketing\Model\Entity;

use Cake\ORM\Entity;
use Marketing\Lib\Tags;

/**
 * A campaign: one e-mail sent to the subscribers with its tags.
 *
 * @property string $id
 * @property string $owner_id
 * @property string $name
 * @property string $subject
 * @property string|null $from_name
 * @property string $from_email
 * @property string|null $reply_to
 * @property string|null $template_id
 * @property string|null $provider_id
 * @property string|null $tags Form input only.
 * @property array<\Marketing\Model\Entity\MarketingTag> $marketing_tags
 * @property string $tag_match
 * @property bool $crm_contacts
 * @property bool $track_clicks
 * @property string|null $content
 * @property string $status
 * @property string|null $template_body
 * @property string|null $template_styles
 * @property \Cake\I18n\DateTime|null $archived
 * @property \Cake\I18n\DateTime|null $scheduled
 * @property \Cake\I18n\DateTime|null $started
 * @property \Cake\I18n\DateTime|null $finished
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 * @property \Marketing\Model\Entity\MarketingTemplate|null $template
 * @property \Marketing\Model\Entity\MarketingProvider|null $provider
 */
class MarketingCampaign extends Entity
{
    public const DRAFT = 'draft';
    public const SCHEDULED = 'scheduled';
    public const SENDING = 'sending';
    public const PAUSED = 'paused';
    public const FAILED = 'failed';
    public const REVIEW = 'review';
    public const SENT = 'sent';
    public const CANCELLED = 'cancelled';

    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
        'owner_id' => false,
        'marketing_tags' => false,
        'attachments' => false,
        'status' => false,
        'template_body' => false,
        'template_styles' => false,
        'archived' => false,
        'started' => false,
        'finished' => false,
    ];

    /**
     * @return array<string, string>
     */
    public static function tagModes(): array
    {
        return [
            'any' => __d('marketing', 'Any selected tag'),
            'all' => __d('marketing', 'All selected tags'),
            'none' => __d('marketing', 'None of the selected tags'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return [
            self::DRAFT => __d('marketing', 'Draft'),
            self::SCHEDULED => __d('marketing', 'Scheduled'),
            self::SENDING => __d('marketing', 'Sending'),
            self::PAUSED => __d('marketing', 'Paused'),
            self::FAILED => __d('marketing', 'Failed'),
            self::REVIEW => __d('marketing', 'Check delivery'),
            self::SENT => __d('marketing', 'Sent'),
            self::CANCELLED => __d('marketing', 'Cancelled'),
        ];
    }

    /**
     * @return bool
     */
    public function canArchive(): bool
    {
        return $this->archived === null && in_array($this->status, [
            self::SENT, self::CANCELLED, self::FAILED, self::REVIEW,
        ], true);
    }

    /**
     * Copy only editable content. A new draft has no schedule, delivery history or frozen template.
     *
     * @return array<string, mixed>
     */
    public function draftData(): array
    {
        return $this->extract([
            'subject', 'from_name', 'from_email', 'reply_to', 'template_id', 'provider_id', 'tag_match',
            'crm_contacts', 'track_clicks', 'content',
        ]) + ['name' => __d('marketing', '{0} (copy)', $this->name), 'tags' => implode(', ', $this->tagList())];
    }

    /**
     * Content, subject and recipients may change only before sending starts.
     *
     * @return bool
     */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::DRAFT, self::SCHEDULED], true);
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
        return (string)$this->name;
    }
}
