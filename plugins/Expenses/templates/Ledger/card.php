<?php
/**
 * Account and/or partner card (kartica konta / partnerja).
 *
 * @var \App\View\AppView $this
 * @var array{opening: array{debit: float, credit: float}, lines: array<\Expenses\Model\Entity\BookingOrderEntry>}|null $card
 * @var \Cake\I18n\Date $from
 * @var \Cake\I18n\Date $to
 * @var int|null $accountId
 * @var string|null $partnerId
 * @var array<int, string> $accounts
 * @var \Expenses\Model\Entity\Partner|null $partner
 */

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);

$titleParts = [];
if ($accountId !== null && isset($accounts[$accountId])) {
    $titleParts[] = h(trim($accounts[$accountId], "\u{00A0}"));
}
if ($partner !== null) {
    $titleParts[] = h((string)($partner->contact->title ?? ''))
        . ' ' . $this->Html->link('×', ['?' => array_filter([
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'account' => $accountId,
        ])], ['title' => __d('expenses', 'Remove partner filter')]);
}

$panels = [
    'filter' => ['lines' => [['html' => $this->element(
        'Expenses.ledger_filter',
        compact('from', 'to', 'accounts', 'accountId', 'partnerId'),
    )]]],
    'title' => ['lines' => [['html' => sprintf(
        '<h3>%s %s – %s</h3><p>%s</p>',
        __d('expenses', 'Ledger Card'),
        $from->format('d.m.Y'),
        $to->format('d.m.Y'),
        implode('<br>', $titleParts),
    )]]],
];

if ($card === null) {
    $panels['table'] = ['lines' => [[
        'html' => sprintf('<p><i>%s</i></p>', __d('expenses', 'Choose an account or a partner.')),
    ]]];
} else {
    $balance = $card['opening']['debit'] - $card['opening']['credit'];
    $rows = [[
        'params' => ['class' => 'ledger-sum'],
        'columns' => [
            ['html' => $from->format('d.m.Y')],
            ['html' => __d('expenses', 'Opening balance'), 'params' => ['colspan' => 4]],
            ['html' => $fmt($card['opening']['debit']), 'params' => ['class' => 'right-align']],
            ['html' => $fmt($card['opening']['credit']), 'params' => ['class' => 'right-align']],
            ['html' => $fmt($balance), 'params' => ['class' => 'right-align']],
        ],
    ]];
    $turnoverDebit = 0.0;
    $turnoverCredit = 0.0;
    foreach ($card['lines'] as $entry) {
        $order = $entry->booking_order;
        $turnoverDebit += (float)$entry->debit;
        $turnoverCredit += (float)$entry->credit;
        $balance += (float)$entry->debit - (float)$entry->credit;
        $rows[] = ['columns' => [
            ['html' => h($order->date_created->format('d.m.Y'))],
            ['html' => $this->Html->link(
                (string)$order->no,
                ['controller' => 'BookingOrders', 'action' => 'view', $order->id],
            )],
            ['html' => $entry->account ? h((string)$entry->account->code) : '', 'params' => [
                'title' => $entry->account ? h($entry->account->name) : '',
            ]],
            ['html' => $entry->partner && $entry->partner->contact ? $this->Html->link(
                (string)$entry->partner->contact->title,
                ['?' => array_filter([
                    'from' => $from->format('Y-m-d'),
                    'to' => $to->format('Y-m-d'),
                    'account' => $accountId,
                    'partner' => $entry->partner_id,
                ])],
            ) : ''],
            ['html' => h((string)($entry->descript ?: $order->title))],
            ['html' => (float)$entry->debit ? $fmt($entry->debit) : '', 'params' => ['class' => 'right-align']],
            ['html' => (float)$entry->credit ? $fmt($entry->credit) : '', 'params' => ['class' => 'right-align']],
            ['html' => $fmt($balance), 'params' => ['class' => 'right-align']],
        ]];
    }

    $panels['table'] = ['lines' => [['table' => [
        'params' => ['class' => 'ledger-table'],
        'head' => ['rows' => [['columns' => [
            __d('expenses', 'Date'),
            __d('expenses', 'Booking Order'),
            __d('expenses', 'Account'),
            __d('expenses', 'Partner'),
            __d('expenses', 'Description'),
            ['html' => __d('expenses', 'Debit'), 'params' => ['class' => 'right-align']],
            ['html' => __d('expenses', 'Credit'), 'params' => ['class' => 'right-align']],
            ['html' => __d('expenses', 'Balance'), 'params' => ['class' => 'right-align']],
        ]]]],
        'body' => ['rows' => $rows],
        'foot' => ['rows' => [
            ['columns' => [
                ['html' => __d('expenses', 'Turnover') . ':', 'params' => ['colspan' => 5, 'class' => 'right-align']],
                ['html' => $fmt($turnoverDebit), 'params' => ['class' => 'right-align']],
                ['html' => $fmt($turnoverCredit), 'params' => ['class' => 'right-align']],
                ['html' => ''],
            ]],
            ['columns' => [
                ['html' => __d('expenses', 'Closing balance') . ':', 'params' => [
                    'colspan' => 5, 'class' => 'right-align',
                ]],
                ['html' => $fmt($card['opening']['debit'] + $turnoverDebit), 'params' => ['class' => 'right-align']],
                ['html' => $fmt($card['opening']['credit'] + $turnoverCredit), 'params' => ['class' => 'right-align']],
                ['html' => $fmt($balance), 'params' => ['class' => 'right-align']],
            ]],
        ]],
    ]]]];
}

echo $this->Lil->panels([
    'title_for_layout' => __d('expenses', 'Ledger Card'),
    'panels' => $panels,
], 'Expenses.Ledger.card');
