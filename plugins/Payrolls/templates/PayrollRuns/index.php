<?php
/**
 * Payroll runs; a new payroll is created in a popup (add).
 *
 * @var \App\View\AppView $this
 * @var iterable<\Payrolls\Model\Entity\PayrollRun> $runs
 */

use Payrolls\Model\Entity\PayrollRun;

$body = [];
foreach ($runs as $run) {
    $body[] = ['columns' => [
        h($run->period->format('m/Y')),
        h(PayrollRun::kindLabels()[$run->kind] ?? $run->kind),
        $this->Html->link($run->title, ['action' => 'view', $run->id]),
        h($run->payment_date->format('d.m.Y')),
        h(PayrollRun::statusLabels()[$run->status] ?? $run->status),
    ]];
}

echo $this->Lil->panels([
    'title_for_layout' => __d('payrolls', 'Payrolls'),
    'menu' => [
        'add' => [
            'title' => __d('payrolls', 'New payroll'),
            'visible' => true,
            'url' => ['action' => 'add'],
        ],
    ],
    'panels' => [
        'runs' => ['lines' => [empty($body)
            ? ['html' => sprintf('<p><i>%s</i></p>', __d('payrolls', 'No payrolls yet.'))]
            : ['table' => [
                'params' => ['class' => 'ledger-table'],
                'head' => ['rows' => [['columns' => [
                    __d('payrolls', 'Month'),
                    __d('payrolls', 'Kind'),
                    __d('payrolls', 'Title'),
                    __d('payrolls', 'Payment date'),
                    __d('payrolls', 'Status'),
                ]]]],
                'body' => ['rows' => $body],
            ]],
        ]],
    ],
], 'Payrolls.PayrollRuns.index');

echo '<style>.payroll-new{display:flex;flex-wrap:wrap;align-items:flex-end;gap:8px 16px}'
    . '.payroll-new .input-field{margin:0}</style>';

echo $this->Form->create(null, ['type' => 'get', 'url' => ['action' => 'index']]);
echo $this->Form->control('year', [
    'type' => 'number',
    'label' => __d('payrolls', 'Year'),
    'value' => $this->getRequest()->getQuery('year'),
]);
echo $this->Form->button(__d('payrolls', 'Filter'));
echo $this->Form->end();
if ($this->Paginator->total() > 1) {
    echo '<ul class="pagination">' . $this->Paginator->prev('‹') . $this->Paginator->numbers()
        . $this->Paginator->next('›') . '</ul>';
}
