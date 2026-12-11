<?php
/**
 * Open items (izpis odprtih postavk) per account, partner and document.
 *
 * @var \App\View\AppView $this
 * @var array<array{account: \Expenses\Model\Entity\Account, partner: \Expenses\Model\Entity\Partner, items: array<array{doc_no: string|null, order_no: string|null, date: \Cake\I18n\Date|null, date_due: \Cake\I18n\Date|null, amount: float, open: float}>, open: float}> $groups
 * @var \Cake\I18n\Date $until
 * @var int|null $accountId
 * @var string|null $partnerId
 * @var array<int, string> $accounts
 * @var \Crm\Model\Entity\Contact|null $company
 */

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$right = ['class' => 'right-align'];

$filterForm = [
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form ledger-filter">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null, ['type' => 'GET', 'valueSources' => ['query']]],
            ],
            'account' => [
                'method' => 'control',
                'parameters' => ['account', [
                    'type' => 'select',
                    'label' => __d('expenses', 'Account') . ':',
                    'options' => $accounts,
                    'empty' => __d('expenses', 'All accounts'),
                    'default' => $accountId,
                ]],
            ],
            'to' => [
                'method' => 'control',
                'parameters' => ['to', [
                    'type' => 'date',
                    'label' => __d('expenses', 'On day') . ':',
                    'default' => $until->format('Y-m-d'),
                ]],
            ],
            'partner' => [
                'method' => 'hidden',
                'parameters' => ['partner', ['value' => (string)$partnerId]],
            ],
            'submit' => [
                'method' => 'submit',
                'parameters' => [__d('expenses', 'Show')],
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

$header = sprintf('<h3>%s %s</h3>', __d('expenses', 'Open Items on'), $until->format('d.m.Y'));
if ($company !== null) {
    $header .= sprintf('<div>%s: <b>%s</b></div>', __d('expenses', 'Company'), h((string)$company->title));
    if ($company->tax_no) {
        $header .= sprintf('<div>%s: <b>%s</b></div>', __d('expenses', 'Tax number'), h((string)$company->tax_no));
    }
}

$panels = [
    'filter' => ['lines' => [['html' => $this->Lil->form($filterForm, 'Expenses.Ledger.openItemsFilter')
        . '<style>@media print{.ledger-filter{display:none!important}}</style>']]],
    'header' => ['lines' => [['html' => $header]]],
];

if (empty($groups)) {
    $panels['empty'] = ['lines' => [['html' => sprintf(
        '<p><i>%s</i></p>',
        __d('expenses', 'No open items.'),
    )]]];
}

$total = 0.0;
$currentAccount = null;
$body = [];
$flush = function () use (&$body, &$panels, &$currentAccount, $fmt, $right): void {
    if ($currentAccount === null) {
        return;
    }
    $panels['account_' . $currentAccount['id']] = ['lines' => [['table' => [
        'pre' => sprintf('<h4>%s - %s</h4>', h($currentAccount['code']), h($currentAccount['name'])),
        'params' => ['class' => 'ledger-table'],
        'head' => ['rows' => [['columns' => [
            __d('expenses', 'Booking Order'),
            __d('expenses', 'Date'),
            __d('expenses', 'Document'),
            __d('expenses', 'Due date'),
            ['html' => __d('expenses', 'Days overdue'), 'params' => $right],
            ['html' => __d('expenses', 'Document amount'), 'params' => $right],
            ['html' => __d('expenses', 'Open amount'), 'params' => $right],
        ]]]],
        'body' => ['rows' => $body],
        'foot' => ['rows' => [['columns' => [
            ['html' => __d('expenses', 'Total') . ':', 'params' => ['colspan' => 6, 'class' => 'right-align']],
            ['html' => $fmt($currentAccount['open']), 'params' => $right],
        ]]]],
    ]]]];
    $body = [];
};

foreach ($groups as $group) {
    $account = $group['account'];
    if ($currentAccount === null || $currentAccount['id'] !== $account->id) {
        $flush();
        $currentAccount = ['id' => $account->id, 'code' => (string)$account->code, 'name' => (string)$account->name,
            'open' => 0.0];
    }
    $currentAccount['open'] += $group['open'];
    $total += $group['open'];

    $contact = $group['partner']->contact;
    $address = $contact?->primary_address;
    $body[] = ['params' => ['style' => 'font-weight:700;background:#f5f5f5'], 'columns' => [
        ['html' => $this->Html->link(h((string)$contact?->title), ['action' => 'card', '?' => [
            'account' => $account->id,
            'partner' => $group['partner']->id,
            'from' => $until->startOfYear()->format('Y-m-d'),
            'to' => $until->format('Y-m-d'),
        ]], ['escape' => false]) . h(trim(sprintf(
            '%s%s%s',
            $address ? ', ' . trim(sprintf('%s, %s %s', $address->street, $address->zip, $address->city), ' ,') : '',
            $contact?->tax_no ? ', ' . __d('expenses', 'Tax number') . ' ' . $contact->tax_no : '',
            '',
        ))), 'params' => ['colspan' => 7]],
    ]];
    foreach ($group['items'] as $item) {
        $overdue = $item['date_due'] !== null && $item['date_due']->lessThan($until)
            ? (int)$item['date_due']->diffInDays($until)
            : null;
        $body[] = ['columns' => [
            h((string)$item['order_no']),
            $item['date']?->format('d.m.Y') ?? '',
            h($item['doc_no'] ?? __d('expenses', '(without document)')),
            $item['date_due']?->format('d.m.Y') ?? '',
            ['html' => $overdue === null ? '' : (string)$overdue, 'params' => $right],
            ['html' => $fmt($item['amount']), 'params' => $right],
            ['html' => $fmt($item['open']), 'params' => $right],
        ]];
    }
    $body[] = ['params' => ['style' => 'font-style:italic'], 'columns' => [
        ['html' => __d('expenses', 'Total') . ' ' . h((string)$contact?->title) . ':',
            'params' => ['colspan' => 6, 'class' => 'right-align']],
        ['html' => $fmt($group['open']), 'params' => $right],
    ]];
}
$flush();

if (!empty($groups)) {
    $panels['total'] = ['lines' => [['html' => sprintf(
        '<p class="right-align"><b>%s: %s</b><br><small>%s</small></p>',
        __d('expenses', 'Total open'),
        $fmt($total),
        __d('expenses', 'Open amount is debit minus credit: positive for receivables, negative for payables.'),
    )]]];
}

echo $this->Lil->panels([
    'title_for_layout' => __d('expenses', 'Open Items'),
    'panels' => $panels,
], 'Expenses.Ledger.openItems');
