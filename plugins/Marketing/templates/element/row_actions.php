<?php
/**
 * @var \App\View\AppView $this
 * @var string $recordId
 * @var bool $showPreview
 * @var bool $showDelete
 * @var string|null $deleteBlock Keep delete forms outside the bulk form.
 */

$button = fn(string $label): array => [
    'class' => 'btn-small filled',
    'title' => $label,
    'aria-label' => $label,
    'escapeTitle' => false,
];
$actions = [];
if (!empty($showPreview)) {
    $actions[] = $this->Html->link(
        '<i class="material-icons on-primary-text">visibility</i>',
        ['action' => 'preview', $recordId],
        $button(__d('marketing', 'Preview')) + ['target' => '_blank', 'rel' => 'noopener'],
    );
}
$actions[] = $this->Html->link(
    '<i class="material-icons on-primary-text">edit</i>',
    ['action' => 'edit', $recordId],
    $button(__d('marketing', 'Edit')),
);
if ($showDelete ?? true) {
    $actions[] = $this->Form->postLink(
        '<i class="material-icons on-primary-text">delete</i>',
        ['action' => 'delete', $recordId],
        $button(__d('marketing', 'Delete')) + [
            'confirm' => __d('marketing', 'Delete this record?'),
            'block' => $deleteBlock ?? false,
        ],
    );
}
echo '<div class="actions">' . implode(' ', $actions) . '</div>';
