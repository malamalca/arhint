<?php
/**
 * Payslips of all employees of a run for printing: one payslip per page.
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollRun $run
 * @var array<string, string> $company
 */

$this->set('title_for_layout', __d('payrolls', 'Payslips'));
?>
<div class="payroll-payslips">
<?php foreach ($run->payroll_slips as $slip) : ?>
    <div class="payroll-print-page"><?= $this->element('payslip', ['slip' => $slip]) ?></div>
<?php endforeach; ?>
</div>
<style>
.payroll-print-page{page-break-after:always}
.payroll-print-page:last-child{page-break-after:auto}
</style>