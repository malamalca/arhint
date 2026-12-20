<?php
/**
 * Merge two contacts.
 *
 * @var \App\View\AppView $this
 * @var int $step
 * @var string $kind
 * @var \Crm\Model\Entity\Contact|null $contactA
 * @var \Crm\Model\Entity\Contact|null $contactB
 * @var array<string> $fields
 * @var bool $suggested
 */
use Cake\Routing\Router;

$fieldLabels = [
    'title' => __d('crm', 'Title'),
    'name' => __d('crm', 'Name'),
    'surname' => __d('crm', 'Surname'),
    'job' => __d('crm', 'Job description'),
    'company_id' => __d('crm', 'Company Name'),
    'mat_no' => __d('crm', 'Mat no.'),
    'tax_no' => __d('crm', 'Tax no.'),
    'tax_status' => __d('crm', 'Tax status'),
    'descript' => __d('crm', 'Description'),
    'syncable' => __d('crm', 'Sync-able Contact'),
];

/**
 * Returns displayable value of contact field.
 */
$fieldValue = function ($contact, string $field): string {
    switch ($field) {
        case 'company_id':
            return h($contact->company->title ?? '');
        case 'tax_status':
        case 'syncable':
            return $contact->get($field) ? __d('crm', 'Yes') : __d('crm', 'No');
        default:
            return nl2br(h((string)$contact->get($field)));
    }
};

/**
 * Returns html list of contact sub items.
 */
$subitems = function ($items, callable $format): string {
    $ret = [];
    foreach ((array)$items as $item) {
        $ret[] = h($format($item)) . ($item->primary ? ' <i class="material-icons tiny">star</i>' : '');
    }

    return implode('<br />', $ret);
};

$radio = function (string $name, string $value, bool $checked, string $label): string {
    return sprintf(
        '<label><input type="radio" name="%1$s" value="%2$s"%3$s /><span>%4$s</span></label>',
        h($name),
        h($value),
        $checked ? ' checked="checked"' : '',
        $label,
    );
};

if ($step == 1) {
    $mergeForm = [
        'title_for_layout' => __d('crm', 'Merge Contacts'),
        'form' => [
            'defaultHelper' => $this->Form,
            'pre' => '<div class="form">',
            'post' => '</div>',
            'lines' => [
                'form_start' => [
                    'method' => 'create',
                    'parameters' => [null, ['type' => 'get', 'id' => 'contacts-merge-form', 'idPrefix' => 'merge']],
                ],
                'hint' => sprintf(
                    '<p>%s</p>',
                    __d('crm', 'Select two duplicate contacts. In the next step you will choose which values are kept.'),
                ),
                'suggested' => empty($suggested) ? '' : sprintf(
                    '<p class="suggested-duplicates"><i class="material-icons tiny">lightbulb_outline</i> %s</p>',
                    __d('crm', 'Suggested potential duplicates (same tax number or exactly the same title). Click "Next" to continue or select other contacts.'),
                ),
                'kind' => [
                    'method' => 'control',
                    'parameters' => [
                        'kind',
                        [
                            'type' => 'radio',
                            'label' => false,
                            'options' => ['T' => __d('crm', 'Persons'), 'C' => __d('crm', 'Companies')],
                            'value' => $kind,
                            'hiddenField' => false,
                        ],
                    ],
                ],
                'contact_a' => [
                    'method' => 'hidden',
                    'parameters' => ['contact_a', ['value' => $contactA->id ?? '', 'id' => 'merge-contact-a']],
                ],
                'contact_a_title' => [
                    'method' => 'control',
                    'parameters' => [
                        'contact_a_title',
                        [
                            'label' => ['text' => __d('crm', 'First Contact') . ':', 'class' => 'active'],
                            'value' => $contactA->title ?? '',
                            'autocomplete' => 'off',
                            'id' => 'merge-contact-a-title',
                        ],
                    ],
                ],
                'contact_b' => [
                    'method' => 'hidden',
                    'parameters' => ['contact_b', ['value' => $contactB->id ?? '', 'id' => 'merge-contact-b']],
                ],
                'contact_b_title' => [
                    'method' => 'control',
                    'parameters' => [
                        'contact_b_title',
                        [
                            'label' => ['text' => __d('crm', 'Second Contact') . ':', 'class' => 'active'],
                            'value' => $contactB->title ?? '',
                            'autocomplete' => 'off',
                            'id' => 'merge-contact-b-title',
                        ],
                    ],
                ],
                'submit' => [
                    'method' => 'button',
                    'parameters' => [__d('crm', 'Next'), ['type' => 'submit']],
                ],
                'form_end' => [
                    'method' => 'end',
                    'parameters' => [],
                ],
            ],
        ],
    ];

    echo $this->Lil->form($mergeForm, 'Crm.Contacts.merge');
    ?>
<script type="text/javascript">
    $(document).ready(function() {
        var AutocompleteContactUrl = "<?= Router::url([
            'plugin' => 'Crm',
            'controller' => 'Contacts',
            'action' => 'autocomplete',
        ], true) ?>";

        function contactKind() {
            return $("input[name=kind]:checked", "#contacts-merge-form").val() || "T";
        }

        function initContactAutocomplete(suffix) {
            var titleField = $("#merge-contact-" + suffix + "-title");
            var idField = $("#merge-contact-" + suffix);

            M.Autocomplete.init(titleField.get(0), {
                onSearch: (text, autocomplete) => {
                    $.get(AutocompleteContactUrl + "?kind=" + contactKind() + "&term=" + encodeURIComponent(text))
                        .done(function(data) {
                            autocomplete.setMenuItems(data.map((item) => ({id: item.id, text: item.value})));
                            idField.val("");
                        });
                },
                onAutocomplete: (entries) => {
                    if (entries.length == 1) {
                        idField.val(entries[0].id);
                    }
                }
            });
        }

        initContactAutocomplete("a");
        initContactAutocomplete("b");

        // contacts of different kind cannot be merged; reload to suggest duplicates of selected kind
        $("input[name=kind]", "#contacts-merge-form").change(function() {
            window.location.href = "<?= Router::url(['plugin' => 'Crm', 'controller' => 'Contacts', 'action' => 'merge']) ?>?kind=" + contactKind();
        });

        $("#contacts-merge-form").submit(function() {
            if ($("#merge-contact-a").val() === "" || $("#merge-contact-b").val() === "") {
                alert("<?= h(__d('crm', 'Please select two contacts.')) ?>");

                return false;
            }
            // titles are needed only for autocomplete
            $("#merge-contact-a-title, #merge-contact-b-title").prop("disabled", true);
        });
    });
