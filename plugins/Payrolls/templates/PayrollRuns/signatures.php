<?php
/**
 * Signature list of the employees (podpisna lista).
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollRun $run
 * @var array<string, string> $company
 */

use Payrolls\Lib\PayrollService;

$this->set('title_for_layout', __d('payrolls', 'Signature list'));
$income = $run->isOther()
    ? '1151 - ' . __d('payrolls', 'Performance bonus and winter allowance')
    : '1101 - ' . __d('payrolls', 'Salary');
?>
<div class="payroll-signatures">
    <p>
        <?= __d('payrolls', 'Date') ?>: <?= h($run->payment_date->format('d.m.Y')) ?>
    </p>
    <h3><?= __d('payrolls', 'Signature list for {0} ({1})', PayrollService::monthName($run->period), $income) ?></h3>
    <table class="ledger-table">
        <thead><tr>
            <th><?= __d('payrolls', 'Employee code') ?></th>
            <th><?= __d('payrolls', 'Name') ?></th>
            <th><?= __d('payrolls', 'Signature') ?></th>
            <th><?= __d('payrolls', 'Date') ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($run->payroll_slips as $slip) : ?>
            <?php $employee = $slip->resultData()['employee'] ?? []; ?>
            <tr>
                <td><?= h((string)($employee['emso'] ?? '')) ?></td>
                <td><?= h((string)($employee['name'] ?? $slip->employee?->name)) ?></td>
                <td class="sign">&nbsp;</td>
                <td class="sign">&nbsp;</td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<style>
.payroll-signatures td.sign{border-bottom:1px solid #333;height:32px;min-width:160px}
</style>
