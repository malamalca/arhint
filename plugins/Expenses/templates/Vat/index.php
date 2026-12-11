<?php
/**
 * VAT return: summary of the tax period and VAT settlement.
 *
 * @var \App\View\AppView $this
 * @var int $year
 * @var string $period
 * @var array{from: \Cake\I18n\Date, to: \Cake\I18n\Date, label: string} $range
 * @var array<string, array<string, array<int|string, array{percent: float, base: float, vat: float, count: int, reverse_charge?: bool}>>> $invoices
 * @var array{output: array<string, array{account_id: int, name: string, amount: float}>, input: array<string, array{account_id: int, name: string, amount: float}>, output_total: float, input_total: float, balance: float} $ledger
 * @var \Expenses\Model\Entity\BookingOrder|null $settlement
 * @var bool $canSettle
 * @var array<int, int> $years
 * @var array<int|string, string> $periods
 */

use Expenses\Model\Entity\BookingOrder;

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$right = ['class' => 'right-align'];

$periodSelect = fn(string $formName, array $url, string $submit, string $type) => [
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null, ['url' => $url, 'type' => $type, 'valueSources' => ['query', 'context']]],
            ],
            'year' => [
                'method' => 'control',
                'parameters' => ['year', [
                    'type' => $type === 'get' ? 'select' : 'hidden',
                    'label' => __d('expenses', 'Year') . ':',
                    'options' => $years,
                    'value' => $year,
                ]],
            ],
            'period' => [
                'method' => 'control',
                'parameters' => ['period', [
                    'type' => $type === 'get' ? 'select' : 'hidden',
                    'label' => __d('expenses', 'Tax period') . ':',
                    'options' => $periods,
                    'value' => $period,
                ]],
            ],
            'submit' => [
                'method' => 'submit',
                'parameters' => [$submit],
            ],
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];

$panels = [];
$panels['filter'] = ['lines' => [['html' => $this->Lil->form(
    $periodSelect('filter', ['action' => 'index'], __d('expenses', 'Show'), 'get'),
    'Expenses.Vat.filter',
)]]];

$panels['title'] = ['lines' => [['html' => sprintf(
    '<h3>%s %s (%s – %s)</h3>',
    __d('expenses', 'VAT'),
    h($range['label']),
    $range['from']->format('d.m.Y'),
    $range['to']->format('d.m.Y'),
)]]];

// Invoices
$markets = [
    'SI' => __d('expenses', 'Slovenia'),
    'EU' => __d('expenses', 'EU'),
    'OTHER' => __d('expenses', 'Other countries'),
];
$directions = [
    'issued' => __d('expenses', 'Issued invoices (by date of service)'),
    'received' => __d('expenses', 'Received invoices (by date of issue)'),
];
foreach ($directions as $direction => $caption) {
    $body = [];
    $total = ['base' => 0.0, 'vat' => 0.0];
    foreach ($invoices[$direction] ?? [] as $market => $rows) {
        foreach ($rows as $row) {
            $total['base'] += empty($row['reverse_charge']) ? $row['base'] : 0.0;
            $total['vat'] += $row['vat'];
            $body[] = ['columns' => [
                h($markets[$market] ?? $market),
                [
                    'html' => (empty($row['reverse_charge']) ? '' : h(__d('expenses', 'self-assessed')) . ' ')
                        . $this->Number->format($row['percent'], ['places' => 0, 'precision' => 1]) . ' %',
                    'params' => $right,
                ],
                ['html' => (string)$row['count'], 'params' => $right],
                [
                    // The base of self-assessed VAT is already in the row of the invoice.
                    'html' => empty($row['reverse_charge']) ? $fmt($row['base']) : '(' . $fmt($row['base']) . ')',
                    'params' => $right,
                ],
                ['html' => $fmt($row['vat']), 'params' => $right],
            ]];
        }
    }
    $panels['invoices_' . $direction] = ['lines' => [empty($body)
        ? ['html' => sprintf('<h4>%s</h4><p><i>%s</i></p>', $caption, __d('expenses', 'No invoices in this period.'))]
        : ['table' => [
            'pre' => sprintf('<h4>%s</h4>', $caption),
            'params' => ['class' => 'ledger-table'],
            'head' => ['rows' => [['columns' => [
                __d('expenses', 'Market'),
                ['html' => __d('expenses', 'VAT rate'), 'params' => $right],
                ['html' => __d('expenses', 'Invoices'), 'params' => $right],
                ['html' => __d('expenses', 'Base'), 'params' => $right],
                ['html' => __d('expenses', 'VAT'), 'params' => $right],
            ]]]],
            'body' => ['rows' => $body],
            'foot' => ['rows' => [['columns' => [
                ['html' => __d('expenses', 'Total') . ':', 'params' => ['colspan' => 3, 'class' => 'right-align']],
                ['html' => $fmt($total['base']), 'params' => $right],
                ['html' => $fmt($total['vat']), 'params' => $right],
            ]]]],
        ]],
    ]];
}

