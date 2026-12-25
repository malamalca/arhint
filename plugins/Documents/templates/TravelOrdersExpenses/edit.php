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
            'category' => [
                'method' => 'control',
                'parameters' => ['category', [
                    'label' => __d('documents', 'Expense category'),
                    'options' => TravelSettlement::categories(), 'empty' => true, 'required' => true,
                ]],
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
            'daily' => '<fieldset data-expense-fields="daily"><legend>' . __d('documents', 'Daily allowance') . '</legend><p class="helper-text grey-text text-darken-1" style="font-size:0.85rem">' .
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
            'receipt' => '<div data-expense-fields="receipt">',
            'evidence' => [
                'method' => 'control',
                'parameters' => ['evidence', ['label' => __d('documents', 'Receipt or archive reference')]],
            ],
            'end_receipt' => '</div>',
            'foreign' => '<fieldset data-expense-fields="foreign"><legend>' . __d('documents', 'Foreign currency only') . '</legend>',
            'rate' => [
                'method' => 'control',
                'parameters' => ['exchange_rate', [
                    'label' => __d('documents', 'EUR per unit of foreign currency'), 'type' => 'number', 'step' => '0.000000001',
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
            'end_foreign' => '</fieldset>',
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
?>
<script>
(() => {
    const daily = document.querySelector('[data-expense-fields="daily"]');
    if (!daily || daily.dataset.bound) return;
    daily.dataset.bound = "1";
    const form = daily.closest("form");
    const fields = form.elements;
    const category = fields.namedItem("category");
    const destination = fields.namedItem("destination");
    const breakfast = form.querySelector('input[type="checkbox"][name="breakfast"]');
    const currency = fields.namedItem("currency");
    const price = fields.namedItem("price");
    const type = fields.namedItem("type");
    const receipt = form.querySelector('[data-expense-fields="receipt"]');
    const foreign = form.querySelector('[data-expense-fields="foreign"]');
    const suggestion = <?= json_encode($suggestion, JSON_THROW_ON_ERROR | JSON_HEX_TAG) ?>;
    const defaults = {};
    let lastCategory = category.value;
    let suggestedType = "";
    let suggestedPrice = "";
    let suggestedCurrency = currency.value;

    // Keep controls in the POST for CakePHP form protection. The server discards irrelevant values.
    const show = (group, visible) => {
        group.style.display = visible ? "" : "none";
        group.querySelectorAll("input,select").forEach(field => {
            if (field.type === "hidden") return;
            field.required = visible && group === foreign;
            if (field.type === "number") {
                field.step = visible ? "0.000000001" : "any";
            }
        });
    };
    const updateCurrency = () => {
        const code = currency.value.trim().toUpperCase();
        show(foreign, code.length === 3 && code !== "EUR");
    };
    const updateAllowance = () => {
        if (category.value !== "daily" || !suggestion) return;
        const choice = suggestion.prices[destination.value];
        const periodMatches = fields.start_time.value === suggestion.start && fields.end_time.value === suggestion.end;
        if (!price.value || price.value === suggestedPrice) {
            const amount = choice && periodMatches ? (breakfast.checked ? choice.breakfast : choice.amount) : null;
            suggestedPrice = amount ? amount.toFixed(2) : "";
            price.value = suggestedPrice;
        }
        if (choice && (!currency.value || currency.value === suggestedCurrency)) {
            suggestedCurrency = choice.currency;
            currency.value = suggestedCurrency;
        }
        updateCurrency();
        window.M?.updateTextFields?.();
    };
    const updateCategory = () => {
        const isDaily = category.value === "daily";
        fields.end_time.readOnly = isDaily;
        show(daily, isDaily);
        show(receipt, !!category.value && !isDaily);
        destination.required = isDaily;
        if (category.value !== lastCategory) {
            if (!type.value || type.value === suggestedType) {
                suggestedType = category.selectedOptions[0]?.textContent.trim() || "";
                type.value = suggestedType;
            }
            if (suggestion && isDaily) {
                for (const key of ["start_time", "end_time", "quantity", "price", "currency"]) {
                    defaults[key] = fields[key].value;
                }
                fields.start_time.value = suggestion.start;
                fields.end_time.value = suggestion.end;
                fields.quantity.value = "1";
                suggestedCurrency = currency.value;
                price.value = "";
                updateAllowance();
            } else if (lastCategory === "daily") {
                for (const [key, value] of Object.entries(defaults)) fields[key].value = value;
            }
            lastCategory = category.value;
        }
        updateCurrency();
        window.M?.updateTextFields?.();
    };
    category.addEventListener("change", updateCategory);
    destination.addEventListener("change", updateAllowance);
    breakfast.addEventListener("change", updateAllowance);
    fields.start_time.addEventListener("change", updateAllowance);
    fields.end_time.addEventListener("change", updateAllowance);
    currency.addEventListener("input", updateCurrency);
    currency.addEventListener("change", updateCurrency);
    updateCategory();
})();
</script>
