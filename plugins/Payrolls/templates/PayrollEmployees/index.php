<?php
/**
 * Employees of the payroll.
 *
 * @var \App\View\AppView $this
 * @var iterable<\Payrolls\Model\Entity\PayrollEmployee> $employees
 */

use Cake\I18n\Date;
use Payrolls\Lib\Rates;

$perYear = Rates::seniorityOn(Date::today());
$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$right = ['class' => 'right-align'];

$body = [];
foreach ($employees as $employee) {
    $body[] = ['columns' => [
        $this->Html->link($employee->name, ['action' => 'edit', $employee->id])
            . ($employee->active ? '' : sprintf(' <i>(%s)</i>', __d('payrolls', 'inactive'))),
        h((string)$employee->job_title),
        h((string)$employee->tax_no),
        ['html' => $fmt($employee->base_gross), 'params' => $right],
        ['html' => $this->Number->format((float)$employee->weekly_hours), 'params' => $right],
        ['html' => $this->Number->format(
            $employee->seniorityPct(Date::today()->endOfMonth(), $perYear),
            ['places' => 0, 'precision' => 2],
        ) . ' %' . ($employee->isSeniorityAutomatic() ? ' *' : ''),
            'params' => $right],
        ['html' => (string)((int)$employee->children + (int)$employee->children_special
            + (int)$employee->other_dependents), 'params' => $right],
        ['html' => $this->Lil->editLink($employee->id) . ' ' . $this->Form->postLink(
            __d('payrolls', 'Delete'),
            ['action' => 'delete', $employee->id],
            ['confirm' => __d('payrolls', 'Delete this employee?')],
        ),
            'params' => ['class' => 'right-align nowrap']],
    ]];
}

echo $this->Lil->panels([
    'title_for_layout' => __d('payrolls', 'Employees'),
    'menu' => [
        'add' => [
            'title' => __d('payrolls', 'Add'),
            'visible' => true,
            'url' => ['plugin' => 'Payrolls', 'controller' => 'PayrollEmployees', 'action' => 'edit'],
        ],
    ],
    'panels' => [
        'employees' => ['lines' => [empty($body)
            ? ['html' => sprintf('<p><i>%s</i></p>', __d('payrolls', 'No employees yet.'))]
            : ['table' => [
                'params' => ['class' => 'ledger-table'],
                'head' => ['rows' => [['columns' => [
                    __d('payrolls', 'Name'),
                    __d('payrolls', 'Job title'),
                    __d('payrolls', 'Tax number'),
                    ['html' => __d('payrolls', 'Gross pay'), 'params' => $right],
                    ['html' => __d('payrolls', 'Hours/week'), 'params' => $right],
                    ['html' => __d('payrolls', 'Seniority'), 'params' => $right],
                    ['html' => __d('payrolls', 'Dependents'), 'params' => $right],
                    '',
                ]]]],
                'body' => ['rows' => $body],
            ]],
        ]],
    ],
], 'Payrolls.PayrollEmployees.index');
