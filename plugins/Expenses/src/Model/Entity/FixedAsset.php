<?php
declare(strict_types=1);

namespace Expenses\Model\Entity;

use Cake\ORM\Entity;

/**
 * FixedAsset Entity: one item of the fixed assets register.
 *
 * @property string $id
 * @property string $owner_id
 * @property string|null $no
 * @property string $title
 * @property int $account_id
 * @property int $correction_account_id
 * @property int $expense_account_id
 * @property \Cake\I18n\Date|null $date_acquired
 * @property \Cake\I18n\Date $date_in_use
 * @property \Cake\I18n\Date|null $date_disposed
 * @property string|float $cost
 * @property string|float $rate
 * @property string|float $opening_depreciation
 * @property string|null $descript
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 * @property \Expenses\Model\Entity\Account|null $account
 */
class FixedAsset extends Entity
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
        return trim(($this->no ? $this->no . ' ' : '') . $this->title);
    }
}
