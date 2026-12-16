<?php
/**
 * GET filter form for ledger reports.
 *
 * @var \App\View\AppView $this
 * @var \Cake\I18n\Date $from
 * @var \Cake\I18n\Date $to
 * @var array<int, string>|null $accounts Account options; null hides the account select.
 * @var int|null $accountId
 * @var bool|null $openOnly Shows the "only open" checkbox when not null.
 * @var string|null $partnerId Kept as a hidden field.
 */

$accounts = $accounts ?? null;
$accountId = $accountId ?? null;
$openOnly = $openOnly ?? null;
$partnerId = $partnerId ?? null;

$filterForm = [
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="card ledger-filter"><div class="card-content">',
        'post' => '</div></div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null, ['type' => 'GET', 'valueSources' => ['query']]],
            ],
            'from' => [
                'method' => 'control',
                'parameters' => ['from', [
                    'type' => 'date',
                    'label' => __d('expenses', 'Date from') . ':',
                    'default' => $from->format('Y-m-d'),
                ]],
            ],
            'to' => [
                'method' => 'control',
                'parameters' => ['to', [
                    'type' => 'date',
                    'label' => __d('expenses', 'Date to') . ':',
                    'default' => $to->format('Y-m-d'),
                ]],
            ],
            'account' => $accounts === null ? null : [
                'method' => 'control',
                'parameters' => ['account', [
                    'type' => 'select',
                    'label' => __d('expenses', 'Account') . ':',
                    'options' => $accounts,
                    'empty' => __d('expenses', '— all accounts —'),
                    'default' => $accountId,
                ]],
            ],
            'open' => $openOnly === null ? null : [
                'method' => 'control',
                'parameters' => ['open', [
                    'type' => 'checkbox',
                    'label' => __d('expenses', 'Only open balances'),
                    'default' => $openOnly,
                ]],
            ],
            'partner' => $partnerId === null ? null : [
                'method' => 'hidden',
                'parameters' => ['partner', ['value' => $partnerId]],
            ],
            'submit' => [
                'method' => 'button',
                'parameters' => [__d('expenses', 'Show'), ['type' => 'submit']],
            ],
            'print' => sprintf(
                ' <button type="button" class="btn text" onclick="window.print()">%s</button>',
                __d('expenses', 'Print'),
            ),
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];

echo $this->Lil->form($filterForm, 'Expenses.Ledger.filter');
echo '<style>@media print{.ledger-filter{display:none!important}}'
    . '.ledger-filter .card-content{padding:12px 16px}'
    . '.ledger-filter form{display:flex;flex-wrap:wrap;align-items:flex-end;gap:8px 16px;margin:0}'
    . '.ledger-filter form>*{margin:0!important;flex:0 0 auto}'
    . '.ledger-filter .input-field{margin:0;min-width:150px}'
    . '.ledger-filter .input-field.select{min-width:260px}'
    . '.ledger-filter .input-field input{margin-bottom:0}'
    . '.ledger-filter .input-field.checkbox{padding-bottom:10px}'
    . '.ledger-filter .input-field.checkbox p{margin:0}'
    . '.ledger-table td,.ledger-table th{padding:4px 6px}</style>';
