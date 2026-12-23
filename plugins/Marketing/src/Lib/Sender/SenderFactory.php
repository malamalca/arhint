<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

use Cake\Core\Configure;
use InvalidArgumentException;
use Marketing\Model\Entity\MarketingProvider;

/**
 * The sender and the rate limits of a provider; without a provider CakePHP e-mail (EmailTransport "default").
 */
class SenderFactory
{
    /**
     * Senders made by tests instead of the real ones, by provider id ('' for CakePHP e-mail).
     *
     * @var array<string, \Marketing\Lib\Sender\SenderInterface>
     */
    public static array $overrides = [];

    /**
     * @param \Marketing\Model\Entity\MarketingProvider|null $provider Provider.
     * @return \Marketing\Lib\Sender\SenderInterface
     */
    public static function create(?MarketingProvider $provider): SenderInterface
    {
        $key = $provider->id ?? '';
        if (isset(self::$overrides[$key])) {
            return self::$overrides[$key];
        }
        if ($provider === null) {
            return CakeSender::configured();
        }
        $invalid = $provider->invalidCredential();
        if ($invalid !== null) {
            throw new SendException(
                __d('marketing', 'Check the provider setting {0}.', __d('marketing', $invalid)),
                stopProvider: true,
            );
        }
        $credentials = $provider->credentials();

        return match ($provider->kind) {
            MarketingProvider::CAKEPHP => CakeSender::configured($credentials['transport'] ?? '' ?: 'default'),
            MarketingProvider::SMTP => CakeSender::smtp($credentials),
            MarketingProvider::SES => new SesSender($credentials),
            MarketingProvider::MAILGUN => new MailgunSender($credentials),
            MarketingProvider::SENDGRID => new SendGridSender($credentials),
            MarketingProvider::BREVO => new BrevoSender($credentials),
            default => throw new InvalidArgumentException('Unknown provider kind ' . $provider->kind),
        };
    }

    /**
     * Rate limits: messages per second, per hour and per day (null: no limit).
     *
     * @param \Marketing\Model\Entity\MarketingProvider|null $provider Provider.
     * @return array{perSecond: float, perHour: int|null, perDay: int|null}
     */
    public static function limits(?MarketingProvider $provider): array
    {
        if ($provider === null) {
            $default = (array)Configure::read('Marketing.default');

            return [
                'perSecond' => max(0.01, (float)($default['perSecond'] ?? 1)),
                'perHour' => isset($default['perHour']) ? (int)$default['perHour'] : null,
                'perDay' => isset($default['perDay']) ? (int)$default['perDay'] : null,
            ];
        }

        return [
            'perSecond' => max(0.01, (float)$provider->per_second),
            'perHour' => $provider->per_hour !== null ? (int)$provider->per_hour : null,
            'perDay' => $provider->per_day !== null ? (int)$provider->per_day : null,
        ];
    }
}