</script>
    <?php

    return;
}

// STEP 2: pick kept contact and field values
$rows = [];

$rows[] = sprintf(
    '<tr><th>%1$s</th><td>%2$s</td><td>%3$s</td></tr>',
    __d('crm', 'Keep Contact'),
    $radio('keep', $contactA->id, true, '<strong>' . h($contactA->title) . '</strong>'),
    $radio('keep', $contactB->id, false, '<strong>' . h($contactB->title) . '</strong>'),
);

foreach ($fields as $field) {
    $valueA = $contactA->get($field);
    $valueB = $contactB->get($field);
    $pickB = (empty($valueA) && !empty($valueB));

    $rows[] = sprintf(
        '<tr><th>%1$s</th><td>%2$s</td><td>%3$s</td></tr>',
        h($fieldLabels[$field] ?? $field),
        $radio('fields[' . $field . ']', $contactA->id, !$pickB, $fieldValue($contactA, $field)),
        $radio('fields[' . $field . ']', $contactB->id, $pickB, $fieldValue($contactB, $field)),
    );
}

$subitemsInfo = [
    'contacts_emails' => [__d('crm', 'Email'), fn($e) => $e->email],
    'contacts_phones' => [__d('crm', 'Phone'), fn($p) => $p->no],
    'contacts_addresses' => [__d('crm', 'Address'), fn($a) => implode(', ', array_filter([$a->street, trim($a->zip . ' ' . $a->city)]))],
    'contacts_accounts' => [__d('crm', 'Account'), fn($a) => $a->iban],
];
foreach ($subitemsInfo as $property => [$label, $format]) {
    $rows[] = sprintf(
        '<tr><th>%1$s</th><td>%2$s</td><td>%3$s</td></tr>',
        h($label),
        $subitems($contactA->get($property), $format),
        $subitems($contactB->get($property), $format),
    );
}

$unlocked = ['keep', 'confirm'];
foreach ($fields as $field) {
    $unlocked[] = 'fields.' . $field;
}

$unlockLines = [];
foreach ($unlocked as $field) {
    $unlockLines['unlock_' . $field] = ['method' => 'unlockField', 'parameters' => [$field]];
}

$mergeForm = [
    'title_for_layout' => __d('crm', 'Merge Contacts'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => [null, ['id' => 'contacts-merge-form', 'idPrefix' => 'merge']],
            ],
        ] + $unlockLines + [
            'contact_a' => [
                'method' => 'hidden',
                'parameters' => ['contact_a', ['value' => $contactA->id]],
            ],
            'contact_b' => [
                'method' => 'hidden',
                'parameters' => ['contact_b', ['value' => $contactB->id]],
            ],
            'hint' => sprintf(
                '<p>%s</p>',
                __d(
                    'crm',
                    'Choose the contact to keep and the value of each field. All documents, invoices, ' .
                    'logs, emails, phones, addresses and accounts of the other contact will be moved to the ' .
                    'kept contact and the other contact will be deleted.',
                ),
            ),
            'table' => sprintf(
                '<table class="striped" id="contacts-merge-table"><thead><tr><th></th><th>%1$s</th><th>%2$s</th></tr></thead>' .
                '<tbody>%3$s</tbody></table>',
                __d('crm', 'First Contact'),
                __d('crm', 'Second Contact'),
                implode(PHP_EOL, $rows),
            ),
            'confirm' => sprintf(
                '<p><label><input type="checkbox" name="confirm" value="1" id="merge-confirm" />' .
                '<span>%1$s</span></label></p><p class="red-text" id="merge-confirm-error" style="display: none;">%2$s</p>',
                __d('crm', 'I confirm the merge. The other contact will be deleted.'),
                __d('crm', 'Please confirm the merge.'),
            ),
            'submit' => [
                'method' => 'button',
                'parameters' => [__d('crm', 'Merge'), [
                    'type' => 'submit',
                    'id' => 'contacts-merge-submit',
                ]],
            ],
            'back' => ' ' . $this->Html->link(__d('crm', 'Back'), [
                'action' => 'merge',
                '?' => ['kind' => $kind],
            ], ['class' => 'btn-flat']),
            'form_end' => [
                'method' => 'end',
                'parameters' => [],
            ],
        ],
    ],
];

echo $this->Lil->form($mergeForm, 'Crm.Contacts.merge');
?>
<script type="text/javascript">
    $(document).ready(function() {
        $("#contacts-merge-form").submit(function() {
            if (!$("#merge-confirm").is(":checked")) {
                $("#merge-confirm-error").show();

                return false;
            }
        });
        $("#merge-confirm").change(function() {
            $("#merge-confirm-error").hide();
        });
    });
</script>
