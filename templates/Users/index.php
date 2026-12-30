<?php
use App\Service\UserAccess;

$this->Html->css('users', ['block' => 'css']);
$admin = $this->getCurrentUser()->hasRole('admin');

$activeCaption = match ($filter['active']) {
    true => __('Active'),
    false => __('Inactive'),
    null => __('All'),
};
$activeLink = $this->Html->link($activeCaption, '#', ['id' => 'filter-active', 'class' => 'dropdown-trigger', 'data-target' => 'dropdown-active']);

$dropdownActive = ['items' => [
    ['title' => __('All'), 'url' => ['?' => array_merge($this->getRequest()->getQuery(), ['active' => 'all'])]],
    ['title' => __('Active'), 'url' => ['?' => array_merge($this->getRequest()->getQuery(), ['active' => 1])]],
    ['title' => __('Inactive'), 'url' => ['?' => array_merge($this->getRequest()->getQuery(), ['active' => 0])]]
]];
$dropdownActive = $this->Lil->popup('active', $dropdownActive, true);

$usersTitle = __('{0} Users', $activeLink);

$usersIndex = [
    'title' => $usersTitle,
    'menu' => [
        'add' => [
            'title' => __('Add'),
            'visible' => $this->getCurrentUser()->hasRole('admin'),
            'url' => [
                'action' => 'edit',
            ]
        ]
    ],
    'actions' => [
        'lines' => [
            $dropdownActive
        ]
    ],
    'table' => [
        'params' => ['id' => 'users-list'],
        'head' => [
            'rows' => [
                ['columns' =>
                    [
                        'title' => __('Name'),
                        'email' => __('Email'),
                        'status' => __('Status'),
                        ...($admin ? ['role' => __('Role'), 'modules' => __('Modules'), 'actions' => ''] : []),
                    ],
                ]]],
    ]
];

foreach ($users as $user) {
    $columns = [
        'title' => [
            'html' => $this->Html->link(
                $user->name,
                ['action' => 'view', $user->id],
                ['class' => [$user->active == 0 ? 'strikethrough' : null]]
            )
        ],
        'email' => ['html' => h($user->email)],
        'status' => ['html' => $user->active ? __('Active account') : __('Inactive account')],
    ];
    if ($admin) {
        $columns['role'] = ['html' => UserAccess::role($user)];
        $columns['modules'] = ['html' => $user->hasRole('admin') ? __('All') :
            (implode(', ', UserAccess::enabled($user)) ?: '—')];
        $columns['actions'] = [
            'params' => ['class' => 'actions'],
            'html' => ($this->getCurrentUser()->can('edit', $user) ? $this->Lil->editLink($user->id) : '') .
                ($this->getCurrentUser()->can('delete', $user) ? $this->Lil->deleteLink($user->id) : ''),
        ];
    }
    foreach (['email', 'status', 'role', 'modules'] as $key) {
        if (isset($columns[$key])) {
            $columns[$key]['params']['data-label'] = $usersIndex['table']['head']['rows'][0]['columns'][$key];
        }
    }
    $usersIndex['table']['body']['rows'][]['columns'] = $columns;
}

///////////////////////////////////////////////////////////////////////////////////////////////
// call plugin handlers and output data
echo $this->Lil->index($usersIndex, 'Users.index');
