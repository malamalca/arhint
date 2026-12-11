<?php
/**
 * Trial balance (bruto bilanca).
 *
 * @var \App\View\AppView $this
 * @var array<array{account: \Expenses\Model\Entity\Account, debit: float, credit: float}> $rows
 * @var \Cake\I18n\Date $from
 * @var \Cake\I18n\Date $to
 */

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);

$body = [];
$total = ['debit' => 0.0, 'credit' => 0.0];
foreach ($rows as $row) {
    $account = $row['account'];
    $level = (int)$account->level;
    $saldo = $row['debit'] - $row['credit'];
    if ($level === 0) {
        $total['debit'] += $row['debit'];
        $total['credit'] += $row['credit'];
    }
    $style = match ($level) {
        0 => 'font-weight:700;background:#eee',
        1 => 'font-weight:700',
        default => '',
    };
    $body[] = [
        'params' => ['style' => $style],
        'columns' => [
            ['html' => $this->Html->link((string)$account->code, ['action' => 'card', '?' => [
                'account' => $account->id,
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
            ]])],
            ['html' => h($account->name), 'params' => ['style' => 'padding-left:' . (0.5 + $level) . 'em']],
            ['html' => $fmt($row['debit']), 'params' => ['class' => 'right-align']],
            ['html' => $fmt($row['credit']), 'params' => ['class' => 'right-align']],
            ['html' => $saldo > 0 ? $fmt($saldo) : '', 'params' => ['class' => 'right-align']],
            ['html' => $saldo < 0 ? $fmt(-$saldo) : '', 'params' => ['class' => 'right-align']],
        ],
    ];
}
$totalSaldo = $total['debit'] - $total['credit'];

$trialBalance = [
    'title_for_layout' => __d('expenses', 'Trial Balance'),
    'panels' => [
        'filter' => ['lines' => [['html' => $this->element('Expenses.ledger_filter', compact('from', 'to'))]]],
        'title' => ['lines' => [['html' => sprintf(
            '<h3>%s %s – %s</h3>',
            __d('expenses', 'Trial Balance'),
            $from->format('d.m.Y'),
            $to->format('d.m.Y'),
        )]]],
        'table' => ['lines' => [empty($body)
            ? ['html' => sprintf('<p><i>%s</i></p>', __d('expenses', 'No posted entries in this period.'))]
            : ['table' => [
                'params' => ['class' => 'ledger-table'],
                'head' => ['rows' => [['columns' => [
                    __d('expenses', 'Account'),
                    __d('expenses', 'Name'),
                    ['html' => __d('expenses', 'Debit'), 'params' => ['class' => 'right-align']],
                    ['html' => __d('expenses', 'Credit'), 'params' => ['class' => 'right-align']],
                    ['html' => __d('expenses', 'Balance (debit)'), 'params' => ['class' => 'right-align']],
                    ['html' => __d('expenses', 'Balance (credit)'), 'params' => ['class' => 'right-align']],
                ]]]],
                'body' => ['rows' => $body],
                'foot' => ['rows' => [['columns' => [
                    ['html' => __d('expenses', 'Total') . ':', 'params' => ['colspan' => 2, 'class' => 'right-align']],
                    ['html' => $fmt($total['debit']), 'params' => ['class' => 'right-align']],
                    ['html' => $fmt($total['credit']), 'params' => ['class' => 'right-align']],
                    ['html' => $totalSaldo > 0 ? $fmt($totalSaldo) : '', 'params' => ['class' => 'right-align']],
                    ['html' => $totalSaldo < 0 ? $fmt(-$totalSaldo) : '', 'params' => ['class' => 'right-align']],
                ]]]],
            ]],
        ]],
    ],
];

echo $this->Lil->panels($trialBalance, 'Expenses.Ledger.trialBalance');
