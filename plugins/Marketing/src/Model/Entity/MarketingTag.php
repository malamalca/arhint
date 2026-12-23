<?php
declare(strict_types=1);

namespace Marketing\Model\Entity;

use Cake\ORM\Entity;

/**
 * @property string $id
 * @property string $owner_id
 * @property string $name
 * @property string $color
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class MarketingTag extends Entity
{
    public const DEFAULT_COLOR = '#546e7a';

    /**
     * @var array<string, bool>
     */
    protected array $_accessible = ['name' => true, 'color' => true];
}
