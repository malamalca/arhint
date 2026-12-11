<?php
/**
 * Journal (dnevnik knjiženja).
 *
 * @var \App\View\AppView $this
 * @var array<\Expenses\Model\Entity\BookingOrderEntry> $entries
 * @var \Cake\I18n\Date $from
 * @var \Cake\I18n\Date $to
 */

$fmt = fn($v) => $this->Number->format((float)$v, ['places' => 2, 'precision' => 2]);

$rows = [];
$totalDebit = 0.0;
$totalCredit = 0.0;
$lastOrderId = null;
foreach ($entries as $entry) {
    $order = $entry->booking_order;
    $isFirst = $order->id !== $lastOrderId;
    $lastOrderId = $order->id;
    $totalDebit += (float)$entry->debit;
    $totalCredit += (float)$entry->credit;

    $rows[] = [
        'params' => $isFirst ? ['style' => 'border-top:2px solid #ccc'] : [],
        'columns' => [
            ['html' => $isFirst ? h($order->date_created->format('d.m.Y')) : ''],
            ['html' => $isFirst ? $this->Html->link(
                (string)$order->no,
                ['controller' => 'BookingOrders', 'action' => 'view', $order->id],
            ) : ''],
            ['html' => $entry->account ? h((string)$entry->account->code) : '', 'params' => [
                'title' => $entry->account ? h($entry->account->name) : '',
            ]],
            ['html' => $entry->partner && $entry->partner->contact ? h($entry->partner->contact->title) : ''],
            ['html' => h((string)($entry->descript ?: ($isFirst ? $order->title : '')))],
            ['html' => (float)$entry->debit ? $fmt($entry->debit) : '', 'params' => ['class' => 'right-align']],
            ['html' => (float)$entry->credit ? $fmt($entry->credit) : '', 'params' => ['class' => 'right-align']],
        ],
    ];
}

$journal = [
    'title_for_layout' => __d('expenses', 'Journal'),
    'panels' => [
        'filter' => ['lines' => [['html' => $this->element('Expenses.ledger_filter', compact('from', 'to'))]]],
        'title' => ['lines' => [['html' => sprintf(
            '<h3>%s %s – %s</h3>',
            __d('expenses', 'Journal'),
            $from->format('d.m.Y'),
            $to->format('d.m.Y'),
        )]]],
        'table' => ['lines' => [empty($rows)
            ? ['html' => sprintf('<p><i>%s</i></p>', __d('expenses', 'No posted entries in this period.'))]
            : ['table' => [
                'params' => ['class' => 'ledger-table'],
                'head' => ['rows' => [['columns' => [
                    __d('expenses', 'Date'),
                    __d('expenses', 'Booking Order'),
                    __d('expenses', 'Account'),
                    __d('expenses', 'Partner'),
                    __d('expenses', 'Description'),
                    ['html' => __d('expenses', 'Debit'), 'params' => ['class' => 'right-align']],
                    ['html' => __d('expenses', 'Credit'), 'params' => ['class' => 'right-align']],
                ]]]],
                'body' => ['rows' => $rows],
                'foot' => ['rows' => [[
                    'params' => ['class' => 'ledger-sum'],
                    'columns' => [
                        [
                            'html' => __d('expenses', 'Total') . ':',
                            'params' => ['colspan' => 5, 'class' => 'right-align'],
                        ],
                        ['html' => $fmt($totalDebit), 'params' => ['class' => 'right-align']],
                        ['html' => $fmt($totalCredit), 'params' => ['class' => 'right-align']],
                    ],
                ]]],
            ]],
        ]],
    ],
];

echo $this->Lil->panels($journal, 'Expenses.Ledger.journal');
