<?php
/**
 * Payslips of a payroll run.
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollRun $run
 * @var \Expenses\Model\Entity\BookingOrder|null $bookingOrder
 */

use Cake\Core\Configure;
use Expenses\Model\Entity\BookingOrder;
use Payrolls\Lib\SalaryCalculator;
use Payrolls\Model\Entity\PayrollRun;

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$right = ['class' => 'right-align'];
$editable = $run->isEditable();

$body = [];
$totals = ['gross' => 0.0, 'employee' => 0.0, 'tax' => 0.0, 'net' => 0.0, 'payout' => 0.0, 'employer' => 0.0,
    'cost' => 0.0];
$results = [];
$warnings = [];
foreach ($run->payroll_slips as $slip) {
    $r = $slip->resultData();
    $results[] = $r;
    $totals['gross'] += (float)$slip->gross;
    $totals['employee'] += (float)($r['employee_total'] ?? 0);
    $totals['tax'] += (float)($r['tax'] ?? 0);
    $totals['net'] += (float)$slip->net;
    $totals['payout'] += (float)$slip->payout;
    $totals['employer'] += (float)($r['employer_total'] ?? 0);
    $totals['cost'] += (float)$slip->employer_cost;
    foreach ($r['warnings'] ?? [] as $warning) {
        $warnings[] = h(($r['employee']['name'] ?? $slip->employee?->name) . ': ' . $warning);
    }
    $hours = $run->isOther() ? 0.0 : (float)$slip->hours_worked + (float)$slip->hours_holiday
        + (float)$slip->hours_vacation
        + (float)$slip->hours_sick;

    $links = $this->Html->link(
        '<i class="material-icons">receipt</i>',
        ['action' => 'payslip', $run->id, $slip->id],
        ['escape' => false, 'class' => 'btn-small filled', 'title' => __d('payrolls', 'Payslip')],
    );
    if ($editable) {
        $editLink = $this->Lil->editLink(
            ['action' => 'slip', $run->id, $slip->id],
            ['title' => __d('payrolls', 'Edit')],
        );
        $links = $editLink . ' ' . $links;
    }
    $body[] = ['columns' => [
        h((string)($r['employee']['name'] ?? $slip->employee?->name)),
        ['html' => $this->Number->format($hours), 'params' => $right],
        ['html' => $fmt($slip->gross), 'params' => $right],
        ['html' => $fmt($r['employee_total'] ?? 0), 'params' => $right],
        ['html' => $fmt($r['tax'] ?? 0), 'params' => $right],
        ['html' => $fmt($slip->net), 'params' => $right],
        ['html' => $fmt($slip->payout), 'params' => $right],
        ['html' => $fmt($r['employer_total'] ?? 0), 'params' => $right],
        ['html' => $fmt($slip->employer_cost), 'params' => $right],
        ['html' => $links, 'params' => ['class' => 'right-align nowrap']],
    ]];
}

$panels = [];
$panels['info'] = ['lines' => [['html' => sprintf(
    '<p>%s: %s &nbsp; %s: %s &nbsp; %s: %s &nbsp; %s: %s h (%s: %s h) &nbsp; %s: %s</p>',
    __d('payrolls', 'Month'),
    $run->period->format('m/Y') . ' – ' . h(PayrollRun::kindLabels()[$run->kind] ?? $run->kind),
    __d('payrolls', 'Payment date'),
    $run->payment_date->format('d.m.Y'),
    __d('payrolls', 'Payment reference'),
    h($run->payment_reference ?: (string)Configure::read('Payrolls.paymentReference', 'SI99')),
    __d('payrolls', 'Hours fund'),
    $this->Number->format((float)$run->fund_hours),
    __d('payrolls', 'holidays'),
    $this->Number->format((float)$run->holiday_hours),
    __d('payrolls', 'Status'),
    h(PayrollRun::statusLabels()[$run->status] ?? $run->status),
)]]];

if ($warnings) {
    $panels['warnings'] = ['lines' => [['html' => '<ul class="payroll-warnings"><li>'
        . implode('</li><li>', $warnings) . '</li></ul>']]];
}

$slipLines = [['table' => [
    'params' => ['class' => 'ledger-table'],
    'head' => ['rows' => [['columns' => [
        __d('payrolls', 'Employee'),
        ['html' => __d('payrolls', 'Hours'), 'params' => $right],
        ['html' => __d('payrolls', 'Gross'), 'params' => $right],
        ['html' => __d('payrolls', 'Employee contributions'), 'params' => $right],
        ['html' => __d('payrolls', 'Income tax'), 'params' => $right],
        ['html' => __d('payrolls', 'Net'), 'params' => $right],
        ['html' => __d('payrolls', 'Payout'), 'params' => $right],
        ['html' => __d('payrolls', 'Employer contributions'), 'params' => $right],
        ['html' => __d('payrolls', 'Total cost'), 'params' => $right],
        '',
    ]]]],
    'body' => ['rows' => $body],
    'foot' => ['rows' => [['columns' => [
        ['html' => __d('payrolls', 'Total') . ':', 'params' => ['colspan' => 2, 'class' => 'right-align']],
        ['html' => $fmt($totals['gross']), 'params' => $right],
        ['html' => $fmt($totals['employee']), 'params' => $right],
        ['html' => $fmt($totals['tax']), 'params' => $right],
        ['html' => $fmt($totals['net']), 'params' => $right],
        ['html' => $fmt($totals['payout']), 'params' => $right],
        ['html' => $fmt($totals['employer']), 'params' => $right],
        ['html' => $fmt($totals['cost']), 'params' => $right],
        '',
    ]]]],
]]];
$panels['slips'] = ['lines' => $slipLines];
if ($editable) {
    // recalculate belongs next to the employee table it changes
    $panels['slips']['lines'][] = ['html' => '<div class="payroll-actions">'
        . $this->Form->postButton(__d('payrolls', 'Recalculate'), ['action' => 'recalculate', $run->id])
        . '</div>'];
}

