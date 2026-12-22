<?php
/**
 * Consent page of the MCP server: the signed-in user allows an AI client to act as them. The name of the
 * client is what it registered itself, not verified.
 *
 * @var \App\View\AppView $this
 * @var string $clientName
 * @var string $redirectHost
 * @var string $requestedScope `read` or `write`: the widest scope the user may grant.
 */
use App\Model\Entity\McpGrant;

$scopeOptions = [McpGrant::SCOPE_READ => __('Read only')];
if ($requestedScope === McpGrant::SCOPE_WRITE) {
    $scopeOptions[McpGrant::SCOPE_WRITE] = __('Read and change');
}

$intro = sprintf(
    '<p>%s</p><p>%s</p>',
    __(
        'The application {0} (it gave this name itself, not verified) asks for access to your data. After you '
        . 'confirm, you are returned to {1}.',
        '<strong>' . h($clientName) . '</strong>',
        '<strong>' . h($redirectHost) . '</strong>',
    ),
    h(__(
        'The application will read (and, if you allow it, change) documents, invoices, travel orders and other '
        . 'data as you, within your own permissions. The data it works with is sent to this application and to '
        . 'its AI provider. You can revoke access under "Connections with AI assistants".',
    )),
);

echo $this->Lil->form([
    'title_for_layout' => __('Connect an AI assistant'),
    'form' => ['defaultHelper' => $this->Form, 'lines' => [
        'info' => $intro,
        'form_start' => ['method' => 'create', 'parameters' => [null, [
            'url' => $this->request->getRequestTarget(),
        ]]],
        // The label is printed apart: the radio template puts it after the options, where the absolute
        // positioned label of an input-field covers them.
        'scope_label' => sprintf('<p>%s</p>', h(__('The application may') . ':')),
        'scope' => ['method' => 'control', 'parameters' => ['scope', [
            'type' => 'radio',
            'options' => $scopeOptions,
            'default' => $requestedScope,
            'label' => false,
        ]]],
        'unlock' => ['method' => 'unlockField', 'parameters' => ['decision']],
        'buttons_start' => '<div style="display: flex; gap: 12px; margin-top: 16px;">',
        'allow' => ['method' => 'button', 'parameters' => [__('Allow'), [
            'type' => 'submit',
            'name' => 'decision',
            'value' => 'allow',
        ]]],
        'deny' => ['method' => 'button', 'parameters' => [__('Deny'), [
            'type' => 'submit',
            'name' => 'decision',
            'value' => 'deny',
            'class' => 'btn-flat',
        ]]],
        'buttons_end' => '</div>',
        'form_end' => ['method' => 'end'],
    ]],
], 'OAuthConsent.consent');
