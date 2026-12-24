<?php
/**
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingSubscriber $subscriber
 * @var \Marketing\Model\Entity\MarketingMessage|null $unsubscribe
 * @var \Cake\Datasource\Paging\PaginatedInterface $messages
 * @var \Cake\Datasource\Paging\PaginatedInterface $activity
 */

use Marketing\Model\Entity\MarketingMessage;
use Marketing\Model\Entity\MarketingSubscriber;

$dt = fn($value) => $value ? h($value->i18nFormat('d. M. yyyy HH:mm')) : '–';
$infoLines = [
    ['label' => __d('marketing', 'E-mail') . ':', 'text' => h($subscriber->email)],
    [
        'label' => __d('marketing', 'Status') . ':',
        'text' => h(MarketingSubscriber::statuses()[$subscriber->status] ?? $subscriber->status),
    ],
];
if ($subscriber->status === MarketingSubscriber::UNSUBSCRIBED) {
    if ($unsubscribe?->campaign) {
        $infoLines[] = [
            'label' => __d('marketing', 'Unsubscribed from campaign') . ':',
            'text' => $this->Html->link($unsubscribe->campaign->name, [
                'controller' => 'Campaigns', 'action' => 'view', $unsubscribe->campaign->id,
                '#' => 'campaign-unsubscribes',
            ]),
        ];
    }
    $infoLines[] = [
        'label' => __d('marketing', 'Unsubscribed at') . ':',
        'text' => $dt($unsubscribe?->unsubscribed_at ?? $subscriber->status_changed),
    ];
}
$infoLines[] = ['label' => __d('marketing', 'Tags') . ':', 'text' => h(implode(', ', $subscriber->tagList())) ?: '–'];
if ($subscriber->notes) {
    $infoLines[] = [
        'label' => __d('marketing', 'Notes') . ':',
        'text' => '<span>' . nl2br(h($subscriber->notes)) . '</span>',
    ];
}

$statuses = MarketingMessage::statuses();
$rows = [];
foreach ($messages as $message) {
    $campaign = $message->campaign;
    $rows[] = ['columns' => [
        $this->Html->link($campaign->name, ['controller' => 'Campaigns', 'action' => 'view', $campaign->id]),
        h($statuses[$message->status] ?? $message->status),
        $dt($message->sent),
        $campaign->track_clicks ? (string)$message->clicks : __d('marketing', 'Tracking disabled'),
        $dt($message->unsubscribed_at),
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
            __d('marketing', 'Unsubscribed at'),
        ]]]],
        'body' => ['rows' => $rows],
    ]];
}

echo $this->Html->css('Marketing.analytics', ['timestamp' => 'force']);
echo $this->Lil->panels([
    'title_for_layout' => h($subscriber->name ?: $subscriber->email),
    'menu' => [
        'edit' => [
            'title' => __d('marketing', 'Edit'),
            'visible' => true,
            'url' => ['action' => 'edit', $subscriber->id],
        ],
    ],
    'pre' => '<div class="marketing-view">',
    'post' => '</div>',
    'panels' => [
        'info' => ['lines' => $infoLines],
        'activity' => ['id' => 'subscriber-activity', 'lines' => [
            ['html' => $this->element('Marketing.subscriber_activity', compact('activity'))],
        ]],
        'campaigns' => ['lines' => [
            ['html' => '<h3>' . __d('marketing', 'Campaigns') . '</h3>'],
            $history,
            $this->element('Marketing.paginator', ['results' => $messages]),
        ]],
    ],
], 'Marketing.Subscribers.view');
