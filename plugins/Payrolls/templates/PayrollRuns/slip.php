<?php
/**
 * Inputs of a payslip.
 *
 * @var \App\View\AppView $this
 * @var \Payrolls\Model\Entity\PayrollRun $run
 * @var \Payrolls\Model\Entity\PayrollSlip $slip
 */

$number = fn(string $field, string $label) => [
    'method' => 'control',
    'parameters' => [$field, ['type' => 'number', 'step' => '0.01', 'min' => '0', 'label' => $label . ':']],
];

$slipEdit = [
    'title_for_layout' => h(sprintf('%s – %s', $run->title, (string)$slip->employee?->name)),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [$slip]],
            'hint' => sprintf('<p>%s</p>', __d(
                'payrolls',
                'Hours fund of the month: {0} h for full time, of which {1} h public holidays.',
                $this->Number->format((float)$run->fund_hours),
                $this->Number->format((float)$run->holiday_hours),
            )),

            'fs_hours_start' => '<fieldset>',
            'lg_hours' => sprintf('<legend>%s</legend>', __d('payrolls', 'Hours')),
            'hours_worked' => $number('hours_worked', __d('payrolls', 'Hours worked')),
            'hours_holiday' => $number('hours_holiday', __d('payrolls', 'Public holidays')),
            'hours_vacation' => $number('hours_vacation', __d('payrolls', 'Annual leave')),
            'hours_sick' => $number('hours_sick', __d('payrolls', 'Sick leave paid by the employer')),
            'sick_pct' => $number('sick_pct', __d('payrolls', 'Sick leave compensation (%)')),
            'hours_overtime' => $number('hours_overtime', __d('payrolls', 'Overtime (paid at 130 %)')),
            'fs_hours_end' => '</fieldset>',

            'fs_other_start' => '<fieldset>',
            'lg_other' => sprintf('<legend>%s</legend>', __d('payrolls', 'Other')),
            'bonus' => $number('bonus', __d('payrolls', 'Bonus (job performance, taxable)')),
            'meal_days' => $number('meal_days', __d('payrolls', 'Days with meal allowance')),
            'commute_days' => $number('commute_days', __d('payrolls', 'Days with commuting reimbursement')),
            'deductions' => $number('deductions', __d('payrolls', 'Deductions from net pay')),
            'deductions_descript' => [
                'method' => 'control',
                'parameters' => ['deductions_descript', [
                    'type' => 'text',
                    'label' => __d('payrolls', 'Deductions description (loan, garnishment, union fee)') . ':',
                ]],
            ],
            'fs_other_end' => '</fieldset>',

            'submit' => ['method' => 'submit', 'parameters' => [__d('payrolls', 'Save and recalculate')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
];

if ($run->isOther()) {
    $lines = $slipEdit['form']['lines'];
    $slipEdit['form']['lines'] = [
        'form_start' => $lines['form_start'],
        'fs_other_start' => '<fieldset>',
        'winter_allowance' => $number('winter_allowance', __d('payrolls', 'Winter allowance')),
        'winter_hint' => sprintf('<p>%s</p>', __d(
            'payrolls',
            'Remaining winter allowance exempt from contributions is {0} EUR. Confirm eligibility before treating any excess as performance pay.',
            $this->Number->format((float)($slip->resultData()['winter_statutory'] ?? 0), ['places' => 2]),
        )),
        'performance_eligible' => [
            'method' => 'control',
            'parameters' => ['performance_eligible', [
                'type' => 'checkbox',
                'label' => __d('payrolls', 'The bonus and any excess qualify for reporting as performance pay.'),
            ]],
        ],
        'performance_bonus' => $number('performance_bonus', __d('payrolls', 'Performance bonus')),
        'tax_rate' => $number(
            'tax_rate',
            __d('payrolls', 'Withholding rate for the taxable part (%, empty: automatic)'),
        ),
        'deductions' => $lines['deductions'],
        'deductions_descript' => $lines['deductions_descript'],
        'fs_other_end' => '</fieldset>',
        'submit' => $lines['submit'],
        'form_end' => $lines['form_end'],
    ];
}

echo $this->Lil->form($slipEdit, 'Payrolls.PayrollRuns.slip');
