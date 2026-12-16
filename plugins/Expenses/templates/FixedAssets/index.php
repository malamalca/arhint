<?php
/**
 * Fixed assets register and depreciation.
 *
 * @var \App\View\AppView $this
 * @var int $year
 * @var string $period
 * @var array{from: \Cake\I18n\Date, to: \Cake\I18n\Date, label: string} $range
 * @var \Expenses\Model\Entity\BookingOrder|null $booking
 * @var array<array{asset: \Expenses\Model\Entity\FixedAsset, accumulated: float, booked: float, amount: float}> $due
 * @var array<\Expenses\Model\Entity\FixedAsset> $assets
 * @var array<string, float> $posted
 * @var bool $isAdmin
 * @var array<int, int> $years
 * @var array<int|string, string> $periods
 */

use Expenses\Model\Entity\BookingOrder;

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$right = ['class' => 'right-align'];

// Register
$body = [];
$total = ['cost' => 0.0, 'posted' => 0.0];
foreach ($assets as $asset) {
    $depreciated = $posted[$asset->id] ?? 0.0;
    $total['cost'] += (float)$asset->cost;
    $total['posted'] += $depreciated;
    $actions = '';
    if ($isAdmin) {
        $actions = $this->Lil->editLink($asset->id) . ' ' . $this->Lil->deleteLink($asset->id);
    }
    $body[] = ['columns' => [
        h((string)$asset->no),
        h($asset->title) . ($asset->date_disposed
            ? sprintf(' <i>(%s %s)</i>', __d('expenses', 'disposed'), $asset->date_disposed->format('d.m.Y'))
            : ''),
        [
            'html' => $asset->account ? h((string)$asset->account->code) : '',
            'params' => ['title' => $asset->account ? h((string)$asset->account->name) : ''],
        ],
        $asset->date_in_use->format('d.m.Y'),
        ['html' => $fmt($asset->cost), 'params' => $right],
        [
            'html' => $this->Number->format((float)$asset->rate, ['places' => 0, 'precision' => 2]) . ' %',
            'params' => $right,
        ],
        ['html' => $fmt($depreciated), 'params' => $right],
        ['html' => $fmt((float)$asset->cost - $depreciated), 'params' => $right],
        ['html' => $actions, 'params' => ['class' => 'right-align nowrap']],
    ]];
}

$panels = [];
$panels['register'] = ['lines' => [empty($body)
    ? ['html' => sprintf('<p><i>%s</i></p>', __d('expenses', 'No fixed assets yet.'))]
    : ['table' => [
        'pre' => sprintf(
            '<p>%s</p>',
            __d('expenses', 'Depreciation and net value include posted booking orders only.'),
        ),
        'params' => ['class' => 'ledger-table'],
        'head' => ['rows' => [['columns' => [
            __d('expenses', 'No.'),
            __d('expenses', 'Title'),
            __d('expenses', 'Account'),
            __d('expenses', 'In use since'),
            ['html' => __d('expenses', 'Cost'), 'params' => $right],
            ['html' => __d('expenses', 'Rate'), 'params' => $right],
            ['html' => __d('expenses', 'Depreciation'), 'params' => $right],
            ['html' => __d('expenses', 'Net value'), 'params' => $right],
            '',
        ]]]],
        'body' => ['rows' => $body],
        'foot' => ['rows' => [['columns' => [
            ['html' => __d('expenses', 'Total') . ':', 'params' => ['colspan' => 4, 'class' => 'right-align']],
            ['html' => $fmt($total['cost']), 'params' => $right],
            '',
            ['html' => $fmt($total['posted']), 'params' => $right],
            ['html' => $fmt($total['cost'] - $total['posted']), 'params' => $right],
            '',
        ]]]],
    ]],
]];

// Depreciation
$periodForm = fn(array $url, string $submit, string $type) => $this->Lil->form([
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
                    'label' => __d('expenses', 'Period') . ':',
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
], 'Expenses.FixedAssets.' . ($type === 'get' ? 'filter' : 'depreciate'));

$panels['depreciation_title'] = ['lines' => [['html' => sprintf(
    '<h3>%s %s</h3>%s',
    __d('expenses', 'Depreciation'),
    h($range['label']),
    $periodForm(['action' => 'index'], __d('expenses', 'Show'), 'get'),
)]]];

$body = [];
$toBook = 0.0;
foreach ($due as $row) {
    if ($row['accumulated'] === 0.0 && $row['booked'] === 0.0) {
        continue;
    }
    $toBook += $row['amount'];
    $body[] = ['columns' => [
        h((string)$row['asset']),
        ['html' => $fmt($row['accumulated']), 'params' => $right],
        ['html' => $fmt($row['booked']), 'params' => $right],
        ['html' => $fmt($row['amount']), 'params' => $right],
    ]];
}
$panels['depreciation'] = ['lines' => [empty($body)
    ? ['html' => sprintf('<p><i>%s</i></p>', __d('expenses', 'No depreciation until the end of this period.'))]
    : ['table' => [
        'params' => ['class' => 'ledger-table'],
        'head' => ['rows' => [['columns' => [
            __d('expenses', 'Fixed asset'),
            ['html' => __d('expenses', 'Due until {0}', $range['to']->format('d.m.Y')), 'params' => $right],
            ['html' => __d('expenses', 'Already booked'), 'params' => $right],
            ['html' => __d('expenses', 'To book'), 'params' => $right],
        ]]]],
        'body' => ['rows' => $body],
        'foot' => ['rows' => [['columns' => [
            ['html' => __d('expenses', 'Total') . ':', 'params' => ['colspan' => 3, 'class' => 'right-align']],
            ['html' => $fmt($toBook), 'params' => $right],
        ]]]],
    ]],
]];

if ($booking !== null) {
    $panels['booking'] = ['lines' => [['html' => sprintf(
        '<p>%s: %s (%s)</p>',
        __d('expenses', 'Depreciation booking order'),
        $this->Html->link((string)$booking, ['controller' => 'BookingOrders', 'action' => 'view', $booking->id]),
        h(BookingOrder::statusLabels()[$booking->status] ?? $booking->status),
    )]]];
}
if ($isAdmin && ($booking === null || $booking->status === BookingOrder::STATUS_DRAFT)) {
    $panels['depreciate'] = ['lines' => [['html' => sprintf('<p>%s</p>', __d(
        'expenses',
        'Creates a draft booking order on the last day of the period: debit depreciation expense (43x), '
        . 'credit accumulated depreciation. Amounts already booked for an asset are deducted, so periods '
        . 'may be booked monthly, quarterly or yearly. A draft booking is recreated on each run.',
    )) . $periodForm(['action' => 'depreciate'], __d('expenses', 'Create depreciation booking order'), 'post')]]];
}

echo $this->Lil->panels([
    'title_for_layout' => __d('expenses', 'Fixed Assets'),
    'menu' => [
        'add' => [
            'title' => __d('expenses', 'Add'),
            'visible' => $isAdmin,
            'url' => ['plugin' => 'Expenses', 'controller' => 'FixedAssets', 'action' => 'edit'],
        ],
    ],
    'panels' => $panels,
], 'Expenses.FixedAssets.index');
