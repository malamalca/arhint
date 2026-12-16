<?php
/**
 * Form for the properties of a payroll run; loaded into a popup (modalPopup).
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollRun $run
 */

use Cake\Core\Configure;
use Payrolls\Model\Entity\PayrollRun;

$control = fn(string $field, array $options) => [
    'method' => 'control',
    'parameters' => [$field, $options],
];

$runEdit = [
    'title_for_layout' => __d('payrolls', 'Edit'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null, ['url' => ['action' => 'edit', $run->id]]],
            ],
            'kind' => $control('kind', [
                'type' => 'select',
                'label' => __d('payrolls', 'Kind') . ':',
                'options' => PayrollRun::kindLabels(),
                'default' => $run->kind,
            ]),
            'payment_date' => $control('payment_date', [
                'type' => 'date',
                'label' => __d('payrolls', 'Payment date') . ':',
                'default' => $run->payment_date->format('Y-m-d'),
                'required' => true,
            ]),
            'payment_reference' => $control('payment_reference', [
                'type' => 'text',
                'label' => __d('payrolls', 'Payment reference') . ':',
                'default' => (string)$run->payment_reference,
                'placeholder' => (string)Configure::read('Payrolls.paymentReference', 'SI99'),
                'maxlength' => 35,
            ]),
            'fund_hours' => $control('fund_hours', [
                'type' => 'number',
                'label' => __d('payrolls', 'Hours fund') . ':',
                'default' => (string)$run->fund_hours,
                'step' => 'any',
            ]),
            'holiday_hours' => $control('holiday_hours', [
                'type' => 'number',
                'label' => __d('payrolls', 'holidays') . ':',
                'default' => (string)$run->holiday_hours,
                'step' => 'any',
            ]),
            'title' => $control('title', [
                'type' => 'text',
                'label' => __d('payrolls', 'Title (optional)') . ':',
                'default' => (string)$run->title,
            ]),
            'submit' => ['method' => 'submit', 'parameters' => [__d('payrolls', 'Save')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
];

echo $this->Lil->form($runEdit, 'Payrolls.PayrollRuns.edit');
