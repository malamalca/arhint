<?php
    use App\Service\UserAccess;

    $pageTitle = __('User data for {0}', h($user->name));

    $userView = [
        'title' => $pageTitle,
        'menu' => [
            'edit' => [
                'title' => __('Edit'),
                'visible' => $this->getCurrentUser()->can('edit', $user),
                'url' => ['action' => 'edit', $user->id],
            ],
            'delete' => [
                'title' => __('Delete'),
                'visible' => $this->getCurrentUser()->can('delete', $user),
                'url' => ['action' => 'delete', $user->id],
                'params' => [
                    'confirm' => __('Are you sure you want to delete this user?')
                ]
            ]
        ],
        'actions' => [
            'lines' => [
            ]
        ],
        'panels' => [
            'basics' => ['lines' => [
                'name' => ['label' => __('Name'), 'html' => h($user->name)],
                'username' => ['label' => __('Username'), 'html' => h($user->username)],
                'email' => ['label' => __('Email'), 'html' => h($user->email)]
            ]],
        ],
    ];

    if (isset($assignments)) {
        $this->Html->css('users', ['block' => 'css']);
        $this->Html->script('users-access', ['block' => 'script']);
        $userView['panels']['basics']['id'] = 'user-overview';
        $userView['panels']['basics']['pre'] = '<div class="access-heading"><h3>' . __('Account details') . '</h3>' .
            $this->Html->link(__('Edit User'), ['action' => 'edit', $user->id], ['class' => 'btn outlined']) . '</div>';
        $userView['panels']['basics']['lines'] += [
            'status' => ['label' => __('Status'), 'html' => $user->active ? __('Active account') : __('Inactive account')],
            'role' => ['label' => __('Role'), 'html' => UserAccess::role($user)],
            'modules' => ['label' => __('Modules'), 'html' => implode(', ', UserAccess::enabled($user)) ?: '—'],
            'login_redirect' => ['label' => __('Login Redirect'), 'html' => h($user->login_redirect ?: '/')],
            'email_hourly' => ['label' => __('Email Notifications'), 'html' => $user->email_hourly ? __('Yes') : __('No')],
        ];
        $userView['panels']['access'] = ['html' => $this->element('user_access', compact('user', 'assignments'))];
    }

    echo $this->Lil->panels($userView, 'Users.view');