// Ledger
$body = [];
foreach (['output' => __d('expenses', 'Output VAT'), 'input' => __d('expenses', 'Input VAT')] as $side => $caption) {
    $body[] = ['params' => ['style' => 'font-weight:700'], 'columns' => [
        ['html' => $caption, 'params' => ['colspan' => 2]],
        ['html' => $fmt($ledger[$side . '_total']), 'params' => $right],
    ]];
    foreach ($ledger[$side] as $code => $line) {
        $body[] = ['columns' => [
            ['html' => $this->Html->link((string)$code, ['controller' => 'Ledger', 'action' => 'card', '?' => [
                'account' => $line['account_id'],
                'from' => $range['from']->format('Y-m-d'),
                'to' => $range['to']->format('Y-m-d'),
            ]])],
            h($line['name']),
            ['html' => $fmt($line['amount']), 'params' => $right],
        ]];
    }
}
$balanceLabel = $ledger['balance'] >= 0
    ? __d('expenses', 'VAT payable (261)')
    : __d('expenses', 'VAT refund (161)');
$panels['ledger'] = ['lines' => [['table' => [
    'pre' => sprintf('<h4>%s</h4>', __d('expenses', 'Booked in the ledger (posted booking orders)')),
    'params' => ['class' => 'ledger-table'],
    'head' => ['rows' => [['columns' => [
        __d('expenses', 'Account'),
        __d('expenses', 'Name'),
        ['html' => __d('expenses', 'Amount'), 'params' => $right],
    ]]]],
    'body' => ['rows' => $body],
    'foot' => ['rows' => [['columns' => [
        ['html' => $balanceLabel . ':', 'params' => ['colspan' => 2, 'class' => 'right-align']],
        ['html' => $fmt(abs($ledger['balance'])), 'params' => $right],
    ]]]],
]]]];

$invoiceVat = 0.0;
foreach (['issued' => 1, 'received' => -1] as $direction => $sign) {
    foreach ($invoices[$direction] ?? [] as $rows) {
        $invoiceVat += $sign * array_sum(array_column($rows, 'vat'));
    }
}
if (abs(round($invoiceVat - $ledger['balance'], 2)) >= 0.01) {
    $panels['difference'] = ['lines' => [['html' => sprintf(
        '<p class="red-text">%s</p>',
        __d(
            'expenses',
            'VAT from invoices ({0}) differs from VAT in the ledger ({1}). Check unbooked invoices, '
            . 'draft booking orders and booking dates.',
            $fmt($invoiceVat),
            $fmt($ledger['balance']),
        ),
    )]]];
}

// Settlement
if ($settlement !== null) {
    $panels['settlement'] = ['lines' => [['html' => sprintf(
        '<p>%s: %s (%s)</p>',
        __d('expenses', 'VAT settlement'),
        $this->Html->link((string)$settlement, ['controller' => 'BookingOrders', 'action' => 'view', $settlement->id]),
        h(BookingOrder::statusLabels()[$settlement->status] ?? $settlement->status),
    )]]];
}
if ($canSettle && ($settlement === null || $settlement->status === BookingOrder::STATUS_DRAFT)) {
    $panels['settle'] = ['lines' => [['html' => sprintf(
        '<p>%s</p>',
        __d(
            'expenses',
            'Creates a draft booking order on the last day of the period that closes output VAT (260x) '
            . 'and input VAT (160x) into 261 (payable) or 161 (refund). A draft settlement is recreated on each run.',
        ),
    ) . $this->Lil->form(
        $periodSelect('settle', ['action' => 'settle'], __d('expenses', 'Create VAT settlement'), 'post'),
        'Expenses.Vat.settle',
    )]]];
}

echo $this->Lil->panels(['title_for_layout' => __d('expenses', 'VAT'), 'panels' => $panels], 'Expenses.Vat.index');
