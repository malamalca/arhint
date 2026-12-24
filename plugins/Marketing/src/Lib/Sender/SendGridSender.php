<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

use Cake\Http\Client;
use Throwable;

/**
 * SendGrid API v3 (mail/send).
 */
class SendGridSender implements SenderInterface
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
        $to = ['email' => $email->toEmail] + ($email->toName ? ['name' => $email->toName] : []);
        $personalization = ['to' => [$to]];
        if ($email->reference) {
            $personalization['custom_args'] = ['marketing_message' => $email->reference];
        }
        $payload = [
            'personalizations' => [$personalization],
            'from' => ['email' => $email->fromEmail] + ($email->fromName ? ['name' => $email->fromName] : []),
            'subject' => $email->subject,
            'content' => [
                ['type' => 'text/plain', 'value' => $email->text],
                ['type' => 'text/html', 'value' => $email->html],
            ],
            'tracking_settings' => ['click_tracking' => ['enable' => false, 'enable_text' => false]],
        ];
        if ($email->replyTo) {
            $payload['reply_to'] = ['email' => $email->replyTo];
        }
        if ($email->headers) {
            $payload['headers'] = $email->headers;
        }
        foreach ($email->attachments as $name => $file) {
            $inline = isset($file['contentId']);
            $payload['attachments'][] = [
                'filename' => $name,
                'type' => $file['mimetype'],
                'content' => base64_encode($file['data']),
                'disposition' => $inline ? 'inline' : 'attachment',
            ] + ($inline ? ['content_id' => $file['contentId']] : []);
        }

        try {
            $response = $this->client->post('https://api.sendgrid.com/v3/mail/send', (string)json_encode($payload), [
                'headers' => [
                    'Authorization' => 'Bearer ' . ($this->credentials['api_key'] ?? ''),
                    'Content-Type' => 'application/json',
                ],
            ]);
        } catch (Throwable $e) {
            throw SendException::noResponse('SendGrid', $e);
        }
        if (!$response->isSuccess()) {
            throw SendException::fromHttp('SendGrid', $response->getStatusCode(), $response->getStringBody());
        }

        return $response->getHeaderLine('X-Message-Id') ?: null;
    }
}
