<?php
declare(strict_types=1);

namespace Marketing\Model\Entity;

use Cake\ORM\Entity;

/**
 * A link in the content of a campaign whose clicks are counted.
 *
 * @property string $id
 * @property string $campaign_id
 * @property string $url
 * @property string $url_hash
 * @property int $position
 * @property int $clicks
 * @property int $unique_clicks
 * @property int $bot_clicks
 * @property \Cake\I18n\DateTime|null $created
 */
class MarketingLink extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
    ];
}
