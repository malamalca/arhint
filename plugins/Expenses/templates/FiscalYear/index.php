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
 * @var array<string, float> $ddpo Corporate income tax estimate, see CorporateIncomeTax::calculate().
 */

use Expenses\Lib\CorporateIncomeTax;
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
            'submit' => [
                'method' => 'submit',
                'parameters' => [__d('expenses', 'Save')],
            ],
            'fs_end' => '</fieldset>',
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
            'submit' => [
                'method' => 'submit',
                'parameters' => [__d('expenses', 'Create opening booking order')],
            ],
            'fs_end' => '</fieldset>',
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];
echo $this->Lil->form($openingForm, 'Expenses.FiscalYear.opening');

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
// The year-end fieldset spans the year select, the preview and the closing form with its button.
echo '<div class="form"><fieldset>'
    . sprintf('<legend>%s</legend>', __d('expenses', 'Year-end closing'))
    . sprintf(
        '<p>%s</p>',
        __d(
            'expenses',
            'Creates a draft booking order on 31 December that closes costs (class 4) and expenses and '
            . 'revenues (class 7) into 800, books the corporate income tax (810 / 263) and transfers the '
            . 'net result through 890 to 935 (profit) or 936 (loss). All booking orders of the year '
            . 'must be posted. A draft closing order is recreated on each run.',
        ),
    );

$ddpoField = fn(string $field, string $label, string $placeholder = '0,00', string $step = '0.01') => [
    'method' => 'control',
    'parameters' => [$field, [
        'type' => 'number',
        'step' => $step,
        'min' => '0',
        'placeholder' => $placeholder,
        'label' => $label . ':',
    ]],
];
$percent = fn(float $v) => $this->Number->format($v, ['places' => 0, 'precision' => 2]);

$closingYearForm = [
    'form' => [
        'defaultHelper' => $this->Form,
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null, [
                    'type' => 'get',
                    'url' => ['action' => 'index'],
                    'valueSources' => ['query'],
                    'class' => 'ddpo-form',
                ]],
            ],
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
            'ddpo_hint' => sprintf('<p>%s</p>', __d(
                'expenses',
                'Corporate income tax (DDPO) is estimated from the result before tax and the adjustments from '
                . 'the tax return. Past losses cover at most the given share of the tax base, reliefs at most '
                . 'the rest of it. Check the rate and the limits against the law in force for the year.',
            )),
            'non_deductible' => $ddpoField(
                'non_deductible',
                __d('expenses', 'Non-deductible expenses (e.g. 50 % of entertainment costs)'),
            ),
            'non_taxable' => $ddpoField(
                'non_taxable',
                __d('expenses', 'Non-taxable revenues (e.g. dividends received)'),
            ),
            'losses' => $ddpoField('losses', __d('expenses', 'Unused tax losses of previous years')),
            'reliefs' => $ddpoField('reliefs', __d('expenses', 'Tax reliefs (investments, R&D, donations)')),
            'advances' => $ddpoField('advances', __d('expenses', 'Tax advances paid in the year')),
            'rate' => $ddpoField(
                'rate',
                __d('expenses', 'Tax rate (%)'),
                $percent(CorporateIncomeTax::defaultRate($closingYear)),
                '0.1',
            ),
            'loss_cap' => $ddpoField(
                'loss_cap',
                __d('expenses', 'Loss coverage limit (% of tax base)'),
                $percent(CorporateIncomeTax::DEFAULT_LOSS_CAP),
                '0.1',
            ),
            'calculate' => [
                'method' => 'button',
                'parameters' => [__d('expenses', 'Calculate tax'), ['type' => 'submit']],
            ],
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];
echo $this->Lil->form($closingYearForm, 'Expenses.FiscalYear.closingYear');
echo '<style>.ddpo-form{display:flex;flex-wrap:wrap;align-items:flex-end;gap:0 16px}'
    . '.ddpo-form>p{flex:0 0 100%}.ddpo-form .input-field{flex:1 1 220px}'
    . '.ddpo-form>button{margin-bottom:16px}</style>';

$amountRow = fn(string $label, float $value, bool $bold = false) => [
    'params' => $bold ? ['style' => 'font-weight:700'] : [],
    'columns' => [$label, ['html' => $fmt($value), 'params' => ['class' => 'right-align']]],
];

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
        $amountRow(__d('expenses', 'Result before tax'), $closingPreview['result'], true),
        $amountRow('+ ' . __d('expenses', 'Non-deductible expenses'), $ddpo['non_deductible']),
        $amountRow('− ' . __d('expenses', 'Non-taxable revenues'), $ddpo['non_taxable']),
        $amountRow(__d('expenses', 'Tax base'), $ddpo['base'], true),
        $amountRow(
            '− ' . __d('expenses', 'Coverage of past losses (max. {0} %)', $percent($ddpo['loss_cap'])),
            $ddpo['loss_used'],
        ),
        $amountRow('− ' . __d('expenses', 'Tax reliefs used'), $ddpo['reliefs_used']),
        $amountRow(__d('expenses', 'Taxable amount'), $ddpo['taxable'], true),
        $amountRow(__d('expenses', 'Corporate income tax ({0} %)', $percent($ddpo['rate'])), $ddpo['tax'], true),
        $amountRow('− ' . __d('expenses', 'Tax advances paid'), $ddpo['advances']),
        $amountRow(
            $ddpo['balance'] >= 0 ? __d('expenses', 'Tax to pay') : __d('expenses', 'Tax overpaid'),
            abs($ddpo['balance']),
            true,
        ),
        $amountRow(__d('expenses', 'Unused tax losses carried forward'), $ddpo['loss_remaining']),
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
                        'default' => number_format($ddpo['tax'], 2, '.', ''),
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
echo '</fieldset></div>';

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
