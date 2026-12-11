<?php
declare(strict_types=1);

namespace Expenses\Model\Entity;

use Cake\ORM\Entity;

/**
 * BookingLock Entity: date until which the company's ledger is locked.
 *
 * @property string $id
 * @property string $owner_id
 * @property \Cake\I18n\Date|null $locked_until
 * @property string|null $user_id
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class BookingLock extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'locked_until' => true,
        'user_id' => true,
    ];
}
