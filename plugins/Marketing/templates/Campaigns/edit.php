<?php
/**
 * Add or edit a campaign.
 *
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingCampaign $campaign
 * @var array<string, string> $templates
 * @var array<string, string> $providers
 * @var array<string, int> $tagCounts
 */

$control = fn(string $field, array $options) => ['method' => 'control', 'parameters' => [$field, $options]];

echo $this->Lil->form([
    'title_for_layout' => $campaign->isNew()
        ? __d('marketing', 'Add Campaign')
        : __d('marketing', 'Edit Campaign'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [$campaign]],
            'fs_basic_start' => '<fieldset>',
            'lg_basic' => sprintf('<legend>%s</legend>', __d('marketing', 'Campaign')),
            'name' => $control('name', ['type' => 'text', 'label' => __d('marketing', 'Name') . ':']),
            'tags' => $control('tags', [
                'type' => 'text',
                'id' => 'marketing-tag-names',
                'label' => __d('marketing', 'Recipient tags (empty: all subscribers)') . ':',
            ]),
            'tag_choices' => $this->element('Marketing.tag_choices', compact('tagCounts')),
            'tag_match' => $control('tag_match', [
                'type' => 'select',
                'label' => __d('marketing', 'Tag matching') . ':',
                'options' => \Marketing\Model\Entity\MarketingCampaign::tagModes(),
            ]),
            'scheduled' => $control('scheduled', [
                'type' => 'datetime',
                'label' => __d('marketing', 'Start sending at (empty: when you start it)') . ':',
            ]),
            'fs_basic_end' => '</fieldset>',

            'fs_email_start' => '<fieldset>',
            'lg_email' => sprintf('<legend>%s</legend>', __d('marketing', 'E-mail')),
            'subject' => $control('subject', ['type' => 'text', 'label' => __d('marketing', 'Subject') . ':']),
            'from_name' => $control('from_name', ['type' => 'text', 'label' => __d('marketing', 'From name') . ':']),
            'from_email' => $control('from_email', [
                'type' => 'email',
                'label' => __d('marketing', 'From e-mail (its domain must be verified at the provider, with SPF, DKIM and DMARC)') . ':',
            ]),
            'reply_to' => $control('reply_to', ['type' => 'email', 'label' => __d('marketing', 'Reply-To') . ':']),
            'template_id' => $control('template_id', [
                'type' => 'select',
                'options' => $templates,
                'empty' => __d('marketing', '-- no template --'),
                'label' => __d('marketing', 'Template') . ':',
            ]),
            'provider_id' => $providers ? $control('provider_id', [
                'type' => 'select',
                'options' => $providers,
                'empty' => __d('marketing', '-- default --'),
                'label' => __d('marketing', 'Provider') . ':',
            ]) : '',
            'track_clicks' => $control('track_clicks', [
                'type' => 'checkbox',
                'label' => __d('marketing', 'Track clicks on links'),
            ]),
            'help' => sprintf(
                '<p><small>%s</small></p>',
                __d('marketing', 'Placeholders: {{name}}, {{email}}, {{subject}}, {{unsubscribe_url}}.'),
            ),
            'content' => $control('content', [
                'type' => 'textarea',
                'id' => 'marketing-html',
                'label' => false,
                'aria-label' => __d('marketing', 'Content'),
            ]),
            'fs_email_end' => '</fieldset>',

            'submit' => ['method' => 'submit', 'parameters' => [__d('marketing', 'Save')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
], 'Marketing.Campaigns.edit');

echo $this->element('Marketing.editor');
