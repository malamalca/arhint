<?php
declare(strict_types=1);

namespace Marketing\Model\Entity;

use Cake\ORM\Entity;

/**
 * E-mail template: HTML of the body with placeholders and CSS for the head.
 *
 * @property string $id
 * @property string $owner_id
 * @property string $title
 * @property string|null $body
 * @property string|null $styles
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class MarketingTemplate extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
        'owner_id' => false,
    ];

    /**
     * @return string
     */
    public function __toString(): string
    {
        return (string)$this->title;
    }
}
