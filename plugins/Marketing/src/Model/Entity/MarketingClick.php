<?php
declare(strict_types=1);

namespace Marketing\Model\Entity;

use Cake\ORM\Entity;

/**
 * One click of a recipient on a tracked link.
 *
 * @property string $id
 * @property string $campaign_id
 * @property string $link_id
 * @property string $message_id
 * @property string|null $ip
 * @property string|null $user_agent
 * @property bool $is_bot
 * @property string|null $bot_reason
 * @property int $bot_score
 * @property bool $analyzed
 * @property \Cake\I18n\DateTime|null $created
 */
class MarketingClick extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
    ];
}
