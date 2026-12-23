<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

use Cake\Mailer\AbstractTransport;
use Cake\Mailer\Transport\SmtpTransport;
use Cake\Mailer\TransportFactory;
use Cake\Network\Exception\SocketException;
use Throwable;

/**
 * Sends through a CakePHP e-mail transport: a configured one (EmailTransport) or an SMTP server.
 */
class CakeSender implements SenderInterface
{
    /**
     * @param \Cake\Mailer\AbstractTransport $transport Transport.
     */
    public function __construct(private AbstractTransport $transport)
    {
    }

    /**
     * @param string $name Name of the EmailTransport config.
     * @return self
     */
    public static function configured(string $name = 'default'): self
    {
        return new self(TransportFactory::get($name));
    }

    /**
     * @param array<string, string> $credentials host, port, username, password, tls.
     * @return self
     */
    public static function smtp(array $credentials): self
    {
        return new self(new SmtpTransport([
            'host' => $credentials['host'] ?? 'localhost',
            'port' => (int)($credentials['port'] ?? 587),
            'username' => ($credentials['username'] ?? '') !== '' ? $credentials['username'] : null,
            'password' => ($credentials['password'] ?? '') !== '' ? $credentials['password'] : null,
            'tls' => !empty($credentials['tls']),
            'timeout' => 30,
            // Keep the connection between the messages of one run.
            'keepAlive' => true,
        ]));
    }

    /**
     * @inheritDoc
     */
    public function send(OutgoingEmail $email): ?string
    {
        $message = $email->toMessage();
        try {
            $this->transport->send($message);
        } catch (SocketException $e) {
            if (preg_match('/timeout|connection (lost|closed|reset)|broken pipe/i', $e->getMessage())) {
                throw SendException::noResponse('SMTP', $e);
            }
            if (preg_match('/\b53[045]\b|did not accept the (username|password)/i', $e->getMessage())) {
                throw new SendException($e->getMessage(), stopProvider: true, previous: $e);
            }
            // Explicit SMTP 4xx answers are temporary; 5xx recipient failures are permanent.
            $temporary = !preg_match('/\b5\d\d\b/', $e->getMessage());

            throw new SendException($e->getMessage(), temporary: $temporary, stopProvider: $temporary, previous: $e);
        } catch (Throwable $e) {
            throw new SendException($e->getMessage(), previous: $e);
        }

        return $message->getHeaders(['messageId'])['Message-ID'] ?? null;
    }
}
