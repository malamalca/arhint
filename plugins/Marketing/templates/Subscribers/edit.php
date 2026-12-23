<?php
/**
 * Add or edit a subscriber.
 *
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingSubscriber $subscriber
 * @var array<string, string> $statuses
 * @var array<string, int> $tagCounts
 */

$control = fn(string $field, array $options) => ['method' => 'control', 'parameters' => [$field, $options]];

echo $this->Lil->form([
    'title_for_layout' => $subscriber->isNew()
        ? __d('marketing', 'Add Subscriber')
        : __d('marketing', 'Edit Subscriber'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [$subscriber]],
            'email' => $control('email', ['type' => 'email', 'label' => __d('marketing', 'E-mail') . ':']),
            'name' => $control('name', ['type' => 'text', 'label' => __d('marketing', 'Name') . ':']),
            'tags' => $control('tags', [
                'type' => 'text',
                'id' => 'marketing-tag-names',
                'label' => __d('marketing', 'Tags (separated by commas)') . ':',
            ]),
            'tag_choices' => $this->element('Marketing.tag_choices', compact('tagCounts')),
            'status' => $control('status', [
                'type' => 'select',
                'options' => $statuses,
                'label' => __d('marketing', 'Status') . ':',
            ]),
            'notes' => $control('notes', ['type' => 'textarea', 'label' => __d('marketing', 'Notes') . ':']),
            'consent' => '<p><small>' . __d('marketing', 'Enter both consent fields only if documented. Imports apply them to new subscribers only.') . '</small></p>',
            'consent_source' => $control('consent_source', [
                'type' => 'text', 'label' => __d('marketing', 'Consent source'),
            ]),
            'consent_at' => $control('consent_at', [
                'type' => 'datetime', 'label' => __d('marketing', 'Consent date and time'),
            ]),
            'submit' => ['method' => 'submit', 'parameters' => [__d('marketing', 'Save')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
], 'Marketing.Subscribers.edit');
