<?php
/**
 * Add or edit a template: body in the editor, CSS for the head.
 *
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingTemplate $template
 */

$control = fn(string $field, array $options) => ['method' => 'control', 'parameters' => [$field, $options]];

echo $this->Lil->form([
    'title_for_layout' => $template->isNew()
        ? __d('marketing', 'Add Template')
        : __d('marketing', 'Edit Template'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [$template]],
            'title' => $control('title', ['type' => 'text', 'label' => __d('marketing', 'Title') . ':']),
            'help' => sprintf(
                '<p><small>%s</small></p>',
                __d('marketing', 'Placeholders: {{content}} (content of the campaign, required), {{name}}, '
                    . '{{email}}, {{subject}}, {{unsubscribe_url}}. Without {{unsubscribe_url}} a link to '
                    . 'unsubscribe is added at the end.'),
            ),
            'body' => $control('body', [
                'type' => 'textarea',
                'id' => 'marketing-html',
                'label' => __d('marketing', 'Body') . ':',
            ]),
            'styles' => $control('styles', [
                'type' => 'textarea',
                'label' => __d('marketing', 'CSS styles (optional; inline styles work in more e-mail clients)') . ':',
                'style' => 'font-family: monospace',
            ]),
            'submit' => ['method' => 'submit', 'parameters' => [__d('marketing', 'Save')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
], 'Marketing.Templates.edit');

echo $this->element('richtext_editor', ['fieldId' => 'marketing-html', 'email' => true]);
