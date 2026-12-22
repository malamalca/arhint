<?php
/**
 * @var \App\View\AppView $this
 * @var \Documents\Model\Entity\TravelOrdersExpense $expense
 * @var string|null $redirect
 */
use Documents\Lib\TravelSettlement;

$expenseEdit = [
    'title_for_layout' => $expense->id
        ? __d('documents', 'Edit Expense')
        : __d('documents', 'Add Expense'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => ['model' => $expense],
            ],
            'id' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'id'],
            ],
            'travel_order_id' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'travel_order_id'],
            ],
            'redirect' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'redirect', 'options' => ['value' => $redirect ?? '']],
            ],
            'start_time' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'start_time',
                    'options' => [
                        'label' => __d('documents', 'Start Time') . ':',
                        'type' => 'datetime-local',
                        'step' => 60,
                        'value' => $expense->start_time?->format('Y-m-d\TH:i'),
                    ],
                ],
            ],
            'end_time' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'end_time',
                    'options' => [
                        'label' => __d('documents', 'End Time') . ':',
                        'type' => 'datetime-local',
                        'step' => 60,
                        'value' => $expense->end_time?->format('Y-m-d\TH:i'),
                    ],
                ],
            ],
            'category' => [
                'method' => 'control',
                'parameters' => ['category', [
                    'label' => __d('documents', 'Expense category'),
                    'options' => TravelSettlement::categories(), 'empty' => true, 'required' => true,
                ]],
            ],
            'type' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'type',
                    'options' => [
                        'label' => __d('documents', 'Type') . ':',
                        'type' => 'text',
                    ],
                ],
            ],
            'description' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'description',
                    'options' => [
                        'label' => __d('documents', 'Description') . ':',
                        'type' => 'text',
                    ],
                ],
            ],
            'quantity' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'quantity',
                    'options' => [
                        'label' => __d('documents', 'Qty') . ':',
                        'type' => 'number',
                        'step' => '0.1',
                    ],
                ],
            ],
            'price' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'price',
                    'options' => [
                        'label' => __d('documents', 'Price') . ':',
                        'type' => 'number',
                        'step' => '0.01',
                    ],
                ],
            ],
            'currency' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'currency',
                    'options' => [
                        'label' => __d('documents', 'Currency') . ':',
                        'default' => 'EUR', 'maxlength' => 3,
                        'type' => 'text',
                    ],
                ],
            ],
            'evidence' => [
                'method' => 'control',
                'parameters' => ['evidence', ['label' => __d('documents', 'Receipt or archive reference')]],
            ],
            'foreign' => '<fieldset><legend>' . __d('documents', 'Foreign currency only') . '</legend>',
            'rate' => [
                'method' => 'control',
                'parameters' => ['exchange_rate', [
                    'label' => __d('documents', 'EUR per unit of foreign currency'), 'step' => '0.000000001',
                ]],
            ],
            'rate_date' => [
                'method' => 'control',
                'parameters' => ['rate_date', ['label' => __d('documents', 'Exchange rate date'), 'type' => 'date']],
            ],
            'rate_source' => [
                'method' => 'control',
                'parameters' => ['rate_source', ['label' => __d('documents', 'Exchange rate source')]],
            ],
            'daily' => '</fieldset><fieldset><legend>' . __d('documents', 'Daily allowance') . '</legend><p>' .
                __d('documents', 'One entry per 24 hours or remainder. Start at departure, then every 24 hours. Use USD for dollar rates.') . '</p>',
            'destination' => [
                'method' => 'control',
                'parameters' => ['destination', [
                    'label' => __d('documents', 'Destination'), 'options' => TravelSettlement::destinations(),
                    'empty' => true,
                ]],
            ],
            'breakfast' => [
                'method' => 'control',
                'parameters' => ['breakfast', ['label' => __d('documents', 'Breakfast included')]],
            ],
            'end_daily' => '</fieldset>',
            'approved_total' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'approved_total',
                    'options' => [
                        'label' => __d('documents', 'Approved Total') . ' (EUR)',
                        'type' => 'number',
                        'step' => '0.01',
                    ],
                ],
            ],
            'submit' => [
                'method' => 'submit',
                'parameters' => [
                    'label' => __d('documents', 'Save'),
                ],
            ],
            'form_end' => [
                'method' => 'end',
                'parameters' => [],
            ],
        ],
    ],
];

if (!$this->getCurrentUser()->hasRole('admin')) {
    unset($expenseEdit['form']['lines']['approved_total']);
}

echo $this->Lil->form($expenseEdit, 'Documents.TravelOrdersExpenses.edit');
