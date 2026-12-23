<?php
declare(strict_types=1);

namespace Marketing\Lib;

use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Cake\Http\Client;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\ServiceUnavailableException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Accept only signed SNS HTTPS deliveries for the provider's configured topic.
 */
final class SnsWebhook
{
    /**
     * @param \Cake\Http\Client $client HTTP client for SNS certificates and confirmations.
     */
    public function __construct(private Client $client)
    {
    }

    /**
     * @param string $arn ARN of a standard SNS topic.
     * @return string|null
     */
    public static function topicRegion(string $arn): ?string
    {
        $pattern = '/^arn:aws(?:-us-gov|-cn)?:sns:([a-z0-9-]+):[0-9]{12}:[a-zA-Z0-9_-]{1,256}$/D';

        return preg_match($pattern, $arn, $matches) ? $matches[1] : null;
    }

    /**
     * @param string $body Raw SNS envelope.
     * @param string $topicArn Expected topic from the provider settings.
     * @return string|null Verified SES payload, or null after confirming a subscription.
     */
    public function receive(string $body, string $topicArn): ?string
    {
        try {
            $message = Message::fromJsonString($body);
        } catch (InvalidArgumentException | RuntimeException) {
            throw new ForbiddenException();
        }

        $region = self::topicRegion($topicArn);
        if (
            $region === null || $message['TopicArn'] !== $topicArn
            || !in_array($message['Type'], ['Notification', 'SubscriptionConfirmation'], true)
        ) {
            throw new ForbiddenException();
        }

        foreach (['Message', 'Signature', 'SignatureVersion', 'SigningCertURL'] as $field) {
            if (!is_string($message[$field])) {
                throw new ForbiddenException();
            }
        }

        $endpoint = "https://sns.$region.amazonaws.com" . (str_starts_with($topicArn, 'arn:aws-cn:') ? '.cn' : '');
        $pattern = '#^' . preg_quote($endpoint, '#') . '/SimpleNotificationService-[a-zA-Z0-9_-]+\.pem$#D';
        if (!preg_match($pattern, $message['SigningCertURL']) || !base64_decode($message['Signature'], true)) {
            throw new ForbiddenException();
        }
        $validator = new MessageValidator($this->fetch(...));
        if (!$validator->isValid($message)) {
            throw new ForbiddenException();
        }
        if ($message['Type'] === 'SubscriptionConfirmation') {
            if (!is_string($message['SubscribeURL']) || !str_starts_with($message['SubscribeURL'], $endpoint . '/?')) {
                throw new ForbiddenException();
            }
            $this->fetch($message['SubscribeURL']);

            return null;
        }

        return $message['Message'];
    }

    /**
     * Return a retryable failure without exposing the subscription token in exception logs.
     *
     * @param string $url Validated SNS URL.
     * @return string
     */
    private function fetch(string $url): string
    {
        try {
            $response = $this->client->get($url, [], ['redirect' => false, 'timeout' => 5]);
        } catch (Throwable) {
            throw new ServiceUnavailableException('SNS request failed.');
        }
        if (!$response->isSuccess()) {
            throw new ServiceUnavailableException('SNS request failed.');
        }

        return $response->getStringBody();
    }
}
