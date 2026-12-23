<?php
/**
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingCampaign $campaign
 * @var \Marketing\Model\Entity\MarketingTag $tag
 */

echo $this->Lil->form([
    'title_for_layout' => __d('marketing', 'Add Tag'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [
                $tag, ['type' => 'post', 'url' => ['action' => 'tagClickers', $campaign->id]],
            ]],
            'help' => '<p>' . __d('marketing', 'Tag everyone who clicked a campaign link, excluding unsubscribe links.') . '</p>',
            'name' => ['method' => 'control', 'parameters' => ['name', [
                'type' => 'text',
                'label' => __d('marketing', 'Tag name'),
                'required' => true,
                'autofocus' => true,
                'maxlength' => 700,
            ]]],
            'submit' => ['method' => 'button', 'parameters' => [__d('marketing', 'Save')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
], 'Marketing.Campaigns.tagClickers');
