<?php
/**
 * A campaign: settings, actions, progress, clicks per link and errors.
 *
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingCampaign $campaign
 * @var array<string, int> $counts
 * @var iterable<\Marketing\Model\Entity\MarketingLink> $links
 * @var int $clickers
 * @var iterable<\Marketing\Model\Entity\MarketingMessage> $errors
 * @var int|null $recipients
 */

use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingMessage;

$statuses = MarketingCampaign::statuses();
$messageStatuses = MarketingMessage::statuses();
$right = ['class' => 'right-align'];
$dt = fn($value) => $value ? h($value->i18nFormat('d. M. yyyy HH:mm')) : '–';

$tags = $campaign->tagList();
$recipientText = $tags
    ? MarketingCampaign::tagModes()[$campaign->tag_match] . ' – ' . implode(', ', $tags)
    : __d('marketing', 'all subscribers');
if ($recipients !== null) {
    $recipientText .= ' ' . __d('marketing', '({0} now)', $recipients);
}

$statusLine = [
    'label' => __d('marketing', 'Status') . ':',
    'text' => h($statuses[$campaign->status] ?? $campaign->status),
];
$infoLines = [
    ['label' => __d('marketing', 'Subject') . ':', 'text' => h($campaign->subject)],
    [
        'label' => __d('marketing', 'From') . ':',
        'text' => h(trim($campaign->from_name . ' <' . $campaign->from_email . '>')),
    ],
    ['label' => __d('marketing', 'Reply-To') . ':', 'text' => h((string)$campaign->reply_to) ?: '–'],
    ['label' => __d('marketing', 'Recipients') . ':', 'text' => h($recipientText)],
    ['label' => __d('marketing', 'Template') . ':', 'text' => h((string)$campaign->template?->title) ?: '–'],
    [
        'label' => __d('marketing', 'Provider') . ':',
        'text' => h((string)$campaign->provider?->title) ?: __d('marketing', 'default'),
    ],
    [
        'label' => __d('marketing', 'Track clicks') . ':',
        'text' => $campaign->track_clicks ? __d('marketing', 'yes') : __d('marketing', 'no'),
    ],
    ['label' => __d('marketing', 'Scheduled') . ':', 'text' => $dt($campaign->scheduled)],
    ['label' => __d('marketing', 'Started') . ':', 'text' => $dt($campaign->started)],
    ['label' => __d('marketing', 'Finished') . ':', 'text' => $dt($campaign->finished)],
];

$sending = $campaign->status === MarketingCampaign::SENDING;
$buttons = [];
if ($sending) {
    $buttons[] = $this->Form->postButton(__d('marketing', 'Pause'), ['action' => 'pause', $campaign->id]);
}
if ($campaign->status === MarketingCampaign::PAUSED) {
    $buttons[] = $this->Form->postButton(__d('marketing', 'Resume'), ['action' => 'resume', $campaign->id]);
}
if (in_array($campaign->status, [MarketingCampaign::SCHEDULED, MarketingCampaign::SENDING, MarketingCampaign::PAUSED], true)) {
    $buttons[] = $this->Form->postButton(
        __d('marketing', 'Cancel'),
        ['action' => 'cancel', $campaign->id],
        ['confirm' => __d('marketing', 'Cancel the campaign? A message already in progress may still be delivered.')],
    );
}

$panels = [];
$total = array_sum($counts);
$sent = ($counts[MarketingMessage::SENT] ?? 0) + ($counts[MarketingMessage::BOUNCED] ?? 0)
    + ($counts[MarketingMessage::COMPLAINED] ?? 0);
$actions = ['html' => '<div class="marketing-actions">' . implode(' ', $buttons) . '</div>'];
if ($sending) {
    $remaining = ($counts[MarketingMessage::QUEUED] ?? 0) + ($counts[MarketingMessage::PROCESSING] ?? 0);
    $panels['sending'] = [
        'id' => 'campaign-sending',
        'lines' => [
            $statusLine,
            $actions,
            $this->element('Marketing.campaign_progress', compact('total', 'sent', 'remaining')),
        ],
    ];
} else {
    array_unshift($infoLines, $statusLine);
}
$panels['info'] = ['lines' => $infoLines];
if ($buttons && !$sending) {
    $panels['actions'] = ['lines' => [$actions]];
}

if ($total > 0) {
    $countRows = [];
    foreach ($messageStatuses as $status => $label) {
        if (!empty($counts[$status])) {
            $countRows[] = ['columns' => [h($label), ['html' => (string)$counts[$status], 'params' => $right]]];
        }
    }
    $countRows[] = ['columns' => [
        '<b>' . __d('marketing', 'Total') . '</b>',
        ['html' => '<b>' . $total . '</b>', 'params' => $right],
    ]];
    $panels['progress'] = ['lines' => [
        ['html' => sprintf('<h3>%s</h3>', __d('marketing', 'Messages'))],
        ['table' => ['params' => ['class' => 'ledger-table'], 'body' => ['rows' => $countRows]]],
    ]];
}

