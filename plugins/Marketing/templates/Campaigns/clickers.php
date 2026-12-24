<?php
/**
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingCampaign $campaign
 * @var \Marketing\Model\Entity\MarketingLink $link
 * @var bool $bots
 * @var iterable<\Marketing\Model\Entity\MarketingSubscriber|\Marketing\Model\Entity\MarketingMessage> $subscribers
 */
$rows = [];
foreach ($subscribers as $subscriber) {
    $rows[] = ['columns' => [
        $this->Html->link($subscriber->email, $campaign->crm_contacts
            ? ['plugin' => 'Crm', 'controller' => 'Contacts', 'action' => 'view', $subscriber->contact_id]
            : ['controller' => 'Subscribers', 'action' => 'view', $subscriber->id]),
        h((string)$subscriber->name),
    ]];
}

echo $this->Lil->panels([
    'title_for_layout' => __d('marketing', 'Clicks') . ' – ' . h($campaign->name),
    'panels' => [
        'link' => ['lines' => [
            [
                'label' => __d('marketing', 'Campaign') . ':',
                'html' => $this->Html->link($campaign->name, ['action' => 'view', $campaign->id, '#' => 'campaign-links']),
            ],
            ['label' => __d('marketing', 'Link') . ':', 'text' => h($link->url)],
        ]],
        'subscribers' => ['lines' => [
            ['html' => sprintf(
                '<h3>%s</h3>',
                $bots ? __d('marketing', 'Subscribers with bot clicks') : __d('marketing', 'Subscribers'),
            )],
            $rows ? ['table' => [
                'params' => ['class' => 'ledger-table'],
                'head' => ['rows' => [['columns' => [__d('marketing', 'E-mail'), __d('marketing', 'Name')]]]],
                'body' => ['rows' => $rows],
            ]] : __d('marketing', 'No subscribers found.'),
            $this->element('Marketing.paginator', ['results' => $subscribers]),
        ]],
    ],
], 'Marketing.Campaigns.clickers');
