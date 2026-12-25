<?php
declare(strict_types=1);

namespace Payrolls\Lib;

use Cake\I18n\Date;
use Payrolls\Model\Entity\PayrollRun;
use Payrolls\Model\Table\PayrollRunsTable;
use RuntimeException;

/**
 * Winter entitlement follows the employment year. The joint tax limit follows the payment year.
 * Only confirmed payments consume either amount. Read the history once for the whole run.
 */
final class OtherIncomeHistory
{
    /**
     * @var array<string, array{used_winter: float, used_tax_free: float}>
     */
    private array $used = [];

    /**
     * During finalization an unresolved payment must not silently change the available exemption.
     */
    public function __construct(PayrollRunsTable $runs, PayrollRun $run, bool $finalizing = false)
    {
        if (!$run->isOther()) {
            return;
        }

        $year = $run->period->format('Y');
        $paidYear = $run->payment_date->format('Y');
        $others = $runs->find()->where([
            'owner_id' => $run->owner_id,
            'kind' => PayrollRun::KIND_OTHER,
            'status' => PayrollRun::STATUS_BOOKED,
            'id !=' => $run->id,
            'OR' => [
                ['period >=' => new Date($year . '-01-01'), 'period <=' => new Date($year . '-12-31')],
                [
                    'payment_date >=' => new Date($paidYear . '-01-01'),
                    'payment_date <=' => new Date($paidYear . '-12-31'),
                ],
            ],
        ])->contain(['PayrollSlips']);

        foreach ($others as $other) {
            /** @var \Payrolls\Model\Entity\PayrollRun $other */
            if ($other->payment_date > $run->payment_date || !$other->paid) {
                if ($finalizing) {
                    throw new RuntimeException(__d(
                        'payrolls',
                        'Check payment order. Confirm earlier payments or reopen later bookings first.',
                    ));
                }
                continue;
            }
            foreach ($other->payroll_slips as $slip) {
                $data = $slip->resultData();
                if (!isset($data['winter_exempt'], $data['tax_free'])) {
                    throw new RuntimeException(__d(
                        'payrolls',
                        'Inconsistent payroll totals. Recalculate the payroll.',
                    ));
                }
                $id = $slip->employee_id;
                $this->used[$id] ??= ['used_winter' => 0.0, 'used_tax_free' => 0.0];
                if ($other->period->format('Y') === $year) {
                    $this->used[$id]['used_winter'] += (float)$data['winter_exempt'];
                }
                if ($other->payment_date->format('Y') === $paidYear) {
                    $this->used[$id]['used_tax_free'] += (float)$data['tax_free'];
                }
            }
        }
    }

    /**
     * @return array{used_winter: float, used_tax_free: float}
     */
    public function forEmployee(string $id): array
    {
        return [
            'used_winter' => round($this->used[$id]['used_winter'] ?? 0.0, 2),
            'used_tax_free' => round($this->used[$id]['used_tax_free'] ?? 0.0, 2),
        ];
    }
}
