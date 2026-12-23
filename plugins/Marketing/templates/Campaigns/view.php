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

$info = [
    __d('marketing', 'Status') => h($statuses[$campaign->status] ?? $campaign->status),
    __d('marketing', 'Subject') => h($campaign->subject),
    __d('marketing', 'From') => h(trim($campaign->from_name . ' <' . $campaign->from_email . '>')),
    __d('marketing', 'Reply-To') => h((string)$campaign->reply_to) ?: '–',
    __d('marketing', 'Recipients') => h($campaign->tagList()
        ? MarketingCampaign::tagModes()[$campaign->tag_match] . ' – ' . implode(', ', $campaign->tagList())
        : __d('marketing', 'all subscribers'))
        . ($recipients !== null ? ' ' . __d('marketing', '({0} now)', $recipients) : ''),
    __d('marketing', 'Template') => h((string)$campaign->template?->title) ?: '–',
    __d('marketing', 'Provider') => h((string)$campaign->provider?->title) ?: __d('marketing', 'default'),
    __d('marketing', 'Track clicks') => $campaign->track_clicks ? __d('marketing', 'yes') : __d('marketing', 'no'),
    __d('marketing', 'Scheduled') => $dt($campaign->scheduled),
    __d('marketing', 'Started') => $dt($campaign->started),
    __d('marketing', 'Finished') => $dt($campaign->finished),
];
$infoRows = [];
foreach ($info as $label => $value) {
    $infoRows[] = ['columns' => [h($label), $value]];
}

$buttons = [];
if ($campaign->isEditable()) {
    $buttons[] = $this->Form->postButton(
        $campaign->scheduled && $campaign->scheduled->isFuture() && $campaign->status === MarketingCampaign::DRAFT
            ? __d('marketing', 'Schedule')
            : __d('marketing', 'Start sending'),
        ['action' => 'start', $campaign->id],
        ['confirm' => __d('marketing', 'Send the campaign to {0} recipients?', (int)$recipients)],
    );
}
if ($campaign->status === MarketingCampaign::SENDING) {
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
$buttons[] = $this->Form->postButton(__d('marketing', 'Duplicate'), ['action' => 'duplicate', $campaign->id]);
if (
    !$campaign->archived && !in_array($campaign->status, [
    MarketingCampaign::SENDING, MarketingCampaign::SCHEDULED, MarketingCampaign::PAUSED,
    ], true)
) {
    $draft = $campaign->status === MarketingCampaign::DRAFT;
    $buttons[] = $this->Form->postButton(
        $draft ? __d('marketing', 'Delete') : __d('marketing', 'Archive campaign'),
        ['action' => 'delete', $campaign->id],
        ['confirm' => $draft ? __d('marketing', 'Delete this record?') : __d('marketing', 'Archive this campaign?')],
    );
}

$testForm = $this->Form->create(null, ['url' => ['action' => 'test', $campaign->id]])
    . $this->Form->control('email', [
        'type' => 'email',
        'label' => __d('marketing', 'Send a test to'),
        'value' => $this->getCurrentUser()->email ?? '',
    ])
    . $this->Form->button(__d('marketing', 'Send test'))
    . $this->Form->end();

$panels = [
    'info' => ['lines' => [['table' => ['params' => ['class' => 'ledger-table'], 'body' => ['rows' => $infoRows]]]]],
    'actions' => ['lines' => [['html' => '<div class="marketing-actions">' . implode(' ', $buttons) . '</div>']]],
    'test' => ['lines' => [['html' => $testForm]]],
];

$total = array_sum($counts);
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
    $linkRows[] = ['columns' => [
        $this->Html->link(mb_strimwidth($link->url, 0, 90, '…'), $link->url, ['target' => '_blank', 'rel' => 'noopener']),
        ['html' => (string)$link->clicks, 'params' => $right],
        ['html' => (string)$link->unique_clicks, 'params' => $right],
    ]];
}
if ($linkRows) {
    $sent = ($counts[MarketingMessage::SENT] ?? 0) + ($counts[MarketingMessage::BOUNCED] ?? 0)
        + ($counts[MarketingMessage::COMPLAINED] ?? 0);
    $panels['links'] = ['lines' => [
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
        ['table' => [
            'params' => ['class' => 'ledger-table'],
            'head' => ['rows' => [['columns' => [
                __d('marketing', 'Link'),
                ['html' => __d('marketing', 'Clicks'), 'params' => $right],
                ['html' => __d('marketing', 'Unique'), 'params' => $right],
            ]]]],
            'body' => ['rows' => $linkRows],
        ]],
    ]];
}

$errorRows = [];
foreach ($errors as $message) {
    $errorRows[] = ['columns' => [
        h($message->email),
        h($messageStatuses[$message->status] ?? $message->status),
        h((string)$message->error),
    ]];
}
if ($errorRows) {
    $panels['errors'] = ['lines' => [
        ['html' => sprintf('<h3>%s</h3>', __d('marketing', 'Delivery problems'))],
        ['table' => ['params' => ['class' => 'ledger-table'], 'body' => ['rows' => $errorRows]]],
    ]];
}

$panels['preview'] = ['lines' => [['html' => sprintf(
    '<h3>%s</h3><iframe src="%s" style="width:100%%;height:600px;border:1px solid #ddd" sandbox></iframe>',
    __d('marketing', 'Preview'),
    $this->Url->build(['action' => 'preview', $campaign->id]),
)]]];

echo $this->Lil->panels([
    'title_for_layout' => h($campaign->name),
    'menu' => [
        'edit' => [
            'title' => __d('marketing', 'Edit'),
            'visible' => $campaign->isEditable(),
            'url' => ['action' => 'edit', $campaign->id],
        ],
    ],
    'panels' => $panels,
], 'Marketing.Campaigns.view');
