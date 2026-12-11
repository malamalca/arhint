<?php
/**
 * Partner balances (saldakonti).
 *
 * @var \App\View\AppView $this
 * @var array<array{partner: \Expenses\Model\Entity\Partner, debit: float, credit: float}> $rows
 * @var \Cake\I18n\Date $from
 * @var \Cake\I18n\Date $to
 * @var int|null $accountId
 * @var bool $openOnly
 * @var array<int, string> $accounts
 */

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);

$body = [];
$total = ['debit' => 0.0, 'credit' => 0.0];
foreach ($rows as $row) {
    $saldo = $row['debit'] - $row['credit'];
    $total['debit'] += $row['debit'];
    $total['credit'] += $row['credit'];
    $body[] = ['columns' => [
        ['html' => $this->Html->link(
            (string)($row['partner']->contact->title ?? $row['partner']->id),
            ['action' => 'card', '?' => array_filter([
                'partner' => $row['partner']->id,
                'account' => $accountId,
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
            ])],
        )],
        ['html' => $fmt($row['debit']), 'params' => ['class' => 'right-align']],
        ['html' => $fmt($row['credit']), 'params' => ['class' => 'right-align']],
        ['html' => $fmt($saldo), 'params' => ['class' => 'right-align']],
    ]];
}

$partners = [
    'title_for_layout' => __d('expenses', 'Partner Balances'),
    'panels' => [
        'filter' => ['lines' => [['html' => $this->element(
            'Expenses.ledger_filter',
            compact('from', 'to', 'accounts', 'accountId', 'openOnly'),
        )]]],
        'title' => ['lines' => [['html' => sprintf(
            '<h3>%s %s – %s</h3><p>%s</p>',
            __d('expenses', 'Partner Balances'),
            $from->format('d.m.Y'),
            $to->format('d.m.Y'),
            $accountId !== null && isset($accounts[$accountId]) ? h(trim($accounts[$accountId], "\u{00A0}")) : '',
        )]]],
        'table' => ['lines' => [empty($body)
            ? ['html' => sprintf('<p><i>%s</i></p>', __d('expenses', 'No partner balances in this period.'))]
            : ['table' => [
                'params' => ['class' => 'ledger-table'],
                'head' => ['rows' => [['columns' => [
                    __d('expenses', 'Partner'),
                    ['html' => __d('expenses', 'Debit'), 'params' => ['class' => 'right-align']],
                    ['html' => __d('expenses', 'Credit'), 'params' => ['class' => 'right-align']],
                    ['html' => __d('expenses', 'Balance'), 'params' => ['class' => 'right-align']],
                ]]]],
                'body' => ['rows' => $body],
                'foot' => ['rows' => [['columns' => [
                    ['html' => __d('expenses', 'Total') . ':', 'params' => ['class' => 'right-align']],
                    ['html' => $fmt($total['debit']), 'params' => ['class' => 'right-align']],
                    ['html' => $fmt($total['credit']), 'params' => ['class' => 'right-align']],
                    ['html' => $fmt($total['debit'] - $total['credit']), 'params' => ['class' => 'right-align']],
                ]]]],
            ]],
        ]],
    ],
];

echo $this->Lil->panels($partners, 'Expenses.Ledger.partners');
