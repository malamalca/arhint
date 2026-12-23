<?php
declare(strict_types=1);

namespace Marketing\Lib;

use Cake\Http\Client;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use Marketing\Model\Entity\MarketingMessage;
use Marketing\Model\Entity\MarketingProvider;
use Marketing\Model\Entity\MarketingSubscriber;
use Throwable;

/**
 * Bounce, complaint and unsubscribe notifications of providers (webhooks).
 *
 * Only permanent bounces and complaints change a subscriber: a bounced or complaining address gets no more
 * campaigns. Each kind has its own format:
 * - SES: Amazon SNS (SubscriptionConfirmation, Notification of Bounce/Complaint, also from event publishing)
 * - Mailgun: webhook with event-data (failed + permanent, complained, unsubscribed), signed with the signing key
 * - SendGrid: Event Webhook, a list of events (bounce, dropped, spamreport, unsubscribe)
 * - Brevo: transactional webhook (hard_bounce, spam, unsubscribed, invalid_email, blocked)
 */
class Feedback
{
    use LocatorAwareTrait;

    /**
     * @param \Marketing\Model\Entity\MarketingProvider $provider Provider whose URL was called.
     * @param \Cake\Http\Client|null $client HTTP client for the SNS subscription confirmation.
     */
    public function __construct(private MarketingProvider $provider, private ?Client $client = null)
    {
    }

