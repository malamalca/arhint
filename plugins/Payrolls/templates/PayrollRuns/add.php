<?php
/**
 * Form for a new payroll; loaded into a popup (modalPopup) or shown as a page.
 *
 * @var \App\View\AppView $this
 * @var array<string, string> $defaults
 */

use Payrolls\Model\Entity\PayrollRun;

$control = fn(string $field, array $options) => [
    'method' => 'control',
    'parameters' => [$field, $options],
];

$runAdd = [
    'title_for_layout' => __d('payrolls', 'New payroll'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [null, ['url' => ['action' => 'add']]]],
            'description' => sprintf('<p>%s</p>', __d(
                'payrolls',
                'Creates a payslip for every active employee with the hours of the month. The pay is calculated '
                . 'under Slovenian law with the rates valid on the payment date.',
            )),
            'kind' => $control('kind', [
                'type' => 'select',
                'label' => __d('payrolls', 'Kind') . ':',
                'options' => PayrollRun::kindLabels(),
            ]),
            'period' => $control('period', [
                'type' => 'month',
                'label' => __d('payrolls', 'Month') . ':',
                'default' => $defaults['period'],
                'required' => true,
            ]),
            'payment_date' => $control('payment_date', [
                'type' => 'date',
                'label' => __d('payrolls', 'Payment date') . ':',
                'default' => $defaults['payment_date'],
                'required' => true,
            ]),
            'title' => $control('title', [
                'type' => 'text',
                'label' => __d('payrolls', 'Title (optional)') . ':',
            ]),
            'submit' => ['method' => 'submit', 'parameters' => [__d('payrolls', 'Create payroll')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
];

echo $this->Lil->form($runAdd, 'Payrolls.PayrollRuns.add');
