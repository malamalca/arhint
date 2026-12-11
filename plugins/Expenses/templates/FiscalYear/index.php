<?php
/**
 * Fiscal year: ledger lock and opening booking orders.
 *
 * @var \App\View\AppView $this
 * @var \Expenses\Model\Entity\BookingLock $lock
 * @var iterable<\Expenses\Model\Entity\BookingOrder> $openings
 * @var array<int, int> $years
 * @var int $currentYear
 * @var int $closingYear
 * @var array{expenses: float, revenues: float, result: float} $closingPreview
 * @var \Expenses\Model\Entity\BookingOrder|null $closingOrder
 */

use Expenses\Model\Entity\BookingOrder;

$this->assign('title', __d('expenses', 'Fiscal Year'));

$lockForm = [
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [$lock, ['url' => ['action' => 'lock']]],
            ],
            'fs_start' => '<fieldset>',
            'legend' => sprintf('<legend>%s</legend>', __d('expenses', 'Locked period')),
            'hint' => sprintf(
                '<p>%s</p>',
                __d(
                    'expenses',
                    'Booking orders dated on or before this day cannot be changed, posted or deleted. '
                    . 'Posted orders in the period become locked. Leave empty to unlock.',
                ),
            ),
            'locked_until' => [
                'method' => 'control',
                'parameters' => ['locked_until', [
                    'type' => 'date',
                    'label' => __d('expenses', 'Locked until') . ':',
                ]],
            ],
            'fs_end' => '</fieldset>',
            'submit' => [
                'method' => 'submit',
                'parameters' => [__d('expenses', 'Save')],
            ],
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];
echo $this->Lil->form($lockForm, 'Expenses.FiscalYear.lock');

$openingForm = [
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null, ['url' => ['action' => 'opening']]],
            ],
            'fs_start' => '<fieldset>',
            'legend' => sprintf('<legend>%s</legend>', __d('expenses', 'Opening balances')),
            'hint' => sprintf(
                '<p>%s</p>',
                __d(
                    'expenses',
                    'Creates a draft booking order on 1 January with the closing balances of the previous year. '
                    . 'Costs and revenues are not carried over; the result goes to account 930 (profit) or 931 (loss). '
                    . 'A draft opening order is recreated on each run.',
                ),
            ),
            'year' => [
                'method' => 'control',
                'parameters' => ['year', [
                    'type' => 'select',
                    'label' => __d('expenses', 'Year') . ':',
                    'options' => $years,
                    'default' => $currentYear,
                ]],
            ],
            'fs_end' => '</fieldset>',
            'submit' => [
                'method' => 'submit',
                'parameters' => [__d('expenses', 'Create opening booking order')],
            ],
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];
echo $this->Lil->form($openingForm, 'Expenses.FiscalYear.opening');

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$closingYearForm = [
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null, ['type' => 'get', 'url' => ['action' => 'index']]],
            ],
            'fs_start' => '<fieldset>',
            'legend' => sprintf('<legend>%s</legend>', __d('expenses', 'Year-end closing')),
            'hint' => sprintf(
                '<p>%s</p>',
                __d(
                    'expenses',
                    'Creates a draft booking order on 31 December that closes costs (class 4) and expenses and '
                    . 'revenues (class 7) into 800, books the corporate income tax (810 / 263) and transfers the '
                    . 'net result through 890 to 935 (profit) or 936 (loss). All booking orders of the year '
                    . 'must be posted. A draft closing order is recreated on each run.',
                ),
            ),
            'closing_year' => [
                'method' => 'control',
                'parameters' => ['closing_year', [
                    'type' => 'select',
                    'label' => __d('expenses', 'Year') . ':',
                    'options' => $years,
                    'value' => $closingYear,
                    'onchange' => 'this.form.submit()',
                ]],
            ],
            'fs_end' => '</fieldset>',
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];
echo $this->Lil->form($closingYearForm, 'Expenses.FiscalYear.closingYear');

echo $this->Lil->panels(['panels' => ['closing_preview' => ['lines' => [['table' => [
    'params' => ['class' => 'ledger-table'],
    'body' => ['rows' => [
        ['columns' => [
            __d('expenses', 'Revenues'),
            ['html' => $fmt($closingPreview['revenues']), 'params' => ['class' => 'right-align']],
        ]],
        ['columns' => [
            __d('expenses', 'Costs and expenses'),
            ['html' => $fmt($closingPreview['expenses']), 'params' => ['class' => 'right-align']],
        ]],
        ['params' => ['style' => 'font-weight:700'], 'columns' => [
            __d('expenses', 'Result before tax'),
            ['html' => $fmt($closingPreview['result']), 'params' => ['class' => 'right-align']],
        ]],
    ]],
]]]]]], 'Expenses.FiscalYear.closingPreview');

if ($closingOrder !== null) {
    echo sprintf(
        '<p>%s: %s (%s)</p>',
        __d('expenses', 'Closing booking order'),
        $this->Html->link(
            (string)$closingOrder,
            ['controller' => 'BookingOrders', 'action' => 'view', $closingOrder->id],
        ),
        h(BookingOrder::statusLabels()[$closingOrder->status] ?? $closingOrder->status),
    );
}

if ($closingOrder === null || $closingOrder->status === BookingOrder::STATUS_DRAFT) {
    $closingForm = [
        'form' => [
            'defaultHelper' => $this->Form,
            'pre' => '<div class="form">',
            'post' => '</div>',
            'lines' => [
                'form_start' => [
                    'method' => 'create',
                    'parameters' => [null, ['url' => ['action' => 'closing']]],
                ],
                'year' => [
                    'method' => 'hidden',
                    'parameters' => ['year', ['value' => $closingYear]],
                ],
                'tax' => [
                    'method' => 'control',
                    'parameters' => ['tax', [
                        'type' => 'number',
                        'step' => '0.01',
                        'min' => '0',
                        'label' => __d('expenses', 'Corporate income tax (from the DDPO tax return)') . ':',
                    ]],
                ],
                'submit' => [
                    'method' => 'submit',
                    'parameters' => [__d('expenses', 'Create closing booking order')],
                ],
                'form_end' => [
                    'method' => 'end',
                ],
            ],
        ],
    ];
    echo $this->Lil->form($closingForm, 'Expenses.FiscalYear.closing');
}

$rows = [];
foreach ($openings as $order) {
    $rows[] = ['columns' => [
        ['html' => h($order->date_created->format('Y'))],
        ['html' => $this->Html->link(
            (string)$order,
            ['controller' => 'BookingOrders', 'action' => 'view', $order->id],
        )],
        ['html' => h(BookingOrder::statusLabels()[$order->status] ?? $order->status)],
    ]];
}

echo $this->Lil->panels([
    'panels' => [
        'openings' => ['lines' => [empty($rows)
            ? ['html' => sprintf('<p><i>%s</i></p>', __d('expenses', 'No opening or closing booking orders yet.'))]
            : ['table' => [
                'pre' => sprintf('<h3>%s</h3>', __d('expenses', 'Opening and closing booking orders')),
                'head' => ['rows' => [['columns' => [
                    __d('expenses', 'Year'),
                    __d('expenses', 'Booking Order'),
                    __d('expenses', 'Status'),
                ]]]],
                'body' => ['rows' => $rows],
            ]],
        ]],
    ],
], 'Expenses.FiscalYear.index');