    /**
     * Applies a notification; returns the number of addresses changed.
     *
     * @param string $body Raw request body.
     * @return int
     */
    public function handle(string $body): int
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return 0;
        }

        $events = match ($this->provider->kind) {
            MarketingProvider::SES => $this->ses($data),
            MarketingProvider::MAILGUN => $this->mailgun($data),
            MarketingProvider::SENDGRID => $this->sendgrid($data),
            MarketingProvider::BREVO => $this->brevo($data),
            default => [],
        };

        $changed = 0;
        foreach ($events as $event) {
            $changed += $this->apply($event['type'], $event['email'], $event['reference'] ?? null, $event['reason']);
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $data SNS message.
     * @return array<array{type: string, email: string, reference?: string|null, reason: string}>
     */
    private function ses(array $data): array
    {
        $type = (string)($data['Type'] ?? '');
        if ($type === 'SubscriptionConfirmation') {
            $this->confirmSns((string)($data['SubscribeURL'] ?? ''));

            return [];
        }
        // Raw message delivery sends the SES notification without the SNS envelope.
        $message = $type === 'Notification' ? json_decode((string)($data['Message'] ?? ''), true) : $data;
        if (!is_array($message)) {
            return [];
        }

        $kind = (string)($message['notificationType'] ?? $message['eventType'] ?? '');
        $reference = null;
        foreach ((array)($message['mail']['tags']['marketing_message'] ?? []) as $tag) {
            $reference = (string)$tag;
        }

        $events = [];
        if ($kind === 'Bounce' && ($message['bounce']['bounceType'] ?? '') === 'Permanent') {
            foreach ((array)($message['bounce']['bouncedRecipients'] ?? []) as $recipient) {
                $events[] = [
                    'type' => MarketingSubscriber::BOUNCED,
                    'email' => (string)($recipient['emailAddress'] ?? ''),
                    'reference' => $reference,
                    'reason' => trim('SES bounce '
                        . ($recipient['diagnosticCode'] ?? $message['bounce']['bounceSubType'] ?? '')),
                ];
            }
        }
        if ($kind === 'Complaint') {
            foreach ((array)($message['complaint']['complainedRecipients'] ?? []) as $recipient) {
                $events[] = [
                    'type' => MarketingSubscriber::COMPLAINED,
                    'email' => (string)($recipient['emailAddress'] ?? ''),
                    'reference' => $reference,
                    'reason' => 'SES complaint',
                ];
            }
        }

        return $events;
    }

    /**
     * Confirms the SNS subscription; only a URL of Amazon SNS is called.
     *
     * @param string $url SubscribeURL.
     * @return void
     */
    private function confirmSns(string $url): void
    {
        $host = (string)parse_url($url, PHP_URL_HOST);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host)) {
            Log::warning('Marketing: SNS confirmation with an unexpected URL was ignored.');

            return;
        }
        try {
            ($this->client ?? new Client(['timeout' => 15]))->get($url);
        } catch (Throwable $e) {
            Log::error('Marketing: SNS confirmation failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $data Mailgun webhook.
     * @return array<array{type: string, email: string, reference?: string|null, reason: string}>
     */
    private function mailgun(array $data): array
    {
        $key = $this->provider->credentials()['signing_key'] ?? '';
        if ($key !== '') {
            $signature = (array)($data['signature'] ?? []);
            $expected = hash_hmac(
                'sha256',
                (string)($signature['timestamp'] ?? '') . (string)($signature['token'] ?? ''),
                $key,
            );
            if (!hash_equals($expected, (string)($signature['signature'] ?? ''))) {
                Log::warning('Marketing: Mailgun webhook with a wrong signature was ignored.');

                return [];
            }
        }

        $event = (array)($data['event-data'] ?? []);
        $email = (string)($event['recipient'] ?? '');
        $reference = isset($event['user-variables']['marketing_message'])
            ? (string)$event['user-variables']['marketing_message']
            : null;

        $type = match (true) {
            ($event['event'] ?? '') === 'failed' && ($event['severity'] ?? '') === 'permanent'
                => MarketingSubscriber::BOUNCED,
            ($event['event'] ?? '') === 'complained' => MarketingSubscriber::COMPLAINED,
            ($event['event'] ?? '') === 'unsubscribed' => MarketingSubscriber::UNSUBSCRIBED,
            default => null,
        };
        if ($type === null || $email === '') {
            return [];
        }

        return [[
            'type' => $type,
            'email' => $email,
            'reference' => $reference,
            'reason' => trim('Mailgun ' . ($event['event'] ?? '') . ' '
                . ($event['delivery-status']['description'] ?? '')),
        ]];
    }

    /**
     * @param array<mixed> $data SendGrid events.
     * @return array<array{type: string, email: string, reference?: string|null, reason: string}>
     */
    private function sendgrid(array $data): array
    {
        $events = [];
        foreach (array_is_list($data) ? $data : [$data] as $event) {
            if (!is_array($event)) {
                continue;
            }
            $name = (string)($event['event'] ?? '');
            $type = match (true) {
                $name === 'bounce' && ($event['type'] ?? 'bounce') === 'bounce' => MarketingSubscriber::BOUNCED,
                $name === 'dropped' && stripos((string)($event['reason'] ?? ''), 'bounce') !== false
                    => MarketingSubscriber::BOUNCED,
                $name === 'spamreport' => MarketingSubscriber::COMPLAINED,
                in_array($name, ['unsubscribe', 'group_unsubscribe'], true) => MarketingSubscriber::UNSUBSCRIBED,
                default => null,
            };
            if ($type === null || empty($event['email'])) {
                continue;
            }
            $events[] = [
                'type' => $type,
                'email' => (string)$event['email'],
                'reference' => isset($event['marketing_message']) ? (string)$event['marketing_message'] : null,
                'reason' => trim('SendGrid ' . $name . ' ' . ($event['reason'] ?? '')),
            ];
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $data Brevo event.
     * @return array<array{type: string, email: string, reference?: string|null, reason: string}>
     */
    private function brevo(array $data): array
    {
        $name = (string)($data['event'] ?? '');
        $type = match ($name) {
            'hard_bounce', 'invalid_email', 'blocked' => MarketingSubscriber::BOUNCED,
            'spam', 'complaint' => MarketingSubscriber::COMPLAINED,
            'unsubscribed' => MarketingSubscriber::UNSUBSCRIBED,
            default => null,
        };
        if ($type === null || empty($data['email'])) {
            return [];
        }
        $headers = (array)($data['headers'] ?? []);

        return [[
            'type' => $type,
            'email' => (string)$data['email'],
            'reference' => isset($headers['X-Marketing-Message']) ? (string)$headers['X-Marketing-Message'] : null,
            'reason' => trim('Brevo ' . $name . ' ' . ($data['reason'] ?? '')),
        ]];
    }

    /**
     * Marks the subscriber (of the provider's owner) and the message.
     *
     * @param string $type Subscriber status.
     * @param string $email Address.
     * @param string|null $reference Message id from the notification.
     * @param string $reason Reason.
     * @return int
     */
    public function apply(string $type, string $email, ?string $reference, string $reason): int
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return 0;
        }

        /** @var \Marketing\Model\Table\MarketingMessagesTable $Messages */
        $Messages = $this->fetchTable('Marketing.MarketingMessages');
        if ($reference !== null && $reference !== '' && $type !== MarketingSubscriber::UNSUBSCRIBED) {
            $Messages->updateAll(
                [
                    'status' => $type === MarketingSubscriber::BOUNCED
                        ? MarketingMessage::BOUNCED
                        : MarketingMessage::COMPLAINED,
                ],
                [
                    'id' => $reference,
                    'email' => $email,
                    'provider_id' => $this->provider->id,
                    'status IN' => [
                        MarketingMessage::SENT, MarketingMessage::BOUNCED, MarketingMessage::PROCESSING,
                        MarketingMessage::UNKNOWN,
                    ],
                ],
            );
        }

        /** @var \Marketing\Model\Table\MarketingSubscribersTable $Subscribers */
        $Subscribers = $this->fetchTable('Marketing.MarketingSubscribers');
        /** @var \Marketing\Model\Entity\MarketingSubscriber|null $subscriber */
        $subscriber = $Subscribers->find()
            ->where(['owner_id' => $this->provider->owner_id, 'email' => $email])
            ->first();
        if ($subscriber === null || $subscriber->status === $type) {
            return 0;
        }
        // A complaint outranks a bounce; an unsubscribe does not undo either.
        if ($subscriber->status === MarketingSubscriber::COMPLAINED) {
            return 0;
        }
        if ($type === MarketingSubscriber::UNSUBSCRIBED && $subscriber->status !== MarketingSubscriber::SUBSCRIBED) {
            return 0;
        }
        $subscriber->patch([
            'status' => $type,
            'status_changed' => DateTime::now(),
            'status_reason' => mb_substr($reason, 0, 500),
        ]);

        return $Subscribers->save($subscriber) ? 1 : 0;
    }
}
