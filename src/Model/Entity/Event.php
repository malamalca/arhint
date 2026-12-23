<?php
declare(strict_types=1);

namespace App\Model\Entity;

use App\Lib\AISerializableInterface;
use Cake\ORM\Entity;

/**
 * Event Entity
 *
 * @property string $id
 * @property string|null $calendar_id
 * @property string|null $dav_uri
 * @property string|null $dav_uid
 * @property string|null $title
 * @property string|null $location
 * @property string|null $body
 * @property bool $all_day
 * @property \Cake\I18n\DateTime|null $dat_start
 * @property \Cake\I18n\DateTime|null $dat_end
 * @property int|null $reminder
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 *
 * @property \App\Model\Entity\User $user
 */
class Event extends Entity implements AISerializableInterface
{
    /**
     * Fields that can be mass assigned using newEntity() or patchEntity().
     *
     * Note that when '*' is set to true, this allows all unspecified fields to
     * be mass assigned. For security purposes, it is advised to set '*' to false
     * (or remove it), and explicitly make individual fields accessible as needed.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'calendar_id' => true,
        'title' => true,
        'location' => true,
        'body' => true,
        'all_day' => true,
        'dat_start' => true,
        'dat_end' => true,
        'reminder' => true,
        'created' => true,
        'modified' => true,
        'owner' => true,
        'user' => true,
    ];

    /**
     * @inheritDoc
     */
    public function toAIArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'dat_start' => $this->dat_start ? (string)$this->dat_start : null,
            'dat_end' => $this->dat_end ? (string)$this->dat_end : null,
            'all_day' => $this->all_day,
            'location' => $this->location,
            'body' => $this->body,
            'reminder' => $this->reminder,
        ];
    }
}
