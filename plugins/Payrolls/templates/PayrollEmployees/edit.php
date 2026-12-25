<?php
/**
 * Add or edit an employee.
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollEmployee $employee
 */

$control = fn(string $field, array $options) => [
    'method' => 'control',
    'parameters' => [$field, $options],
];
$number = fn(string $field, string $label, string $step = '0.01') => $control($field, [
    'type' => 'number', 'step' => $step, 'min' => '0', 'label' => $label . ':',
]);

$employeeEdit = [
    'title_for_layout' => $employee->isNew()
        ? __d('payrolls', 'Add Employee')
        : __d('payrolls', 'Edit Employee'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [$employee]],

            'fs_person_start' => '<fieldset>',
            'lg_person' => sprintf('<legend>%s</legend>', __d('payrolls', 'Employee')),
            'name' => $control('name', ['type' => 'text', 'label' => __d('payrolls', 'Name') . ':']),
            'job_title' => $control('job_title', ['type' => 'text', 'label' => __d('payrolls', 'Job title') . ':']),
            'tax_no' => $control('tax_no', ['type' => 'text', 'label' => __d('payrolls', 'Tax number') . ':']),
            'emso' => $control('emso', ['type' => 'text', 'label' => __d('payrolls', 'EMSO') . ':']),
            'street' => $control('street', ['type' => 'text', 'label' => __d('payrolls', 'Street') . ':']),
            'zip' => $control('zip', ['type' => 'text', 'label' => __d('payrolls', 'Post code') . ':']),
            'city' => $control('city', ['type' => 'text', 'label' => __d('payrolls', 'City') . ':']),
            'iban' => $control('iban', ['type' => 'text', 'label' => __d('payrolls', 'IBAN for the payout') . ':']),
            'bic' => $control('bic', ['type' => 'text', 'label' => __d('payrolls', 'BIC of the bank') . ':']),
            'service_start' => $control('service_start', [
                'type' => 'date',
                'label' => __d('payrolls', 'Start of total length of service') . ':',
            ]),
            'date_start' => $control('date_start', [
                'type' => 'date',
                'label' => __d('payrolls', 'Employed from') . ':',
            ]),
            'date_end' => $control('date_end', ['type' => 'date', 'label' => __d('payrolls', 'Employed until') . ':']),
            'active' => $control('active', ['type' => 'checkbox', 'label' => __d('payrolls', 'Active')]),
            'fs_person_end' => '</fieldset>',

            'fs_pay_start' => '<fieldset>',
            'lg_pay' => sprintf('<legend>%s</legend>', __d('payrolls', 'Pay')),
            'base_gross' => $number(
                'base_gross',
                __d('payrolls', 'Contract gross pay for a full month (without seniority)'),
            ),
            'full_winter_allowance' => $control('full_winter_allowance', [
                'type' => 'checkbox',
                'label' => __d('payrolls', 'Full winter allowance despite part-time work (statutory exception)'),
            ]),
            'weekly_hours' => $number('weekly_hours', __d('payrolls', 'Working hours per week')),
            'seniority_pct' => $number(
                'seniority_pct',
                __d('payrolls', 'Seniority allowance (%; empty: calculated from the start of total service)'),
            ),
            'meal_rate' => $number('meal_rate', __d('payrolls', 'Meal allowance per day (empty: statutory amount)')),
            'commute_daily' => $number(
                'commute_daily',
                __d(
                    'payrolls',
                    'Commuting reimbursement per working day (empty: 2 × distance × statutory rate per km)',
                ),
            ),
            'commute_km' => $number(
                'commute_km',
                __d('payrolls', 'One-way distance from residence to work in km (empty: reimbursement is tax-free)'),
            ),
            'fs_pay_end' => '</fieldset>',

            'fs_tax_start' => '<fieldset>',
            'lg_tax' => sprintf('<legend>%s</legend>', __d('payrolls', 'Income tax withholding')),
            'increased_allowance' => $control('increased_allowance', [
                'type' => 'checkbox',
                'label' => __d('payrolls', 'Increased general allowance (uncheck if the employee declined it)'),
            ]),
            'children' => $number('children', __d('payrolls', 'Dependent children'), '1'),
            'children_special' => $number(
                'children_special',
                __d('payrolls', 'Dependent children with special needs'),
                '1',
            ),
            'other_dependents' => $number('other_dependents', __d('payrolls', 'Other dependent family members'), '1'),
            'fs_tax_end' => '</fieldset>',

            'submit' => ['method' => 'submit', 'parameters' => [__d('payrolls', 'Save')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
];

echo $this->Lil->form($employeeEdit, 'Payrolls.PayrollEmployees.edit');
