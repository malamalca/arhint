<?php
/**
 * List of payment orders (seznam plačilnih nalogov) as PDF (via the global report).
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollRun $run
 * @var array<array<string, mixed>> $payments
 * @var array<string, string> $company
 */

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$iban = fn(string $v) => trim(chunk_split(strtoupper(str_replace(' ', '', $v)), 4, ' '));
$total = array_sum(array_column($payments, 'amount'));
$this->set('title_for_layout', __d('payrolls', 'Payment orders'));
?>
<div class="payroll-payments">
    <p>
        <?= __d('payrolls', 'Account number') ?>: <?= h($iban($company['iban'])) ?>
    </p>
    <h3><?= __d('payrolls', 'List of payment orders of {0}', $run->payment_date->format('d.m.Y')) ?></h3>
    <p>
        <?= __d('payrolls', 'Bank of the payer') ?>: <?= h($company['bank']) ?><br>
        <?= __d('payrolls', 'Number of payment orders') ?>: <?= count($payments) ?>
    </p>
    <table class="ledger-table">
        <thead><tr>
            <th><?= __d('payrolls', 'No.') ?></th>
            <th><?= __d('payrolls', 'Recipient') ?></th>
            <th><?= __d('payrolls', 'Purpose') ?></th>
            <th><?= __d('payrolls', 'Account') ?></th>
            <th><?= __d('payrolls', 'Reference') ?></th>
            <th>BIC</th>
            <th><?= __d('payrolls', 'Purpose code') ?></th>
            <th><?= __d('payrolls', 'Date') ?></th>
            <th class="right-align"><?= __d('payrolls', 'Amount') ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($payments as $i => $p) : ?>
            <tr>
                <td><?= $i + 1 ?>.</td>
                <td><?= h($p['name']) ?><br><small><?= h($p['street']) ?><br><?= h($p['city']) ?></small></td>
                <td><?= h($p['purpose']) ?></td>
                <td class="nowrap"><?= h($iban($p['iban'])) ?></td>
                <td class="nowrap"><?= h($p['reference']) ?></td>
                <td><?= h($p['bic']) ?></td>
                <td><?= h($p['purpose_code']) ?></td>
                <td><?= h($run->payment_date->format('d.m.Y')) ?></td>
                <td class="right-align"><?= $fmt($p['amount']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <td colspan="8" class="right-align"><?= __d('payrolls', 'Total EUR') ?>:</td>
            <td class="right-align"><?= $fmt($total) ?></td>
        </tr></tfoot>
    </table>
</div>
