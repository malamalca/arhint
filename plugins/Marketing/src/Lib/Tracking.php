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
    public const TEST_MESSAGE = 'test';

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
     * A test has no message or link records. Sign the destination itself so edits to a draft
     * cannot change the destination of a test that has already been sent.
     *
     * @param string $url Original link.
     * @return string
     */
    public static function testClickUrl(string $url): string
    {
        $target = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');

        return self::clickUrl(self::TEST_MESSAGE, $target);
    }

    /**
     * @param string $target Signed test destination, after signature verification.
     * @return string|null
     */
    public static function testDestination(string $target): ?string
    {
        $url = base64_decode(strtr($target, '-_', '+/'), true);

        return $url !== false && preg_match('#^https?://[^\x00-\x1f\x7f]+$#iD', $url) ? $url : null;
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
