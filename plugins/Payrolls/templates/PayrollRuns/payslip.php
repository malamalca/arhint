<?php
/**
 * Payslip (plačilna lista) of one employee as PDF (via the global report).
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollRun $run
 * @var \Payrolls\Model\Entity\PayrollSlip $slip
 * @var array<string, string> $company
 */

$this->set('title_for_layout', __d('payrolls', 'Payslip'));
echo $this->element('payslip');
