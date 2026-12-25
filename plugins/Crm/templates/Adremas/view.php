<?php

use Cake\Collection\Collection;
use Cake\Core\Configure;
use Cake\Routing\Router;

$this->set('title', h($adrema->title));

$canEdit = $this->getCurrentUser()->can('edit', $adrema);
$viewAdremaPanels = [
    'title_for_layout' => h($adrema->title) . ' :: ' . __d('crm', 'Adrema'),
    'menu' => [
        'edit' => [
            'title' => __d('crm', 'Edit'),
            'visible' => $canEdit,
            'url' => [
                'action' => 'edit',
                $adrema->id,
            ],
        ],
        'values' => [
            'title' => __d('crm', 'Additional'),
            'visible' => $canEdit,
            'url' => [
                'action' => 'adremaFields',
                $adrema->id,
            ],
        ],
        'delete' => [
            'method' => 'post',
            'title' => __d('crm', 'Delete'),
            'visible' => $canEdit,
            'url' => [
                'action' => 'delete',
                $adrema->id,
            ],
            'params' => [
                'confirm' => __d('crm', 'Are you sure you want to delete the adrema?'),
            ],
        ],
        'email' => $adrema->kind != 'email' ? null : [
            'title' => __d('crm', 'Email'),
            'visible' => $this->getCurrentUser()->can('send', $adrema),
            'url' => [
                'controller' => 'Adremas',
                'action' => 'email',
                $adrema->id,
            ],
        ],
        'labels' => $adrema->kind != 'labels' ? null : [
            'title' => __d('crm', 'Labels'),
            'visible' => true,
            'url' => [
                'controller' => 'Adremas',
                'action' => 'labels',
                $adrema->id,
            ],
            'params' => [
                'confirm' => __d('crm', 'Are you sure you want to print labels?'),
            ],
        ],
    ],
    'panels' => [
        'tabs' => ['lines' => [
            'pre' => '<div class="row view-panel"><div class="col s12"><ul class="tabs">',
            'addresses' => sprintf(
                '<li class="tab col"><a href="%1$s" target="_self"%3$s>%2$s</a></li>',
                $this->Url->build([$adrema->id, '?' => ['tab' => 'addresses']]),
                __d('crm', 'Addresses'),
                $this->getRequest()->getQuery('tab', 'addresses') == 'addresses' ? ' class="active"' : '',
            ),
            'attachments' => sprintf(
                '<li class="tab col"><a href="%1$s" target="_self"%3$s>%2$s</a></li>',
                $this->Url->build([$adrema->id, '?' => ['tab' => 'attachments']]),
                __d('crm', 'Attachments'),
                $this->getRequest()->getQuery('tab') == 'attachments' ? ' class="active"' : '',
            ),
            'logs' => sprintf(
                '<li class="tab col"><a href="%1$s" target="_self"%3$s>%2$s</a></li>',
                $this->Url->build([$adrema->id, '?' => ['tab' => 'logs']]),
                __d('crm', 'Logs'),
                $this->getRequest()->getQuery('tab') == 'logs' ? ' class="active"' : '',
            ),
            'post' => '</ul></div>',
        ]],
        'tabs_end' => '</div>',
    ],
];

/** DISPLAY ADDITIONAL FIELDS */
$additionalFields = Configure::read(implode('.', ['Crm', $adrema->kind, $adrema->kind_type, 'form']));
if ($additionalFields && count($additionalFields) != 0) {
    $additionalFieldsPanel = ['lines' => []];
    foreach ($additionalFields as $fieldName => $fieldConfig) {
        $additionalFieldsPanel['lines'][$fieldName] = [
            'label' => h($fieldConfig['parameters']['options']['label'] ?? $fieldName),
            'html' => h($adrema->user_data[$fieldName] ?? ''),
        ];
        if (
            isset($fieldConfig['parameters']['options']['type']) &&
            $fieldConfig['parameters']['options']['type'] === 'file' && !empty($adrema->user_data[$fieldName])
        ) {
            $attachment = (new Collection($adrema->form_attachments))
                ->firstMatch(['id' => $adrema->user_data[$fieldName]]);
            if ($attachment) {
                $additionalFieldsPanel['lines'][$fieldName]['html'] = $this->Html->link(
                    (string)$attachment->filename,
                    [
                        'prefix' => false,
                        'plugin' => false,
                        'controller' => 'Attachments',
                        'action' => 'preview',
                        $attachment->id,
                        '?' => ['redirect' => Router::url(null, true)],
                    ],
                    ['class' => 'AttacmhmentPreviewLink'],
                );
            }
        }
    }
    if (!empty($additionalFieldsPanel['lines'])) {
        $this->Lil->insertIntoArray(
            $viewAdremaPanels['panels'],
            [
                'title_additional_fields' => ['lines' => [sprintf('<h3>%s</h3>', __d('crm', 'Additional Fields'))]],
                'additional_fields' => $additionalFieldsPanel],
            ['before' => 'tabs'],
        );
    }
}