$linkRows = [];
foreach ($links as $link) {
    $caption = mb_strlen($link->url) > 40 ? '…' . mb_substr($link->url, -40) : $link->url;
    $linkRows[] = ['columns' => [
        $this->Html->link($caption, $link->url, ['target' => '_blank', 'rel' => 'noopener', 'title' => $link->url]),
        ['html' => (string)$link->clicks, 'params' => $right],
        ['html' => (string)$link->unique_clicks, 'params' => $right],
        ['html' => $link->bot_clicks ? $this->Html->link(
            (string)$link->bot_clicks,
            ['action' => 'clickers', $campaign->id, $link->id, '?' => ['bots' => 1]],
            ['title' => __d('marketing', 'Show bot clicks')],
        ) : '0', 'params' => $right],
        ['html' => $this->Html->link(
            '<i class="material-icons on-primary-text" aria-hidden="true">group</i>',
            ['action' => 'clickers', $campaign->id, $link->id],
            [
                'class' => 'btn-small filled',
                'escapeTitle' => false,
                'title' => __d('marketing', 'Subscribers'),
                'aria-label' => __d('marketing', 'Subscribers') . ' – ' . $link->url,
            ],
        ), 'params' => $right],
    ]];
}
if ($linkRows) {
    $panels['links'] = ['id' => 'campaign-links', 'lines' => [
        ['html' => sprintf(
            '<h3>%s</h3><p>%s</p>',
            __d('marketing', 'Clicks'),
            __d(
                'marketing',
                '{0} recipients clicked ({1} % of sent).',
                $clickers,
                $sent ? $this->Number->format($clickers / $sent * 100, ['places' => 1, 'precision' => 1]) : 0,
            ),
        )],
        $clickers ? $this->Html->link(
            __d('marketing', 'Tag subscribers who clicked'),
            ['action' => 'tagClickers', $campaign->id],
            ['class' => 'btn-small tonal campaign-tag-clickers'],
        ) : '',
        ['table' => [
            'params' => ['class' => 'ledger-table'],
            'head' => ['rows' => [['columns' => [
                __d('marketing', 'Link'),
                ['html' => __d('marketing', 'Clicks'), 'params' => $right],
                ['html' => __d('marketing', 'Unique'), 'params' => $right],
                ['html' => __d('marketing', 'Bots'), 'params' => $right],
                '',
            ]]]],
            'body' => ['rows' => $linkRows],
        ]],
    ]];
}

$errorRows = [];
foreach ($errors as $message) {
    $detail = trim((string)$message->error);
    $errorRows[] = ['columns' => [
        h($message->email) . ($detail !== '' ? '<br><small>' . h($detail) . '</small>' : ''),
        ['html' => h($messageStatuses[$message->status] ?? $message->status), 'params' => $right],
    ]];
}
if ($errorRows) {
    $panels['errors'] = ['id' => 'campaign-errors', 'lines' => [
        ['html' => sprintf('<h3>%s</h3>', __d('marketing', 'Delivery problems'))],
        ['table' => ['params' => ['class' => 'ledger-table'], 'body' => ['rows' => $errorRows]]],
        $this->element('Marketing.campaign_paginator', ['anchor' => 'campaign-errors']),
    ]];
}

$panels['preview'] = [
    'id' => 'campaign-preview',
    'lines' => [['html' => sprintf(
        '<h3>%s</h3><iframe src="%s" style="width:100%%;height:600px;border:1px solid #ddd" sandbox></iframe>',
        __d('marketing', 'Preview'),
        $this->Url->build(['action' => 'preview', $campaign->id]),
    )]],
];

$draft = $campaign->status === MarketingCampaign::DRAFT;
echo $this->Lil->panels([
    'title_for_layout' => h($campaign->name),
    'menu' => [
        'edit' => [
            'title' => __d('marketing', 'Edit'),
            'visible' => $campaign->isEditable(),
            'url' => ['action' => 'edit', $campaign->id],
        ],
        'duplicate' => [
            'title' => __d('marketing', 'Duplicate'),
            'visible' => true,
            'method' => 'post',
            'url' => ['action' => 'duplicate', $campaign->id],
        ],
        'delete' => [
            'title' => $draft ? __d('marketing', 'Delete') : __d('marketing', 'Archive campaign'),
            'visible' => ($draft && !$campaign->archived) || $campaign->canArchive(),
            'method' => 'post',
            'url' => ['action' => 'delete', $campaign->id],
            'params' => [
                'confirm' => $draft ? __d('marketing', 'Delete this record?') : __d('marketing', 'Archive this campaign?'),
            ],
        ],
        'test' => [
            'title' => __d('marketing', 'Send test'),
            'visible' => true,
            'url' => ['action' => 'test', $campaign->id],
            'params' => ['class' => 'campaign-test'],
        ],
        'start' => [
            'title' => $draft && $campaign->scheduled?->isFuture()
                ? __d('marketing', 'Schedule')
                : __d('marketing', 'Start sending'),
            'visible' => $campaign->isEditable(),
            'method' => 'post',
            'url' => ['action' => 'start', $campaign->id],
            'params' => ['confirm' => __d('marketing', 'Send the campaign to {0} recipients?', (int)$recipients)],
        ],
    ],
    'pre' => '<div class="marketing-view">',
    'post' => '</div>',
    'panels' => $panels,
], 'Marketing.Campaigns.view');

$this->Lil->jsReady(sprintf(
    '$(".campaign-test").modalPopup({title:%s});',
    json_encode(__d('marketing', 'Send test')),
));
if ($linkRows && $clickers) {
    $this->Lil->jsReady(sprintf(
        '$(".campaign-tag-clickers").modalPopup({title:%s, processSubmit:true, onJson:function(){ location.reload(); }});',
        json_encode(__d('marketing', 'Add Tag')),
    ));
}
