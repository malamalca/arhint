<?php
/**
 * Add or edit a provider; the credential fields follow the kind.
 *
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingProvider $provider
 * @var array<string, string> $credentials
 */

use Marketing\Lib\Tracking;
use Marketing\Model\Entity\MarketingProvider;

$control = fn(string $field, array $options) => ['method' => 'control', 'parameters' => [$field, $options]];

$lines = [
    'form_start' => ['method' => 'create', 'parameters' => [$provider]],
    'title' => $control('title', ['type' => 'text', 'label' => __d('marketing', 'Title') . ':']),
    'kind' => $control('kind', [
        'type' => 'select',
        'options' => MarketingProvider::kinds(),
        'label' => __d('marketing', 'Kind') . ':',
        'id' => 'provider-kind',
    ]),
];

foreach (MarketingProvider::FIELDS as $kind => $fields) {
    $lines['fs_' . $kind . '_start'] = sprintf('<fieldset class="provider-fields" data-kind="%s">', h($kind));
    $lines['lg_' . $kind] = sprintf('<legend>%s</legend>', h(MarketingProvider::kinds()[$kind]));
    foreach ($fields as $name => $field) {
        $secret = !empty($field['secret']);
        $value = $provider->kind === $kind ? ($credentials[$name] ?? null) : null;
        $lines[$kind . '_' . $name] = $control('credentials.' . $kind . '.' . $name, [
            'type' => $secret ? 'password' : 'text',
            'label' => __d('marketing', $field['label']) . ':',
            'id' => 'credentials-' . $kind . '-' . $name,
            'value' => $secret ? '' : ($value ?? ($field['default'] ?? '')),
            'placeholder' => $secret && !empty($value) ? __d('marketing', '(stored; empty keeps it)') : '',
            'autocomplete' => $secret ? 'new-password' : 'off',
        ]);
    }
    if ($kind === MarketingProvider::SES) {
        $lines['ses_topic_help'] = sprintf('<p><small>%s</small></p>', __d(
            'marketing',
            'For bounce and complaint notifications, enter the topic ARN from the same region as SES and disable '
                . 'raw message delivery in SNS. Leave blank to disable SES notifications.',
        ));
    }
    $lines['fs_' . $kind . '_end'] = '</fieldset>';
}

$lines += [
    'fs_limits_start' => '<fieldset>',
    'lg_limits' => sprintf('<legend>%s</legend>', __d('marketing', 'Rate limits')),
    'limits_help' => sprintf('<p><small>%s</small></p>', __d(
        'marketing',
        'Enter the quota of your account: Amazon SES shows the maximum send rate and the daily quota in the '
            . 'console (a new account in the sandbox sends 1 message/s, 200 per day); Google Workspace allows '
            . 'about 2,000 messages per day per user. Empty: no limit.',
    )),
    'per_second' => $control('per_second', [
        'type' => 'number', 'step' => '0.01', 'min' => '0.01',
        'label' => __d('marketing', 'Messages per second') . ':',
    ]),
    'per_hour' => $control('per_hour', [
        'type' => 'number', 'step' => '1', 'min' => '1', 'label' => __d('marketing', 'Messages per hour') . ':',
    ]),
    'per_day' => $control('per_day', [
        'type' => 'number', 'step' => '1', 'min' => '1', 'label' => __d('marketing', 'Messages per day') . ':',
    ]),
    'fs_limits_end' => '</fieldset>',
    'is_default' => $control('is_default', [
        'type' => 'checkbox', 'label' => __d('marketing', 'Default provider of campaigns'),
    ]),
    'active' => $control('active', ['type' => 'checkbox', 'label' => __d('marketing', 'Active')]),
];

if (!$provider->isNew() && $provider->webhook_token) {
    $lines['webhook'] = sprintf(
        '<p>%s:<br><code>%s</code><br><small>%s</small></p>',
        __d('marketing', 'URL for bounce and complaint notifications'),
        h(Tracking::webhookUrl($provider->id, $provider->webhook_token)),
        __d('marketing', 'SES: an SNS topic (HTTPS subscription) for Bounce and Complaint notifications. Mailgun: '
            . 'webhooks Permanent failure, Spam complaints, Unsubscribes. SendGrid: Event Webhook with Bounced, '
            . 'Dropped, Spam Reports, Unsubscribes. Brevo: transactional webhook with Hard bounce, Spam, '
            . 'Unsubscribed.'),
    );
}

$lines += [
    'submit' => ['method' => 'submit', 'parameters' => [__d('marketing', 'Save')]],
    'form_end' => ['method' => 'end'],
];

echo $this->Lil->form([
    'title_for_layout' => $provider->isNew()
        ? __d('marketing', 'Add Provider')
        : __d('marketing', 'Edit Provider'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => $lines,
    ],
], 'Marketing.Providers.edit');
?>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const select = document.getElementById('provider-kind');
        const toggle = function () {
            document.querySelectorAll('fieldset.provider-fields').forEach(function (fs) {
                const on = fs.dataset.kind === select.value;
                fs.style.display = on ? '' : 'none';
            });
        };
        select.addEventListener('change', toggle);
        toggle();
    });
</script>
