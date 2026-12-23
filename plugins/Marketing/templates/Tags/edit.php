<?php
/**
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingTag $tag
 */

$control = fn(string $field, array $options) => ['method' => 'control', 'parameters' => [$field, $options]];

echo $this->Lil->form([
    'title_for_layout' => $tag->isNew() ? __d('marketing', 'Add Tag') : __d('marketing', 'Edit Tag'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [$tag]],
            'name' => $control('name', ['type' => 'text', 'label' => __d('marketing', 'Name') . ':']),
            'help' => '<p><small>' . __d('marketing', 'Renaming a tag updates all subscribers and campaigns.')
                . '</small></p>',
            'color' => $control('color', ['type' => 'color', 'label' => __d('marketing', 'Color') . ':']),
            'submit' => ['method' => 'submit', 'parameters' => [__d('marketing', 'Save')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
], 'Marketing.Tags.edit');
