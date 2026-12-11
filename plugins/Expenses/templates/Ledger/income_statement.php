<?php
/**
 * Income statement (izkaz poslovnega izida) with AOP items.
 *
 * @var \App\View\AppView $this
 * @var array{items: array<int, array{label: string, level: int, total: bool, amount: float}>, unmapped: array<string, float>} $statement
 * @var \Crm\Model\Entity\Contact|null $company
 * @var \Cake\I18n\Date $from
 * @var \Cake\I18n\Date $to
 */

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);
$right = ['class' => 'right-align'];

$header = sprintf('<h3>%s</h3>', __d('expenses', 'Income Statement'));
if ($company !== null) {
    $address = $company->primary_address;
    $lines = [
        __d('expenses', 'Company') => (string)$company->title,
        __d('expenses', 'Address') => $address
            ? trim(sprintf('%s, %s %s', $address->street, $address->zip, $address->city), ' ,')
            : '',
        __d('expenses', 'Tax number') => (string)$company->tax_no,
    ];
    foreach ($lines as $label => $value) {
        if ($value !== '') {
            $header .= sprintf('<div>%s: <b>%s</b></div>', $label, h($value));
        }
    }
}
$header .= sprintf(
    '<div>%s: <b>%s – %s</b></div>',
    __d('expenses', 'Period'),
    $from->format('d.m.Y'),
    $to->format('d.m.Y'),
);

$body = [];
foreach ($statement['items'] as $aop => $item) {
    $style = match (true) {
        $item['level'] === 0 => 'font-weight:700',
        $item['total'] => 'font-weight:600',
        default => '',
    };
    $body[] = [
        'params' => ['style' => $style],
        'columns' => [
            ['html' => h($item['label']), 'params' => ['style' => 'padding-left:' . (0.5 + $item['level']) . 'em']],
            ['html' => (string)$aop, 'params' => ['class' => 'center-align']],
            ['html' => $fmt($item['amount']), 'params' => $right],
        ],
    ];
}

$panels = [
    'filter' => ['lines' => [['html' => $this->element('Expenses.ledger_filter', compact('from', 'to'))]]],
    'header' => ['lines' => [['html' => $header]]],
    'table' => ['lines' => [['table' => [
        'params' => ['class' => 'ledger-table'],
        'head' => ['rows' => [['columns' => [
            __d('expenses', 'Item'),
            ['html' => 'AOP', 'params' => ['class' => 'center-align']],
            ['html' => __d('expenses', 'Current year'), 'params' => $right],
        ]]]],
        'body' => ['rows' => $body],
    ]]]],
];

if (!empty($statement['unmapped'])) {
    $list = [];
    foreach ($statement['unmapped'] as $code => $saldo) {
        $list[] = sprintf('%s (%s)', h($code), $fmt($saldo));
    }
    $panels['unmapped'] = ['lines' => [['html' => sprintf(
        '<p class="red-text">%s %s</p>',
        __d('expenses', 'These accounts have balances but no AOP item and are not included:'),
        implode(', ', $list),
    )]]];
}

echo $this->Lil->panels([
    'title_for_layout' => __d('expenses', 'Income Statement'),
    'panels' => $panels,
], 'Expenses.Ledger.incomeStatement');
