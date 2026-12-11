<?php
/**
 * Add or edit a fixed asset.
 *
 * @var \App\View\AppView $this
 * @var \Expenses\Model\Entity\FixedAsset $asset
 * @var array<int, string> $accounts
 * @var array<int, string> $assetAccounts
 */

$control = fn(string $field, array $options) => [
    'method' => 'control',
    'parameters' => [$field, $options],
];

$assetEdit = [
    'title_for_layout' => $asset->isNew()
        ? __d('expenses', 'Add Fixed Asset')
        : __d('expenses', 'Edit Fixed Asset'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [$asset],
            ],
            'fs_basics_start' => '<fieldset>',
            'lg_basics' => sprintf('<legend>%s</legend>', __d('expenses', 'Fixed asset')),
            'no' => $control('no', ['type' => 'text', 'label' => __d('expenses', 'Inventory number') . ':']),
            'title' => $control('title', ['type' => 'text', 'label' => __d('expenses', 'Title') . ':']),
            'descript' => $control('descript', ['type' => 'textarea', 'label' => __d('expenses', 'Description') . ':']),
            'fs_basics_end' => '</fieldset>',

            'fs_values_start' => '<fieldset>',
            'lg_values' => sprintf('<legend>%s</legend>', __d('expenses', 'Value and depreciation')),
            'date_acquired' => $control('date_acquired', [
                'type' => 'date',
                'label' => __d('expenses', 'Date acquired') . ':',
            ]),
            'date_in_use' => $control('date_in_use', [
                'type' => 'date',
                'label' => __d('expenses', 'In use since (depreciation starts next month)') . ':',
            ]),
            'cost' => $control('cost', [
                'type' => 'number',
                'step' => '0.01',
                'label' => __d('expenses', 'Cost') . ':',
            ]),
            'rate' => $control('rate', [
                'type' => 'number',
                'step' => '0.01',
                'label' => __d('expenses', 'Annual depreciation rate (%)') . ':',
            ]),
            'opening_depreciation' => $control('opening_depreciation', [
                'type' => 'number',
                'step' => '0.01',
                'label' => __d('expenses', 'Depreciation booked before (outside this register)') . ':',
            ]),
            'date_disposed' => $control('date_disposed', [
                'type' => 'date',
                'label' => __d('expenses', 'Date disposed') . ':',
            ]),
            'fs_values_end' => '</fieldset>',

            'fs_accounts_start' => '<fieldset>',
            'lg_accounts' => sprintf('<legend>%s</legend>', __d('expenses', 'Accounts')),
            'account_id' => $control('account_id', [
                'type' => 'select',
                'label' => __d('expenses', 'Asset account') . ':',
                'options' => $assetAccounts,
                'empty' => '',
            ]),
            'correction_account_id' => $control('correction_account_id', [
                'type' => 'select',
                'label' => __d('expenses', 'Accumulated depreciation account (empty = default)') . ':',
                'options' => $accounts,
                'empty' => '',
            ]),
            'expense_account_id' => $control('expense_account_id', [
                'type' => 'select',
                'label' => __d('expenses', 'Depreciation expense account (empty = default)') . ':',
                'options' => $accounts,
                'empty' => '',
            ]),
            'fs_accounts_end' => '</fieldset>',

            'submit' => [
                'method' => 'submit',
                'parameters' => [__d('expenses', 'Save')],
            ],
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];

echo $this->Lil->form($assetEdit, 'Expenses.FixedAssets.edit');
