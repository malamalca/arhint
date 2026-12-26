<?php
declare(strict_types=1);

namespace Crm\Model\Entity;

use Cake\ORM\Entity;
use JsonException;

/**
 * AdremasContact Entity.
 *
 * @property string $id
 * @property array $attachments
 * @property string|null $owner_id
 * @property string|null $adrema_id
 * @property string|null $contact_id
 * @property string|null $contacts_address_id
 * @property string|null $contacts_email_id
 * @property string|null $descript
 * @property array|null $user_data
 * @property array|null $data
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 * @property \Crm\Model\Entity\Contact|null $contact
 * @property \Crm\Model\Entity\ContactsAddress|null $contacts_address
 * @property \Crm\Model\Entity\ContactsEmail|null $contacts_email
 */
class AdremasContact extends Entity
{
    /**
     * Returns normalized email address of the recipient.
     *
     * @return string
     */
    public function deliveryAddress(): string
    {
        return strtolower(trim((string)($this->contacts_email->email ?? '')));
    }

    /** Older mailing lists may have independent, mismatched foreign keys. */
    public function belongsToMailing(Adrema $adrema): bool
    {
        return $this->adrema_id === $adrema->id
            && $adrema->owner_id
            && $this->contact
            && $this->contact->owner_id === $adrema->owner_id
            && $this->contact->id === $this->contact_id
            && (!$this->contacts_email || $this->contacts_email->contact_id === $this->contact_id)
            && (!$this->contacts_address || $this->contacts_address->contact_id === $this->contact_id);
    }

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
     * Decode user values JSON
     *
     * @return array<string, mixed>|null Decoded values or empty string on failure
     */
    protected function _getUserData(): ?array
    {
        if (empty($this->descript)) {
            return null;
        }
        try {
            return json_decode($this->descript, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return null;
        }
    }
}
