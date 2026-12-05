<?php
/**
 * A new personal token, shown once, with the command for Claude Code.
 *
 * @var \App\View\AppView $this
 * @var string $token
 * @var \App\Model\Entity\McpGrant $grant
 * @var string $endpoint
 */
$command = sprintf(
    'claude mcp add --transport http arhint %s --header "Authorization: Bearer %s"',
    $endpoint,
    $token,
);

echo $this->Lil->panels([
    'title_for_layout' => __('Personal token'),
    'menu' => [
        'back' => [
            'title' => __('Connections with AI assistants'),
            'visible' => true,
            'url' => ['action' => 'index'],
        ],
    ],
    'panels' => [
        'token' => ['lines' => [
            ['html' => '<p><strong>' . h(__(
                'The token is shown only once. Save it now; whoever has it acts as you until {0}.',
                $grant->expires->i18nFormat('d. M. yyyy'),
            )) . '</strong></p>'],
            ['html' => '<p><code style="word-break: break-all">' . h($token) . '</code></p>'],
            ['html' => '<p>' . h(__('Command for Claude Code:')) . '</p>'],
            ['html' => '<pre style="white-space: pre-wrap; word-break: break-all">' . h($command) . '</pre>'],
        ]],
    ],
], 'McpGrants.token');