// Booking preview
$labels = [
    'gross' => __d('payrolls', 'Gross pay') . ' (470)',
    'compensations' => __d('payrolls', 'Wage compensations') . ' (471)',
    'reimbursements' => __d('payrolls', 'Reimbursements for meals and commuting') . ' (473 / 253)',
    'employee_contributions' => __d('payrolls', 'Employee contributions') . ' (251)',
    'income_tax' => __d('payrolls', 'Income tax withheld') . ' (252)',
    'other_deductions' => __d('payrolls', 'Compulsory health contribution and other deductions') . ' (269)',
    'employer_pension' => __d('payrolls', 'Employer pension contributions') . ' (4740 / 262)',
    'employer_contributions' => __d('payrolls', 'Other employer contributions') . ' (4741 / 262)',
];
$amounts = SalaryCalculator::bookingAmounts($results);
$bookingRows = [];
foreach ($labels as $field => $label) {
    $bookingRows[] = ['columns' => [h($label), ['html' => $fmt($amounts[$field]), 'params' => $right]]];
}
$bookingHtml = '';
if ($bookingOrder !== null) {
    $bookingHtml = sprintf(
        '<p>%s: %s (%s)</p>',
        __d('payrolls', 'Booking order'),
        $this->Html->link(
            (string)$bookingOrder,
            ['plugin' => 'Expenses', 'controller' => 'BookingOrders', 'action' => 'view', $bookingOrder->id],
        ),
        h(BookingOrder::statusLabels()[$bookingOrder->status] ?? $bookingOrder->status),
    );
}
$panels['booking'] = ['lines' => [
    ['html' => sprintf('<h3>%s</h3>', __d('payrolls', 'Booking')) . $bookingHtml],
    ['table' => ['params' => ['class' => 'ledger-table'], 'body' => ['rows' => $bookingRows]]],
]];

$buttons = [];
if ($editable) {
    $buttons[] = $this->Form->postButton(__d('payrolls', 'Create booking order'), ['action' => 'book', $run->id]);
    $buttons[] = $this->Form->postButton(
        __d('payrolls', 'Delete'),
        ['action' => 'delete', $run->id],
        ['confirm' => __d('payrolls', 'Are you sure you want to delete this payroll?')],
    );
} elseif ($run->paid) {
    $buttons[] = h(__d('payrolls', 'Payment confirmed.'));
} else {
    if ($run->isOther()) {
        $buttons[] = $this->Form->postButton(
            __d('payrolls', 'Confirm payment'),
            ['action' => 'confirmPayment', $run->id],
            ['confirm' => __d('payrolls', 'Confirm actual payment on {0}? This locks the payroll.', $run->payment_date->format('d.m.Y'))],
        );
    }
    $buttons[] = $this->Form->postButton(
        __d('payrolls', 'Reopen'),
        ['action' => 'reopen', $run->id],
        ['confirm' => __d('payrolls', 'The draft booking order of this payroll will be deleted. Continue?')],
    );
}
$panels['actions'] = ['lines' => [['html' => '<div class="payroll-actions">' . implode(' ', $buttons) . '</div>']]];

echo $this->Lil->panels([
    'title_for_layout' => h($run->title),
    'menu' => [
        'edit' => [
            'title' => __d('payrolls', 'Edit'),
            'visible' => $editable,
            'url' => ['action' => 'edit', $run->id],
            'params' => ['id' => 'menu-edit-run'],
        ],
        'print' => [
            'title' => __d('payrolls', 'Print'),
            'visible' => true,
            'submenu' => [
                [
                    'title' => __d('payrolls', 'Payslips'),
                    'url' => ['action' => 'printpayslips', $run->id],
                ],
                [
                    'title' => __d('payrolls', 'Payment orders'),
                    'url' => ['action' => 'payments', $run->id],
                ],
                [
                    'title' => __d('payrolls', 'Signature list'),
                    'url' => ['action' => 'signatures', $run->id],
                ],
            ],
        ],
        'export' => [
            'title' => __d('payrolls', 'Export'),
            'visible' => true,
            'submenu' => [
                [
                    'title' => __d('payrolls', 'SEPA XML'),
                    'url' => ['action' => 'payments', $run->id, '?' => ['sepa' => 1]],
                ],
                [
                    'title' => __d('payrolls', 'REK-O XML'),
                    'url' => ['action' => 'rek', $run->id],
                ],
            ],
        ],
    ],
    'panels' => $panels,
], 'Payrolls.PayrollRuns.view');

if ($editable) {
    $this->Lil->jsReady(sprintf(
        '$("#menu-edit-run").modalPopup({title:"%s", processSubmit:true,'
        . 'onJson:function(data, dialog){window.location.reload();}});',
        h(__d('payrolls', 'Edit')),
    ));
}

echo '<style>.payroll-actions form{display:inline-block;margin-right:8px}'
    . '.payroll-warnings{color:#b71c1c}</style>';