$activeTab = $this->getRequest()->getQuery('tab', 'addresses');
$this->set('tab', $activeTab);

switch ($activeTab) {
    case 'addresses':
        $addressesTable = [
            'parameters' => ['id' => 'AddressesList'],
            'post' => !$canEdit ? '' : '<p>' . $this->Html->link(
                __d('crm', 'Add new address'),
                ['controller' => 'AdremasContacts', 'action' => 'edit', '?' => ['adrema' => $adrema->id]],
                ['class' => 'btn-small filled'],
            ) . '</p>',
            'head' => ['rows' => [0 => ['columns' => [
                'checked' => '<input type="checkbox" />',
                'title' => __d('crm', 'Title'),
                'address' => __d('crm', 'Address'),
                'email' => __d('crm', 'Email'),
                'actions' => '&nbsp;',
            ]]]],
        ];

        foreach ($addresses as $address) {
            if (!$address->belongsToMailing($adrema)) {
                $addressesTable['body']['rows'][] = ['columns' => [
                    'checked' => '',
                    'title' => h(__d('crm', 'Invalid mailing address.')),
                    'address' => '',
                    'email' => '',
                    'actions' => !$canEdit ? '' : ['html' => $this->Form->postLink(__d('crm', 'Delete'), [
                        'controller' => 'AdremasContacts', 'action' => 'delete', $address->id,
                    ], ['confirm' => __('Are you sure you want to delete this item?')])],
                ]];
                continue;
            }
            $addressesTable['body']['rows'][] = ['columns' => [
                'checked' => '&nbsp;',
                'title' => h($address->contact->title ?? 'N/A'),
                'address' => h($address->contacts_address ?? ''),
                'email' => h($address->contacts_email->email ?? ''),
                'actions' => !$canEdit ? '' : ['params' => ['class' => 'nowrap'], 'html' =>
                    $this->Lil->editLink(['controller' => 'AdremasContacts', 'action' => 'edit', $address->id]) . ' ' .
                    $this->Form->postLink(__d('crm', 'Delete'), ['controller' => 'AdremasContacts', 'action' => 'delete', $address->id], ['confirm' => __('Are you sure you want to delete this item?')]),
                ],
            ]];
        }

        $addressesPanel['addresses'] = [
            'params' => ['class' => 'adrema-panel'],
            'html' => $this->Lil->table($addressesTable),
        ];

        $this->Lil->insertIntoArray($viewAdremaPanels['panels'], $addressesPanel);

        break;
    case 'attachments':
        $attachmentsPanel['attachments'] = [
            'params' => ['class' => 'adrema-panel'],
            'html' => $this->Lil->table($this->Arhint->attachmentsTable(
                $adrema->attachments ?? [],
                'Adrema',
                $adrema->id,
                ['redirectUrl' => Router::url(null, true), 'showAddButton' => true],
            )['table']),
        ];

        $this->Lil->insertIntoArray($viewAdremaPanels['panels'], $attachmentsPanel);

        break;
    case 'logs':
        $logsPanel['logs'] = [
            'params' => ['class' => 'adrema-panel'],
            'html' => $this->element('logs', ['logs' => $logs]),
        ];
        $this->Lil->insertIntoArray($viewAdremaPanels['panels'], $logsPanel);
        break;
}

////////////////////////////////////////////////////////////////////////////////////////////////
echo $this->Lil->panels($viewAdremaPanels, 'Crm.Adremas.view');
