<?php
/**
 * Import of subscribers from CSV or from Crm.
 *
 * @var \App\View\AppView $this
 */

$control = fn(string $field, array $options) => ['method' => 'control', 'parameters' => [$field, $options]];

echo $this->Lil->form([
    'title_for_layout' => __d('marketing', 'Import Subscribers'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => ['method' => 'create', 'parameters' => [null, ['type' => 'file']]],
            'source' => $control('source', [
                'type' => 'radio',
                'label' => __d('marketing', 'Source') . ':',
                'options' => [
                    'csv' => __d('marketing', 'CSV file or text'),
                    'crm' => __d('marketing', 'Primary e-mails of Crm contacts'),
                ],
                'default' => 'csv',
            ]),
            'fs_csv_start' => '<fieldset id="import-csv">',
            'lg_csv' => sprintf('<legend>%s</legend>', __d('marketing', 'CSV')),
            'help' => sprintf(
                '<p><small>%s</small></p>',
                __d('marketing', 'One subscriber per line: e-mail; name; tags (separated by ";", "," or a tab). '
                    . 'Existing subscribers get the new tags; their status does not change.'),
            ),
            'file' => $control('file', ['type' => 'file', 'label' => __d('marketing', 'File') . ':']),
            'csv' => $control('csv', [
                'type' => 'textarea',
                'label' => __d('marketing', 'or paste the lines') . ':',
                'placeholder' => 'janez@example.com;Janez Novak;newsletter',
            ]),
            'fs_csv_end' => '</fieldset>',
            'fs_crm_start' => '<fieldset id="import-crm">',
            'lg_crm' => sprintf('<legend>%s</legend>', __d('marketing', 'Crm')),
            'kind' => $control('kind', [
                'type' => 'select',
                'label' => __d('marketing', 'Contacts') . ':',
                'options' => [
                    '' => __d('marketing', 'All'),
                    'T' => __d('marketing', 'Persons'),
                    'C' => __d('marketing', 'Companies'),
                ],
            ]),
            'fs_crm_end' => '</fieldset>',
            'tags' => $control('tags', [
                'type' => 'text',
                'label' => __d('marketing', 'Add tags to all imported (separated by commas)') . ':',
            ]),
            'consent' => '<p><small>' . __d('marketing', 'Enter both consent fields only if documented. Imports apply them to new subscribers only.') . '</small></p>',
            'consent_source' => $control('consent_source', [
                'type' => 'text', 'label' => __d('marketing', 'Consent source'),
            ]),
            'consent_at' => $control('consent_at', [
                'type' => 'datetime', 'label' => __d('marketing', 'Consent date and time'),
            ]),
            'submit' => ['method' => 'submit', 'parameters' => [__d('marketing', 'Import')]],
            'form_end' => ['method' => 'end'],
        ],
    ],
], 'Marketing.Subscribers.import');
?>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const toggle = function () {
            const crm = document.querySelector('input[name="source"]:checked')?.value === 'crm';
            document.getElementById('import-csv').style.display = crm ? 'none' : '';
            document.getElementById('import-crm').style.display = crm ? '' : 'none';
        };
        document.querySelectorAll('input[name="source"]').forEach((el) => el.addEventListener('change', toggle));
        toggle();
    });
</script>
