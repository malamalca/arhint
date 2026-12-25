<?php
use Cake\Core\Configure;
use Documents\Lib\SiReference;

$attachedHeader = false;
if (!empty($counter->header) && substr($counter->header, 0, 2) == '{"') {
    $attachedHeader = json_decode($counter->header, true);
}
$attachedFooter = false;
if (!empty($counter->footer) && substr($counter->footer, 0, 2) == '{"') {
    $attachedFooter = json_decode($counter->footer, true);
}

$counter_edit = [
    'title_for_layout' =>
        $counter->id ? __d('documents', 'Edit Counter') : __d('documents', 'Add Counter'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form" id="edit-counter">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => ['model' => $counter, ['type' => 'file', 'idPrefix' => 'counter']],
            ],
            'id' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'id'],
            ],
            'referer' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'referer'],
            ],
            'fs_basics_start' => '<fieldset>',
            'lg_basics' => sprintf('<legend>%s</legend>', __d('documents', 'Basics')),

            'kind' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'kind',
                    'options' => [
                        'type' => 'select',
                        'label' => __d('documents', 'Kind') . ':',
                        'options' => [
                            'Documents' => __d('documents', 'Documents'),
                            'Invoices' => __d('documents', 'Invoices'),
                            'TravelOrders' => __d('documents', 'Travel Orders'),
                        ],
                    ],
                ],
            ],
            'direction' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'direction',
                    'options' => [
                        'type' => 'select',
                        'label' => __d('documents', 'Direction') . ':',
                        'options' => [
                            'issued' => __d('documents', 'Issued'),
                            'received' => __d('documents', 'Received'),
                        ],
                    ],
                ],
            ],
            'docType' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'doc_type',
                    'options' => [
                        'type' => 'select',
                        'label' => __d('documents', 'Type') . ':',
                        'options' => Configure::read('Documents.documentTypes'),
                        'empty' => '-- ' . __d('documents', 'unspecified') . ' --',
                    ],
                ],
            ],

            'title' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'title',
                    'options' => [
                        'label' => __d('documents', 'Title') . ':',
                    ],
                ],
            ],
            'expected_counter' => [
                'method' => 'hidden',
                'parameters' => ['expected_counter', ['value' => $counter->counter]],
            ],
            'counter' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'counter',
                    'options' => [
                        'label' => __d('documents', 'Counter Status') . ':',
                    ],
                ],
            ],
            'active' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'active',
                    'options' => [
                        'type' => 'checkbox',
                        'label' => __d('documents', 'This counter is active'),
                    ],
                ],
            ],
            'ai_processing' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'ai_processing',
                    'options' => [
                        'type' => 'checkbox',
                        'label' => __d('documents', 'AI processes documents of this counter'),
                    ],
                ],
            ],
            'ai_processing_hint' => sprintf(
                '<div class="helper-text">%s</div>',
                __d(
                    'documents',
                    'Applies to documents (not invoices). Documents and their attachments are analysed by AI '
                    . 'only when this is checked.',
                ),
            ),
            'fs_basics_end' => '</fieldset>',

            'fs_templates_start' => '<fieldset>',
            'lg_templates' => sprintf('<legend>%s</legend>', __d('documents', 'Templates')),
            'mask' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'mask',
                    'options' => [
                        'label' => __d('documents', 'Document no. Template') . ':',
                        'default' => '[[no]]',
                    ],
                ],
            ],
            'mask_hint' => sprintf('<div class="helper-text">%s</div>', __d('documents', 'Use [[no]], [[no.2]], [[year]] templates.')),
            'template_descript' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'template_descript',
                    'options' => [
                        'type' => 'textarea',
                        'label' => __d('documents', 'Document description Template') . ':',
                    ],
                ],
            ],
            'fs_templates_end' => '</fieldset>',

            'fs_pmt_start' => '<fieldset id="payment-templates">',
            'lg_pmt' => sprintf('<legend>%s</legend>', __d('documents', 'Payment Templates')),
            'pmt_days' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'pmt_days',
                    'options' => [
                        'label' => __d('documents', 'Days To Pay') . ':',
                        'default' => '8',
                    ],
                ],
            ],
            'pmt_mod' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'pmt_mod',
                    'options' => [
                        'type' => 'text',
                        'size' => 2,
                        'label' => __d('documents', 'Reference Model') . ':',
                        'default' => SiReference::MODEL_DEFAULT,
                    ],
                ],
            ],
            'pmt_mod_hint' => sprintf(
                '<div class="helper-text">%s</div>',
                __d(
                    'documents',
                    'Model of the generated reference: 12 (with check digit), 00, '
                    . 'or RF for a creditor reference by ISO 11649.',
                ),
            ),
            'pmt_ref' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'pmt_ref',
                    'options' => [
                        'label' => __d('documents', 'Reference Template') . ':',
                    ],
                ],
            ],
            'pmt_ref_hint' => sprintf(
                '<div class="helper-text">%s</div>',
                __d(
                    'documents',
                    'Use [[no]], [[year]], [[month]] templates. '
                    . 'Leave empty to use the year of issue and the document no.',
                ),
            ),
            'fs_pmt_end' => '</fieldset>',

            'fs_tax_start' => '<fieldset id="tax-confirmation">',
            'lg_tax' => sprintf('<legend>%s</legend>', __d('documents', 'Tax Confirmation')),
            'tax_confirmation' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'tax_confirmation',
                    'options' => [
                        'type' => 'checkbox',
                        'label' => __d('documents', 'Confirm issued invoices with tax authority (FURS)'),
                    ],
                ],
            ],
            'tax_premise_id' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'tax_premise_id',
                    'options' => [
                        'type' => 'select',
                        'label' => __d('documents', 'Business Premise') . ':',
                        'options' => $taxPremises ?? [],
                        'empty' => '-- ' . __d('documents', 'none') . ' --',
                    ],
                ],
            ],
            'device_no' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'device_no',
                    'options' => [
                        'type' => 'text',
                        'label' => __d('documents', 'Electronic Device No') . ':',
                    ],
                ],
            ],
            'fs_tax_end' => '</fieldset>',

            'fs_layout_start' => '<fieldset>',
            'lg_layout' => sprintf('<legend>%s</legend>', __d('documents', 'Default Layouts')),
            'tpl_header_id' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'tpl_header_id',
                    'options' => [
                        'type' => 'select',
                        'label' => __d('documents', 'Header') . ':',
                        'options' => $templates['header'] ?? [],
                        'empty' => '-- ' . __d('documents', 'none') . ' --',
                    ],
                ],
            ],
            'tpl_body_id' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'tpl_body_id',
                    'options' => [
                        'type' => 'select',
                        'label' => __d('documents', 'Body') . ':',
                        'options' => $templates['body'] ?? [],
                        'empty' => '-- ' . __d('documents', 'default') . ' --',
                    ],
                ],
            ],
            'tpl_footer_id' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'tpl_footer_id',
                    'options' => [
                        'type' => 'select',
                        'label' => __d('documents', 'Footer') . ':',
                        'options' => $templates['footer'] ?? [],
                        'empty' => '-- ' . __d('documents', 'none') . ' --',
                    ],
                ],
            ],
            'fs_layout_end' => '</fieldset>',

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

echo $this->Lil->form($counter_edit, 'Documents.DocumentsCounters.edit');
?>

<script type="text/javascript">
    $(document).ready(function() {
        function toggleInvoiceFieldsets() {
            var isInvoices = $("#counter-kind").val() == "Invoices";
            isInvoices ? $("#payment-templates").show() : $("#payment-templates").hide();
            isInvoices && $("#counter-direction").val() == "issued" ? $("#tax-confirmation").show() : $("#tax-confirmation").hide();
        }

        toggleInvoiceFieldsets();
        $("#counter-kind, #counter-direction").change(toggleInvoiceFieldsets);
    });
</script>
