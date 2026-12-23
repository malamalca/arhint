<?php
declare(strict_types=1);

namespace Marketing\Lib;

use Cake\Core\Configure;
use Cake\Routing\Router;
use Cake\Utility\Security;
use Marketing\Lib\Sender\SendException;

/**
 * Signed public URLs of clicks and unsubscribes; the signature keeps others from guessing them.
 */
class Tracking
{
    /**
     * @param string ...$parts Signed values.
     * @return string
     */
    public static function signature(string ...$parts): string
    {
        return substr(hash_hmac('sha256', implode('|', $parts), Security::getSalt() . '/marketing'), 0, 20);
    }

    /**
     * @param string $signature Signature from a URL.
     * @param string ...$parts Signed values.
     * @return bool
     */
    public static function verify(string $signature, string ...$parts): bool
    {
        return hash_equals(self::signature(...$parts), $signature);
    }

    /**
     * @param string $messageId Message.
     * @param string $linkId Link.
     * @return string
     */
    public static function clickUrl(string $messageId, string $linkId): string
    {
        return self::baseUrl() . sprintf(
            '/marketing/t/c/%s/%s/%s',
            $messageId,
            $linkId,
            self::signature('c', $messageId, $linkId),
        );
    }

    /**
     * @param string $messageId Message.
     * @return string
     */
    public static function unsubscribeUrl(string $messageId): string
    {
        return self::baseUrl() . sprintf('/marketing/t/u/%s/%s', $messageId, self::signature('u', $messageId));
    }

    /**
     * @param string $providerId Provider.
     * @param string $token Secret of the provider.
     * @return string
     */
    public static function webhookUrl(string $providerId, string $token): string
    {
        return self::baseUrl() . sprintf('/marketing/hooks/%s/%s', $providerId, $token);
    }

    /**
     * Base URL of the application, also when the command runs from cron.
     *
     * @return string
     */
    public static function baseUrl(): string
    {
        $base = (string)Configure::read('Marketing.baseUrl');

        $base = rtrim($base !== '' ? $base : Router::url('/', true), '/');
        $parts = parse_url($base);
        if (
            !filter_var($base, FILTER_VALIDATE_URL) || empty($parts['host']) ||
            !in_array($parts['scheme'] ?? '', ['https', 'http'], true) ||
            isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new SendException('Set Marketing.baseUrl or App.fullBaseUrl to an absolute HTTP(S) URL.');
        }

        return $base;
    }
}
