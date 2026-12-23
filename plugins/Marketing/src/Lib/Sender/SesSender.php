<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

use Cake\Http\Client;
use Marketing\Lib\AwsSigV4;
use Throwable;

/**
 * Amazon SES API v2 (SendEmail with a raw MIME message, so List-Unsubscribe headers go along).
 */
class SesSender implements SenderInterface
{
    private Client $client;

    /**
     * @param array<string, string> $credentials region, access_key, secret_key, configuration_set.
     * @param \Cake\Http\Client|null $client HTTP client.
     */
    public function __construct(private array $credentials, ?Client $client = null)
    {
        $this->client = $client ?? new Client(['timeout' => 30]);
    }

    /**
     * @inheritDoc
     */
    public function send(OutgoingEmail $email): ?string
    {
        $region = $this->credentials['region'] ?? 'eu-central-1';
        $url = sprintf('https://email.%s.amazonaws.com/v2/email/outbound-emails', $region);
        // No FromEmailAddress: the sender with its name comes from the From header of the raw message.
        $payload = [
            'Destination' => ['ToAddresses' => [$email->toEmail]],
            'Content' => ['Raw' => ['Data' => base64_encode($email->toMime())]],
        ];
        if (!empty($this->credentials['configuration_set'])) {
            $payload['ConfigurationSetName'] = $this->credentials['configuration_set'];
        }
        if ($email->reference) {
            $payload['EmailTags'] = [['Name' => 'marketing_message', 'Value' => $email->reference]];
        }
        $body = (string)json_encode($payload);
        $headers = ['Content-Type' => 'application/json'];
        $headers += AwsSigV4::sign(
            'POST',
            $url,
            $headers,
            $body,
            $region,
            'ses',
            (string)($this->credentials['access_key'] ?? ''),
            (string)($this->credentials['secret_key'] ?? ''),
        );

        try {
            $response = $this->client->post($url, $body, ['headers' => $headers]);
        } catch (Throwable $e) {
            throw SendException::noResponse('SES', $e);
        }
        if (!$response->isSuccess()) {
            $error = SendException::fromHttp('SES', $response->getStatusCode(), $response->getStringBody());
            // A paused account or exhausted quota stops the provider, the message waits.
            if (preg_match('/SendingPaused|LimitExceeded|Throttling/i', $response->getStringBody())) {
                throw new SendException($error->getMessage(), temporary: true, stopProvider: true);
            }

            throw $error;
        }

        return (string)($response->getJson()['MessageId'] ?? '') ?: null;
    }
}
