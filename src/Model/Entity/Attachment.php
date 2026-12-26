<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\Core\Configure;
use Cake\ORM\Entity;

/**
 * Attachment Entity.
 *
 * @property string $id
 * @property string|null $foreign_id
 * @property string|null $model
 * @property string|null $filename
 * @property string $original This is temporary, only used during conversion
 * @property string $document_id This is temporary, only used during conversion
 * @property string|null $ext
 * @property string|null $mimetype
 * @property int|null $filesize
 * @property string|null $description
 * @property \Cake\I18n\DateTime|null $ai_processed When the text was analysed
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class Attachment extends Entity
{
    /**
     * Fields that can be mass assigned using newEntity() or patchEntity().
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
    ];

    /**
     * Checks if attachment belongs to a mailing or to one of its recipients.
     *
     * @return bool
     */
    public function isAdremaAttachment(): bool
    {
        return in_array($this->model, ['Adrema', 'AdremasContact'], true)
            || str_starts_with((string)$this->model, 'Adrema.');
    }

    /**
     * Returns full path for attachment
     *
     * @return string
     */
    public function getFilePath(): string
    {
        // A campaign's original filename is a CID reference. Keep it stable across copies.
        $name = $this->model === 'MarketingCampaign' ? $this->id . '.' . $this->ext : $this->filename;

        return Configure::read('App.uploadFolder') . DS . $this->model . DS . $name;
    }
}
