<?php
use App\Service\UserAccess;

$this->Html->css('users', ['block' => 'css']);
$this->Html->script('users-edit', ['block' => 'script']);

$control = static fn(string $name, string|false $label, array $options = []) => [
    'method' => 'control',
    'parameters' => [$name, ['label' => $label] + $options + [
        'class' => 'browser-default no-autoinit',
        'templates' => ['formGroup' => '{{label}}{{input}}'],
    ]],
];
$password = [
    'type' => 'password',
    'value' => '',
    'autocomplete' => 'new-password',
    'required' => $user->isNew(),
];
$lines = [
    'form_start' => ['method' => 'create', 'parameters' => [$user, ['id' => 'user-editor']]],
    'basics' => '<fieldset><legend>' . __('Basics') . '</legend><div class="user-grid">',
    'name' => $control('name', __('Name'), ['required' => true]),
    'email' => $control('email', __('Email'), ['type' => 'email', 'required' => true]),
    'username' => $control('username', __('Username'), ['required' => true, 'autocomplete' => 'off']),
    'login_redirect' => $control('login_redirect', __('Login Redirect')),
    'active' => $control('active', __('Active User'), ['type' => 'checkbox']),
    'email_hourly' => $control('email_hourly', __('Receive Notifications Email'), ['type' => 'checkbox']),
    'password_start' => '</div></fieldset><fieldset><legend>' .
        ($user->isNew() ? __('Password') : __('Change Password')) . '</legend><div class="user-grid">',
    'passwd' => $control('passwd', __('Password'), $password),
    'repeat_passwd' => $control('repeat_passwd', __('Repeat Password'), $password),
    'basics_end' => '</div>' . ($user->isNew() ? '' :
        '<p>' . __('Leave both fields empty to keep the current password.') . '</p>') . '</fieldset>',

    'access' => '<fieldset><legend>' . __('Privileges') . '</legend>',
    'privileges' => $control('privileges', __('Role'), ['type' => 'select', 'options' => $privileges]),
    'admin_hint' => '<p id="admin-hint" hidden>' .
        __('Administrators have access to all modules, projects and counters. Selections below apply to other roles.') . '</p>',
    'modules_title' => '<h3>' . __('Modules') . '</h3><div class="access-list">',
    'modules' => [
        'method' => 'multiCheckbox',
        'parameters' => ['modules', UserAccess::modules(), ['value' => array_keys(UserAccess::enabled($user, true))]],
    ],
    'modules_error' => ['method' => 'error', 'parameters' => ['modules']],
    'access_end' => '</div><p>' . __('Manage projects and document counters on the user overview.') . '</p></fieldset>',
];

$messages = [
    'add' => __('Add property'), 'remove' => __('Delete'), 'key' => __('Key'), 'value' => __('Value'),
    'type' => __('Type'), 'string' => __('Text'), 'number' => __('Number'), 'boolean' => __('Boolean'),
    'array' => __('Array'), 'object' => __('Object'), 'null' => 'null',
    'error' => __('Enter a valid JSON object.'), 'duplicate' => __('Enter a unique, non-empty key.'),
    'tree' => __('Visual editor'), 'source' => __('Edit JSON'), 'format' => __('Format JSON'),
    'imap' => __('Add IMAP'), 'ai' => __('Add AI settings'),
];
$lines += [
    'properties_start' => '<fieldset id="user-properties" data-labels="' . h(json_encode($messages)) . '">' .
        '<legend>' . __('Properties') . '</legend><p>' .
        __('Masked passwords and API keys are kept unchanged. Replace the value to change it.') . '</p>',
    'properties' => $control('properties', false, [
        'type' => 'textarea', 'value' => $properties, 'rows' => 10,
        'aria-label' => __('Properties (JSON)'), 'spellcheck' => 'false',
    ]),
    'properties_end' => '</fieldset>',
    'submit' => ['method' => 'button', 'parameters' => [__('Save'), ['type' => 'submit']]],
    'back' => $user->isNew() ? '' : $this->Html->link(__('Back to overview'), ['action' => 'view', $user->id], [
        'class' => 'btn text',
    ]),
    'form_end' => ['method' => 'end'],
];

echo $this->Lil->form([
    'title_for_layout' => $user->isNew() ? __('Add User') : __('Edit User') . ' · ' . h($user->name),
    'form' => ['defaultHelper' => $this->Form, 'lines' => $lines],
], 'User.edit');
