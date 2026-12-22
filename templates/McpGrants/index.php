<?php
/**
 * Connections with AI assistants: the MCP grants of the user and a form for a personal token.
 *
 * @var \App\View\AppView $this
 * @var iterable<\App\Model\Entity\McpGrant> $grants
 */
use App\Model\Entity\McpGrant;

$grantsIndex = [
    'title_for_layout' => __('Connections with AI assistants'),
    'table' => [
        'head' => ['rows' => [['columns' => [
            'label' => ['html' => __('Connection')],
            'used' => ['html' => __('Last used'), 'params' => ['class' => 'hide-on-small-only']],
            'state' => ['html' => __('State')],
            'actions' => ['html' => '&nbsp;', 'params' => ['class' => 'nowrap']],
        ]]]],
        'body' => ['rows' => []],
    ],
];
foreach ($grants as $grant) {
    $active = $grant->isActive();
    $state = match (true) {
        $grant->revoked !== null => __('revoked'),
        !$active => __('expired'),
        default => __('valid until {0}', $grant->expires->i18nFormat('d. M. yyyy')),
    };
    $kind = $grant->client_id === null ? __('personal token') : __('application (name not verified)');
    $kind .= ', ' . ($grant->scope === McpGrant::SCOPE_READ ? __('read only') : __('read and change'));
    $grantsIndex['table']['body']['rows'][]['columns'] = [
        'label' => ['html' => h($grant->label) . '<br><small>' . h($kind) . '</small>'],
        'used' => [
            'params' => ['class' => 'hide-on-small-only'],
            'html' => $grant->last_used !== null ? h($grant->last_used->i18nFormat('d. M. yyyy HH:mm')) : '&ndash;',
        ],
        'state' => ['html' => h($state)],
        'actions' => ['params' => ['class' => 'actions right nowrap'], 'html' => $active
            ? $this->Form->postLink(__('Revoke'), ['action' => 'revoke', $grant->id], [
                'confirm' => __('Are you sure you want to revoke the connection "{0}"?', $grant->label),
            ])
            : '&nbsp;'],
    ];
}
if ($grantsIndex['table']['body']['rows'] === []) {
    $grantsIndex['table']['body']['rows'][]['columns'] = [
        'empty' => ['params' => ['colspan' => 4], 'html' => h(__('No connections.'))],
    ];
}
echo $this->Lil->index($grantsIndex, 'McpGrants.index');

echo $this->Lil->form([
    'form' => [
        'defaultHelper' => $this->Form,
        'lines' => [
            'heading' => sprintf(
                '<p>%s</p><h5>%s</h5><p>%s</p>',
                h(__(
                    'An AI assistant connected here acts as you: it sees and changes only what you may see and '
                    . 'change.',
                )),
                h(__('Personal token')),
                h(__(
                    'For Claude Code or development. In Claude Desktop add Arhint as a connector; the '
                    . 'application will ask you for permission itself.',
                )),
            ),
            'form_start' => ['method' => 'create', 'parameters' => [null, ['url' => ['action' => 'add']]]],
            'label' => ['method' => 'control', 'parameters' => ['label', [
                'type' => 'text',
                'maxlength' => 200,
                'required' => true,
                'default' => 'Claude Code',
                'label' => __('Connection name') . ':',
            ]]],
            // The label is printed apart: the radio template puts it after the options, where the absolute
            // positioned label of an input-field covers them.
            'scope_label' => sprintf('<p>%s</p>', h(__('The assistant may') . ':')),
            'scope' => ['method' => 'control', 'parameters' => ['scope', [
                'type' => 'radio',
                'options' => [
                    McpGrant::SCOPE_READ => __('Read only'),
                    McpGrant::SCOPE_WRITE => __('Read and change'),
                ],
                'default' => McpGrant::SCOPE_WRITE,
                'label' => false,
            ]]],
            'submit' => ['method' => 'button', 'parameters' => [__('Create token'), ['type' => 'submit']]],
            'form_end' => ['method' => 'end'],
        ],
    ],
], 'McpGrants.add');
