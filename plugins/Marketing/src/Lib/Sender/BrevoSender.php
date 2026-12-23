<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

use Cake\Http\Client;
use Throwable;

/**
 * Brevo (Sendinblue) transactional API v3 (smtp/email).
 */
class BrevoSender implements SenderInterface
{
    private Client $client;

    /**
     * @param array<string, string> $credentials api_key.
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
        $payload = [
            'sender' => ['email' => $email->fromEmail] + ($email->fromName ? ['name' => $email->fromName] : []),
            'to' => [['email' => $email->toEmail] + ($email->toName ? ['name' => $email->toName] : [])],
            'subject' => $email->subject,
            'htmlContent' => $email->html,
            'textContent' => $email->text,
        ];
        if ($email->replyTo) {
            $payload['replyTo'] = ['email' => $email->replyTo];
        }
        $headers = $email->headers;
        if ($email->reference) {
            $headers['X-Marketing-Message'] = $email->reference;
        }
        if ($headers) {
            $payload['headers'] = $headers;
        }

        try {
            $response = $this->client->post('https://api.brevo.com/v3/smtp/email', (string)json_encode($payload), [
                'headers' => [
                    'api-key' => (string)($this->credentials['api_key'] ?? ''),
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
            ]);
        } catch (Throwable $e) {
            throw SendException::noResponse('Brevo', $e);
        }
        if (!$response->isSuccess()) {
            throw SendException::fromHttp('Brevo', $response->getStatusCode(), $response->getStringBody());
        }

        return trim((string)($response->getJson()['messageId'] ?? ''), '<>') ?: null;
    }
}
