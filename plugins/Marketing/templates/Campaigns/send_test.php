<?php
/**
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingCampaign $campaign
 */

echo $this->Lil->form([
    'title_for_layout' => __d('marketing', 'Send test'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [
                null, ['url' => ['action' => 'test', $campaign->id]],
            ]],
            'email' => ['method' => 'control', 'parameters' => ['email', [
                'type' => 'email',
                'label' => __d('marketing', 'Send a test to'),
                'value' => $this->getCurrentUser()->email ?? '',
                'required' => true,
                'autofocus' => true,
            ]]],
            'tracking' => $campaign->track_clicks ? sprintf(
                '<p><small>%s</small></p>',
                __d('marketing', 'Test links use redirects. Test clicks do not count towards campaign statistics.'),
            ) : '',
            'submit' => ['method' => 'button', 'parameters' => [__d('marketing', 'Send test')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
], 'Marketing.Campaigns.test');
