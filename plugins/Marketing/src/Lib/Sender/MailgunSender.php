<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

use Cake\Http\Client;
use Cake\Http\Client\FormData;
use Throwable;

/**
 * Mailgun API (messages.mime).
 */
class MailgunSender implements SenderInterface
{
    private Client $client;

    /**
     * @param array<string, string> $credentials domain, api_key, endpoint.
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
        $endpoint = rtrim($this->credentials['endpoint'] ?? '' ?: 'https://api.eu.mailgun.net', '/');
        $url = sprintf('%s/v3/%s/messages.mime', $endpoint, rawurlencode((string)($this->credentials['domain'] ?? '')));

        $form = new FormData();
        $form->add('to', $email->toEmail);
        if ($email->reference) {
            $form->add('v:marketing_message', $email->reference);
        }
        // Clicks are tracked by the plugin itself.
        $form->add('o:tracking-clicks', 'no');
        $part = $form->newPart('message', $email->toMime());
        $part->filename('message.mime');
        $part->type('message/rfc822');
        $form->add($part);

        try {
            $response = $this->client->post($url, (string)$form, [
                'type' => $form->contentType(),
                'headers' => ['Content-Type' => $form->contentType()],
                'auth' => ['username' => 'api', 'password' => (string)($this->credentials['api_key'] ?? '')],
            ]);
        } catch (Throwable $e) {
            throw SendException::noResponse('Mailgun', $e);
        }
        if (!$response->isSuccess()) {
            throw SendException::fromHttp('Mailgun', $response->getStatusCode(), $response->getStringBody());
        }

        return trim((string)($response->getJson()['id'] ?? ''), '<>') ?: null;
    }
}
