<?php
declare(strict_types=1);

namespace App\Model\Entity;

use App\Lib\AISerializableInterface;
use Cake\ORM\Entity;

/**
 * TasksFolder Entity.
 *
 * @property string $id
 * @property string $owner_id
 * @property \App\Model\Entity\User $owner
 * @property string $title
 * @property int $sort
 * @property bool $user_created False for the default folder of the company
 * @property bool|null $is_default Set by TasksFoldersTable for the default folder
 * @property-read string $display_title
 * @property \Cake\I18n\DateTime $created
 * @property \Cake\I18n\DateTime $modified
 */
class TasksFolder extends Entity implements AISerializableInterface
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
        '*' => true,
        'id' => false,
    ];

    /**
     * Magic method __toString
     *
     * @return string
     */
    public function __toString(): string
    {
        return $this->display_title;
    }

    /**
     * Title shown to the user: the default folder of the company has a fixed, translated name.
     *
     * @return string
     */
    protected function _getDisplayTitle(): string
    {
        return $this->get('is_default') ? __d('tasks', 'Default Folder') : (string)$this->title;
    }

    /**
     * @inheritDoc
     */
    public function toAIArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
        ];
    }
}
