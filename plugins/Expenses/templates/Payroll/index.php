<?php
/**
 * Payroll booking from REK-1 totals.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $defaults
 * @var iterable<\Expenses\Model\Entity\BookingOrder> $recent
 */

use Expenses\Model\Entity\BookingOrder;

$amount = fn(string $field, string $label, string $accounts) => [
    'method' => 'control',
    'parameters' => [$field, [
        'type' => 'number',
        'step' => '0.01',
        'min' => '0',
        'label' => sprintf('%s (%s):', $label, $accounts),
        'default' => isset($defaults[$field]) && (float)$defaults[$field] !== 0.0
            ? number_format((float)$defaults[$field], 2, '.', '') : '',
    ]],
];

$payrollForm = [
    'title_for_layout' => __d('expenses', 'Payroll'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null],
            ],
            'hint' => sprintf('<p>%s</p>', __d(
                'expenses',
                'Enter the totals from the REK-1 form. The net pay is calculated as the difference and booked '
                . 'to account 250. The form is prefilled with the last payroll booking.',
            )),
            'fs_basic_start' => '<fieldset>',
            'lg_basic' => sprintf('<legend>%s</legend>', __d('expenses', 'Booking Order')),
            'title' => [
                'method' => 'control',
                'parameters' => ['title', [
                    'type' => 'text',
                    'label' => __d('expenses', 'Title') . ':',
                    'default' => $defaults['title'],
                ]],
            ],
            'date' => [
                'method' => 'control',
                'parameters' => ['date', [
                    'type' => 'date',
                    'label' => __d('expenses', 'Date') . ':',
                    'default' => $defaults['date'],
                ]],
            ],
            'fs_basic_end' => '</fieldset>',

            'fs_pay_start' => '<fieldset>',
            'lg_pay' => sprintf('<legend>%s</legend>', __d('expenses', 'Pay')),
            'gross' => $amount('gross', __d('expenses', 'Gross pay'), '470'),
            'compensations' => $amount('compensations', __d('expenses', 'Wage compensations'), '471'),
            'benefits' => $amount('benefits', __d('expenses', 'Holiday allowance and other benefits'), '472'),
            'reimbursements' => $amount(
                'reimbursements',
                __d('expenses', 'Reimbursements for meals and commuting'),
                '473 / 253',
            ),
            'fs_pay_end' => '</fieldset>',

            'fs_deductions_start' => '<fieldset>',
            'lg_deductions' => sprintf('<legend>%s</legend>', __d('expenses', 'Deductions and contributions')),
            'employee_contributions' => $amount(
                'employee_contributions',
                __d('expenses', 'Employee contributions'),
                '251',
            ),
            'income_tax' => $amount('income_tax', __d('expenses', 'Income tax withheld'), '252'),
            'other_deductions' => $amount(
                'other_deductions',
                __d('expenses', 'Other deductions (e.g. compulsory health contribution)'),
                '269',
            ),
            'employer_pension' => $amount(
                'employer_pension',
                __d('expenses', 'Employer contributions for pension and disability insurance'),
                '4740 / 262',
            ),
            'employer_contributions' => $amount(
                'employer_contributions',
                __d('expenses', 'Other employer contributions'),
                '4741 / 262',
            ),
            'fs_deductions_end' => '</fieldset>',

            'submit' => [
                'method' => 'submit',
                'parameters' => [__d('expenses', 'Create payroll booking order')],
            ],
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];
echo '<div class="card"><div class="card-content">'
    . sprintf('<span class="card-title">%s</span>', __d('expenses', 'Import REK-O'))
    . $this->Form->create(null, ['type' => 'file', 'class' => 'payroll-rek-import'])
    . sprintf('<p>%s</p>', __d(
        'expenses',
        'Upload the REK-O XML file exported for eDavki. The amounts below are filled in from it; '
        . 'nothing is booked until you create the booking order.',
    ))
    . $this->Form->control('rek', [
        'type' => 'file',
        'accept' => '.xml,application/xml,text/xml',
        'label' => false,
        'required' => true,
    ])
    . $this->Form->button(__d('expenses', 'Read file'), ['type' => 'submit'])
    . $this->Form->end()
    . '</div></div>'
    . '<style>.payroll-rek-import{display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px}'
    . '.payroll-rek-import>p{flex:0 0 100%;margin:0}.payroll-rek-import .input-field{margin:0}</style>';

echo $this->Lil->form($payrollForm, 'Expenses.Payroll.index');

$rows = [];
foreach ($recent as $order) {
    $rows[] = ['columns' => [
        ['html' => h($order->date_created->format('d.m.Y'))],
        ['html' => $this->Html->link(
            (string)$order,
            ['controller' => 'BookingOrders', 'action' => 'view', $order->id],
        )],
        ['html' => h(BookingOrder::statusLabels()[$order->status] ?? $order->status)],
    ]];
}

echo $this->Lil->panels([
    'panels' => [
        'recent' => ['lines' => [empty($rows)
            ? ['html' => sprintf('<p><i>%s</i></p>', __d('expenses', 'No payroll bookings yet.'))]
            : ['table' => [
                'pre' => sprintf('<h3>%s</h3>', __d('expenses', 'Recent payroll bookings')),
                'head' => ['rows' => [['columns' => [
                    __d('expenses', 'Date'),
                    __d('expenses', 'Booking Order'),
                    __d('expenses', 'Status'),
                ]]]],
                'body' => ['rows' => $rows],
            ]],
        ]],
    ],
], 'Expenses.Payroll.recent');
