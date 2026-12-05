<?php
/**
 * An authorization request that cannot be shown (unknown client, a redirect that is not registered, no PKCE
 * with S256). Never redirected.
 *
 * @var \App\View\AppView $this
 * @var string $error
 */
echo $this->Lil->panels([
    'title_for_layout' => __('Connect an AI assistant'),
    'panels' => [
        'error' => ['lines' => [['html' => sprintf(
            '<p>%s</p><p><code>%s</code></p>',
            h(__('The connection request cannot be accepted. Start the connection again in your AI application.')),
            h($error),
        )]]],
    ],
], 'OAuthConsent.error');
