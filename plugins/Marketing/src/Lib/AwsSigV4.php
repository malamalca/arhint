<?php
declare(strict_types=1);

namespace Marketing\Lib;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Signature Version 4 of AWS requests (used for the Amazon SES API v2).
 */
class AwsSigV4
{
    /**
     * Headers to add to the request: Authorization and X-Amz-Date.
     *
     * @param string $method HTTP method.
     * @param string $url Full URL with the query.
     * @param array<string, string> $headers Headers to sign (Host is added from the URL).
     * @param string $body Request body.
     * @param string $region Region, e.g. eu-central-1.
     * @param string $service Service, e.g. ses.
     * @param string $accessKey Access key ID.
     * @param string $secretKey Secret access key.
     * @param \DateTimeImmutable|null $now Time of the request.
     * @return array<string, string>
     */
    public static function sign(
        string $method,
        string $url,
        array $headers,
        string $body,
        string $region,
        string $service,
        string $accessKey,
        string $secretKey,
        ?DateTimeImmutable $now = null,
    ): array {
        $now = ($now ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $date = $now->format('Ymd');

        $parts = parse_url($url) ?: [];
        $host = (string)($parts['host'] ?? '');
        $path = (string)($parts['path'] ?? '/');

        $signed = ['host' => $host, 'x-amz-date' => $amzDate];
        foreach ($headers as $name => $value) {
            $signed[strtolower($name)] = trim((string)preg_replace('/\s+/', ' ', $value));
        }
        ksort($signed);

        $canonicalHeaders = '';
        foreach ($signed as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $signedHeaders = implode(';', array_keys($signed));

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            self::canonicalPath($path),
            self::canonicalQuery((string)($parts['query'] ?? '')),
            $canonicalHeaders,
            $signedHeaders,
            hash('sha256', $body),
        ]);

        $scope = sprintf('%s/%s/%s/aws4_request', $date, $region, $service);
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $key = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $key = hash_hmac('sha256', $region, $key, true);
        $key = hash_hmac('sha256', $service, $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);
        $signature = hash_hmac('sha256', $stringToSign, $key);

        return [
            'X-Amz-Date' => $amzDate,
            'Authorization' => sprintf(
                'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
                $accessKey,
                $scope,
                $signedHeaders,
                $signature,
            ),
        ];
    }

    /**
     * @param string $path Path.
     * @return string
     */
    private static function canonicalPath(string $path): string
    {
        $segments = array_map(fn($s) => rawurlencode(rawurldecode($s)), explode('/', $path));

        return implode('/', $segments) ?: '/';
    }

    /**
     * @param string $query Query string.
     * @return string
     */
    private static function canonicalQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }
        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[] = [rawurlencode(rawurldecode($name)), rawurlencode(rawurldecode($value))];
        }
        usort($pairs, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return implode('&', array_map(fn($p) => $p[0] . '=' . $p[1], $pairs));
    }
}
