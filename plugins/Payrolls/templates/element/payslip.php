<?php
/**
 * Payslip (plačilna lista), laid out like the payslips sent to employees.
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollRun $run
 * @var \Payrolls\Model\Entity\PayrollSlip $slip
 * @var array<string, string> $company
 */

use Payrolls\Lib\PayrollService;
use Payrolls\Lib\SalaryCalculator;

$r = $slip->resultData();
$employee = $r['employee'] ?? [];
$other = $run->isOther();
$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$pct = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]) . ' %';
$hrs = fn($v) => $this->Number->format((float)$v, ['places' => 0, 'precision' => 2]);

$row = fn(string $label, $amount, string $extra = '', string $class = '') => sprintf(
    '<tr class="%s"><td>%s</td><td class="right-align">%s</td><td class="right-align">%s</td></tr>',
    $class,
    h($label),
    h($extra),
    $amount === null ? '' : $fmt($amount),
);

$lines = [];
$pay = $r['pay'] ?? [];
$hours = $r['hours'] ?? [];
if ($other) {
    if (!empty($pay['winter'])) {
        $lines[] = $row('ZR ' . __d('payrolls', 'Winter allowance'), $pay['winter']);
    }
    if (!empty($pay['performance'])) {
        $lines[] = $row('PU ' . __d('payrolls', 'Performance bonus'), $pay['performance']);
    }
} else {
    $lines[] = $row(__d('payrolls', 'Regular work'), $pay['work'] ?? 0, $hrs($hours['worked'] ?? 0) . ' h');
    $items = [
        'overtime' => __d('payrolls', 'Overtime'),
        'holiday' => __d('payrolls', 'Public holidays'),
        'vacation' => __d('payrolls', 'Annual leave'),
    ];
    foreach ($items as $key => $label) {
        if (!empty($pay[$key])) {
            $lines[] = $row($label, $pay[$key], $hrs($hours[$key]) . ' h');
        }
    }
    if (!empty($pay['sick'])) {
        $lines[] = $row(
            __d('payrolls', 'Sick leave'),
            $pay['sick'],
            $hrs($hours['sick']) . ' h, ' . $hrs($r['input']['sick_pct'] ?? 80) . ' %',
        );
    }
    if (!empty($pay['bonus'])) {
        $lines[] = $row(__d('payrolls', 'Bonus'), $pay['bonus']);
    }
    if (!empty($pay['meal_taxable'])) {
        $lines[] = $row(__d('payrolls', 'Meal allowance above the tax-free amount'), $pay['meal_taxable']);
    }
    if (!empty($pay['commute_taxable'])) {
        $lines[] = $row(__d('payrolls', 'Commuting reimbursement above the tax-free amount'), $pay['commute_taxable']);
    }
    if (!empty($r['seniority'])) {
        $lines[] = $row(
            __d('payrolls', 'of which seniority allowance'),
            null,
            $hrs($employee['seniority_pct'] ?? 0) . ' %: ' . $fmt($r['seniority']),
        );
    }
}
$paidHours = array_sum(array_intersect_key($hours, array_flip(['worked', 'holiday', 'vacation', 'sick'])));
$lines[] = $row(
    __d('payrolls', 'Total gross payment'),
    $r['gross'] ?? 0,
    $hrs($paidHours) . ' ' . __d('payrolls', 'hours'),
    'total',
);

$rates = $r['rates'] ?? [];
$contributions = [];
$employeeRate = 0.0;
foreach (SalaryCalculator::CONTRIBUTIONS as $key => $label) {
    if (!array_key_exists($key, $r['employee_contributions'] ?? [])) {
        continue;
    }
    $rate = (float)($rates['employee'][$key] ?? 0);
    $employeeRate += $rate;
    $contributions[] = $row(
        __d('payrolls', 'Employee contribution {0}', $label),
        $r['employee_contributions'][$key],
        $rate ? $pct($rate) : '',
    );
}
if (!empty($r['ozp'])) {
    $contributions[] = $row(__d('payrolls', 'Compulsory health contribution (OZP)'), $r['ozp']);
}
$contributions[] = $row(
    __d('payrolls', 'Total contributions'),
    $r['employee_total'] ?? 0,
    $employeeRate ? $pct($employeeRate) : '',
    'total',
);

$tax = [];
$tax[] = $row(__d('payrolls', 'General allowance'), $r['allowances']['general'] ?? 0);
if (!empty($r['allowances']['dependents'])) {
    $tax[] = $row(__d('payrolls', 'Allowances for dependents'), $r['allowances']['dependents']);
}
$tax[] = $row(__d('payrolls', 'Tax base'), $r['tax_base'] ?? 0);
$tax[] = $row(
    __d('payrolls', 'Income tax withheld'),
    $r['tax'] ?? 0,
    isset($r['tax_rate']) ? $pct($r['tax_rate']) : '',
    'total',
);

