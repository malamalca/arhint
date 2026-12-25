<?php
declare(strict_types=1);

namespace Payrolls\Model\Entity;

use Cake\I18n\Date;
use Cake\ORM\Entity;

/**
 * PayrollEmployee Entity: an employee with the data the pay calculation needs.
 *
 * @property bool $full_winter_allowance
 * @property string $id
 * @property string $owner_id
 * @property string|null $contact_id
 * @property string $name
 * @property string|null $tax_no
 * @property string|null $emso
 * @property string|null $street
 * @property string|null $zip
 * @property string|null $city
 * @property string|null $iban
 * @property string|null $bic
 * @property \Cake\I18n\Date|null $service_start
 * @property string|null $job_title
 * @property \Cake\I18n\Date|null $date_start
 * @property \Cake\I18n\Date|null $date_end
 * @property string|float $base_gross
 * @property string|float $weekly_hours
 * @property string|float|null $seniority_pct
 * @property bool $increased_allowance
 * @property int $children
 * @property int $children_special
 * @property int $other_dependents
 * @property string|float|null $meal_rate
 * @property string|float|null $commute_daily
 * @property string|float|null $commute_km
 * @property bool $active
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class PayrollEmployee extends Entity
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
     * Whether the seniority allowance is calculated from the start of service.
     *
     * @return bool
     */
    public function isSeniorityAutomatic(): bool
    {
        return $this->seniority_pct === null || $this->seniority_pct === '';
    }

    /**
     * Completed years of total service on the date; null without a start of service.
     *
     * @param \Cake\I18n\Date $on Date.
     * @return int|null
     */
    public function serviceYears(Date $on): ?int
    {
        if ($this->service_start === null) {
            return null;
        }

        return $this->service_start > $on ? 0 : (int)$this->service_start->diff($on)->y;
    }

    /**
     * Seniority allowance in % on the date: as entered, else completed years x rate per year.
     *
     * @param \Cake\I18n\Date $on Date.
     * @param float $perYear Allowance per completed year in %.
     * @return float
     */
    public function seniorityPct(Date $on, float $perYear): float
    {
        if (!$this->isSeniorityAutomatic()) {
            return (float)$this->seniority_pct;
        }

        return round((float)$this->serviceYears($on) * $perYear, 2);
    }

    /**
     * Data used by SalaryCalculator.
     *
     * @param \Cake\I18n\Date|null $on Date for the automatic seniority allowance; null: as entered.
     * @param float $perYear Seniority allowance per completed year in %.
     * @return array<string, mixed>
     */
    public function calculationData(?Date $on = null, float $perYear = 0.5): array
    {
        return [
            'base_gross' => (float)$this->base_gross,
            'weekly_hours' => (float)$this->weekly_hours,
            'seniority_pct' => $on === null ? (float)$this->seniority_pct : $this->seniorityPct($on, $perYear),
            'increased_allowance' => (bool)$this->increased_allowance,
            'children' => (int)$this->children,
            'children_special' => (int)$this->children_special,
            'other_dependents' => (int)$this->other_dependents,
            'meal_rate' => $this->meal_rate === null || $this->meal_rate === '' ? null : (float)$this->meal_rate,
            'commute_daily' => $this->commute_daily === null || $this->commute_daily === ''
                ? null : (float)$this->commute_daily,
            'commute_km' => $this->commute_km === null || $this->commute_km === '' ? null : (float)$this->commute_km,
        ];
    }

    /**
     * Address in one line.
     *
     * @return string
     */
    public function address(): string
    {
        return trim(implode(', ', array_filter([
            (string)$this->street,
            trim($this->zip . ' ' . $this->city),
        ])));
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return (string)$this->name;
    }
}
