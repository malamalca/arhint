<?php
/**
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingSubscriber $subscriber
 * @var iterable<\Marketing\Model\Entity\MarketingMessage> $messages
 */

use Marketing\Model\Entity\MarketingMessage;
use Marketing\Model\Entity\MarketingSubscriber;

$info = [
    __d('marketing', 'E-mail') => h($subscriber->email),
    __d('marketing', 'Status') => h(MarketingSubscriber::statuses()[$subscriber->status] ?? $subscriber->status),
    __d('marketing', 'Tags') => h(implode(', ', $subscriber->tagList())) ?: '–',
];
if ($subscriber->notes) {
    $info[__d('marketing', 'Notes')] = nl2br(h($subscriber->notes));
}
$infoRows = [];
foreach ($info as $label => $value) {
    $infoRows[] = ['columns' => [h($label), $value]];
}

$statuses = MarketingMessage::statuses();
$rows = [];
foreach ($messages as $message) {
    $campaign = $message->campaign;
    $rows[] = ['columns' => [
        $this->Html->link($campaign->name, ['controller' => 'Campaigns', 'action' => 'view', $campaign->id]),
        h($statuses[$message->status] ?? $message->status),
        $message->sent ? h($message->sent->i18nFormat('d. M. yyyy HH:mm')) : '–',
        $campaign->track_clicks ? (string)$message->clicks : __d('marketing', 'Tracking disabled'),
    ]];
}

$history = ['html' => '<p>' . __d('marketing', 'No campaigns found.') . '</p>'];
if ($rows) {
    $history = ['table' => [
        'params' => ['class' => 'ledger-table'],
        'head' => ['rows' => [['columns' => [
            __d('marketing', 'Campaign'),
            __d('marketing', 'Status'),
            __d('marketing', 'Sent'),
            __d('marketing', 'Clicks'),
        ]]]],
        'body' => ['rows' => $rows],
    ]];
}

echo $this->Lil->panels([
    'title_for_layout' => h($subscriber->name ?: $subscriber->email),
    'menu' => [
        'edit' => [
            'title' => __d('marketing', 'Edit'),
            'visible' => true,
            'url' => ['action' => 'edit', $subscriber->id],
        ],
    ],
    'panels' => [
        'info' => ['lines' => [['table' => ['params' => ['class' => 'ledger-table'], 'body' => ['rows' => $infoRows]]]]],
        'campaigns' => ['lines' => [
            ['html' => '<h3>' . __d('marketing', 'Campaigns') . '</h3>'],
            $history,
        ]],
    ],
], 'Marketing.Subscribers.view');
