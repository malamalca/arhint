<?php
declare(strict_types=1);

namespace Marketing\Model\Entity;

use Cake\Mailer\TransportFactory;
use Cake\ORM\Entity;
use Cake\Utility\Security;
use Marketing\Lib\SnsWebhook;

/**
 * A provider that sends the e-mails of campaigns, with its credentials and rate limits.
 *
 * The credentials are kept encrypted in `settings`; read them with credentials().
 *
 * @property string $id
 * @property string $owner_id
 * @property string $title
 * @property string $kind
 * @property string|null $settings
 * @property string|float $per_second
 * @property int|null $per_hour
 * @property int|null $per_day
 * @property string|null $webhook_token
 * @property bool $is_default
 * @property bool $active
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class MarketingProvider extends Entity
{
    public const CAKEPHP = 'cakephp';
    public const SMTP = 'smtp';
    public const SES = 'ses';
    public const MAILGUN = 'mailgun';
    public const SENDGRID = 'sendgrid';
    public const BREVO = 'brevo';

    /**
     * Credentials of each kind; secret ones are never shown again in the form.
     *
     * @var array<string, array<string, array{label: string, secret?: bool, default?: string}>>
     */
    public const FIELDS = [
        self::CAKEPHP => [
            'transport' => ['label' => 'Transport (EmailTransport config)', 'default' => 'default'],
        ],
        self::SMTP => [
            'host' => ['label' => 'Host'],
            'port' => ['label' => 'Port', 'default' => '587'],
            'username' => ['label' => 'Username'],
            'password' => ['label' => 'Password', 'secret' => true],
            'tls' => ['label' => 'STARTTLS (1/0)', 'default' => '1'],
        ],
        self::SES => [
            'region' => ['label' => 'Region', 'default' => 'eu-central-1'],
            'access_key' => ['label' => 'Access key ID'],
            'secret_key' => ['label' => 'Secret access key', 'secret' => true],
            'configuration_set' => ['label' => 'Configuration set (optional)'],
            'sns_topic_arn' => ['label' => 'SNS Topic ARN'],
        ],
        self::MAILGUN => [
            'domain' => ['label' => 'Sending domain'],
            'api_key' => ['label' => 'API key', 'secret' => true],
            'endpoint' => ['label' => 'API endpoint', 'default' => 'https://api.eu.mailgun.net'],
            'signing_key' => ['label' => 'Webhook signing key', 'secret' => true],
        ],
        self::SENDGRID => [
            'api_key' => ['label' => 'API key', 'secret' => true],
        ],
        self::BREVO => [
            'api_key' => ['label' => 'API key', 'secret' => true],
        ],
    ];

    /**
     * Suggested limits of each kind; check the quota of your own account.
     *
     * @var array<string, array{per_second: int|float, per_hour: int|null, per_day: int|null}>
     */
    public const LIMITS = [
        self::CAKEPHP => ['per_second' => 1, 'per_hour' => null, 'per_day' => 1000],
        self::SMTP => ['per_second' => 1, 'per_hour' => null, 'per_day' => 1000],
        // SES: production accounts start at 14 messages/s and 50,000/day (sandbox: 1/s, 200/day).
        self::SES => ['per_second' => 14, 'per_hour' => null, 'per_day' => 50000],
        self::MAILGUN => ['per_second' => 10, 'per_hour' => null, 'per_day' => null],
        self::SENDGRID => ['per_second' => 10, 'per_hour' => null, 'per_day' => null],
        self::BREVO => ['per_second' => 10, 'per_hour' => null, 'per_day' => 300],
    ];

    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
        'owner_id' => false,
        'settings' => false,
        'webhook_token' => false,
    ];

    /**
     * @var array<string>
     */
    protected array $_hidden = ['settings', 'webhook_token'];

    /**
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        return [
            self::CAKEPHP => __d('marketing', 'CakePHP e-mail (server configuration)'),
            self::SMTP => __d('marketing', 'SMTP server'),
            self::SES => __d('marketing', 'Amazon SES'),
            self::MAILGUN => __d('marketing', 'Mailgun'),
            self::SENDGRID => __d('marketing', 'SendGrid'),
            self::BREVO => __d('marketing', 'Brevo'),
        ];
    }

    /**
     * Decrypted credentials.
     *
     * @return array<string, string>
     */
    public function credentials(): array
    {
        if (empty($this->settings)) {
            return [];
        }
        $json = Security::decrypt((string)base64_decode((string)$this->settings), Security::getSalt());
        $data = $json ? json_decode($json, true) : null;

        return is_array($data) ? array_map('strval', $data) : [];
    }

    /**
     * Check the effective settings after merging blank password fields with stored secrets.
     *
     * @return string|null First invalid field label. Never include a credential value.
     */
    public function invalidCredential(): ?string
    {
        $data = $this->credentials();
        $required = match ($this->kind) {
            self::SES => ['region', 'access_key', 'secret_key'],
            self::MAILGUN => ['domain', 'api_key'],
            self::SENDGRID, self::BREVO => ['api_key'],
            self::SMTP => ['host', 'port', 'tls'],
            self::CAKEPHP => ['transport'],
            default => [],
        };
        foreach ($required as $field) {
            if (trim($data[$field] ?? '') === '') {
                return self::FIELDS[$this->kind][$field]['label'] ?? $field;
            }
        }
        if ($this->kind === self::SMTP) {
            $range = ['min_range' => 1, 'max_range' => 65535];
            if (!filter_var($data['port'], FILTER_VALIDATE_INT, ['options' => $range])) {
                return 'Port';
            }
            if (!in_array($data['tls'], ['0', '1'], true)) {
                return 'STARTTLS (1/0)';
            }
            if (($data['username'] ?? '') !== '' && ($data['password'] ?? '') === '') {
                return 'Password';
            }
            if (($data['password'] ?? '') !== '' && ($data['username'] ?? '') === '') {
                return 'Username';
            }
        }
        if ($this->kind === self::SES && !preg_match('/^[a-z0-9-]+$/D', $data['region'])) {
            return 'Region';
        }
        if (
            $this->kind === self::SES && ($data['sns_topic_arn'] ?? '') !== ''
            && SnsWebhook::topicRegion($data['sns_topic_arn']) !== $data['region']
        ) {
            return 'SNS Topic ARN';
        }
        if ($this->kind === self::MAILGUN) {
            if (!filter_var($data['domain'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                return 'Sending domain';
            }
            $endpoint = rtrim($data['endpoint'] ?? '', '/');
            if (!in_array($endpoint, ['', 'https://api.eu.mailgun.net', 'https://api.mailgun.net'], true)) {
                return 'API endpoint';
            }
        }
        if ($this->kind === self::CAKEPHP && !in_array($data['transport'], TransportFactory::configured(), true)) {
            return 'Transport (EmailTransport config)';
        }

        return null;
    }

    /**
     * Stores credentials encrypted.
     *
     * @param array<string, string> $credentials Credentials.
     * @return void
     */
    public function setCredentials(array $credentials): void
    {
        $json = (string)json_encode($credentials);
        $this->set('settings', base64_encode(Security::encrypt($json, Security::getSalt())));
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return (string)$this->title;
    }
}