$netLines = [];
$netLabel = $other ? __d('payrolls', 'Net other income') : __d('payrolls', 'Net pay');
$netLines[] = $row($netLabel, $r['net'] ?? 0, '', 'total');
if (!empty($r['meal'])) {
    $netLines[] = $row(
        __d('payrolls', 'Meal allowance'),
        $r['meal'],
        $hrs($r['input']['meal_days'] ?? 0) . ' ' . __d('payrolls', 'days'),
    );
}
if (!empty($r['commute'])) {
    $netLines[] = $row(
        __d('payrolls', 'Commuting reimbursement'),
        $r['commute'],
        $hrs($r['input']['commute_days'] ?? 0) . ' ' . __d('payrolls', 'days'),
    );
}
if (!empty($r['deductions'])) {
    $label = __d('payrolls', 'Deductions') . ($slip->deductions_descript ? ': ' . $slip->deductions_descript : '');
    $netLines[] = $row($label, -$r['deductions']);
}
$netLines[] = $row(
    __d('payrolls', 'Payout to account {0}', (string)($employee['iban'] ?? '')),
    $r['payout'] ?? 0,
    '',
    'total',
);

$employerRate = array_sum(array_map('floatval', $rates['employer'] ?? []));
$employer = [];
foreach (SalaryCalculator::CONTRIBUTIONS as $key => $label) {
    if (!empty($r['employer_contributions'][$key])) {
        $employer[] = $row(
            __d('payrolls', 'Employer contribution {0}', $label),
            $r['employer_contributions'][$key],
            isset($rates['employer'][$key]) ? $pct($rates['employer'][$key]) : '',
        );
    }
}
if (!empty($r['employer_top_up'])) {
    $employer[] = $row(
        __d('payrolls', 'Employee contributions on the difference to the lowest base'),
        $r['employer_top_up'],
        $fmt($r['contribution_base'] ?? 0),
    );
}
$employer[] = $row(
    __d('payrolls', 'Total employer contributions'),
    $r['employer_total'] ?? 0,
    $employerRate ? $pct($employerRate) : '',
    'total',
);
$employer[] = $row(__d('payrolls', 'Total cost of the employer'), $r['employer_cost'] ?? 0, '', 'total');

$service = $employee['service'] ?? null;
$month = PayrollService::monthName($run->period);
?>
<div class="payslip">
    <h2><?= $other
        ? __d('payrolls', 'Calculation of other income for {0}', $month)
        : __d('payrolls', 'Calculation of pay for {0}', $month) ?></h2>
    <table class="payslip-head">
        <tr>
            <td><?= __d('payrolls', 'Employee') ?>:</td><td><?= h((string)($employee['name'] ?? '')) ?></td>
            <td><?= __d('payrolls', 'Payment date') ?>:</td><td><?= h($run->payment_date->format('d.m.Y')) ?></td>
        </tr>
        <tr>
            <td><?= __d('payrolls', 'Address') ?>:</td><td><?= h((string)($employee['address'] ?? '')) ?></td>
            <td><?= __d('payrolls', 'Job title') ?>:</td><td><?= h((string)($employee['job_title'] ?? '')) ?></td>
        </tr>
        <tr>
            <td><?= __d('payrolls', 'Tax number') ?>:</td><td><?= h((string)($employee['tax_no'] ?? '')) ?></td>
            <td><?= __d('payrolls', 'Gross pay') ?>:</td><td><?= $fmt($employee['base_gross'] ?? 0) ?></td>
        </tr>
        <tr>
            <td><?= __d('payrolls', 'Employee code') ?>:</td><td><?= h((string)($employee['emso'] ?? '')) ?></td>
            <td><?= __d('payrolls', 'Length of service') ?>:</td>
            <td><?= $service ? __d('payrolls', '{0} y., {1} m., {2} d.', ...$service) : '' ?></td>
        </tr>
    </table>
    <table class="payslip-lines"><?= implode('', $lines) ?></table>
    <table class="payslip-lines"><?= implode('', $contributions) ?></table>
    <table class="payslip-lines"><?= implode('', $tax) ?></table>
    <table class="payslip-lines"><?= implode('', $netLines) ?></table>
    <h3><?= __d('payrolls', 'Employer charges') ?></h3>
    <table class="payslip-lines"><?= implode('', $employer) ?></table>
    <table class="payslip-sign">
        <tr>
            <td><?= __d('payrolls', 'Employer signature') ?>:</td>
            <td><?= __d('payrolls', 'Employee signature') ?>:</td>
        </tr>
    </table>
    <p>
        <?= h(trim((string)preg_replace('/^\d+\s*/', '', $company['city']))) ?>,
        <?= h($run->created?->format('d.m.Y') ?? '') ?>
    </p>
    <p class="payslip-note no-print">
        <?= __d('payrolls', 'Calculated with the rates valid on {0}.', (string)($r['rates_date'] ?? '')) ?>
        <a href="javascript:window.print()"><?= __d('payrolls', 'Print') ?></a> ·
        <?= $this->Html->link(__d('payrolls', 'Back'), ['action' => 'view', $run->id]) ?>
    </p>
</div>
<style>
.payslip{max-width:760px}
.payslip table{width:100%;border-collapse:collapse;margin-bottom:12px}
.payslip td{padding:3px 6px;border-bottom:1px solid #eee}
.payslip-head td:nth-child(odd){color:#666;white-space:nowrap}
.payslip-lines tr.total td{font-weight:bold;border-top:1px solid #999}
.payslip-sign td{border:0;padding-top:40px;width:50%}
.payslip-note{color:#666;font-size:.9em}
@media print{.no-print,nav,header,aside,.sidenav{display:none!important}}
</style>
