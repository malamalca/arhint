<?php
declare(strict_types=1);

namespace Payrolls\Model\Entity;

use Cake\ORM\Entity;

/**
 * PayrollRun Entity: payroll of one month.
 *
 * @property bool $paid
 * @property string $id
 * @property string $owner_id
 * @property string $kind
 * @property \Cake\I18n\Date $period
 * @property \Cake\I18n\Date $payment_date
 * @property string|null $payment_reference
 * @property string $title
 * @property string|float $fund_hours
 * @property string|float $holiday_hours
 * @property string $status
 * @property string|null $booking_order_id
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 * @property array<\Payrolls\Model\Entity\PayrollSlip> $payroll_slips
 */
class PayrollRun extends Entity
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_BOOKED = 'booked';

    public const KIND_SALARY = 'salary';
    public const KIND_OTHER = 'other';

    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'title' => true,
        'payment_date' => true,
        'payment_reference' => true,
        'fund_hours' => true,
        'holiday_hours' => true,
    ];

    /**
     * Whether slips may still change.
     *
     * @return bool
     */
    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * Whether this is a run of other income (winter allowance, performance bonus).
     *
     * @return bool
     */
    public function isOther(): bool
    {
        return $this->kind === self::KIND_OTHER;
    }

    /**
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return [
            self::KIND_SALARY => __d('payrolls', 'Salary'),
            self::KIND_OTHER => __d('payrolls', 'Winter allowance and performance bonus'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_DRAFT => __d('payrolls', 'Draft'),
            self::STATUS_BOOKED => __d('payrolls', 'Booked'),
        ];
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return (string)$this->title;
    }
}
