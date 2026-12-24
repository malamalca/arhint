<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Lib;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Cake\Mailer\Message;
use Cake\Mailer\Transport\SmtpTransport;
use Cake\Network\Exception\SocketException;
use Marketing\Lib\Sender\BrevoSender;
use Marketing\Lib\Sender\CakeSender;
use Marketing\Lib\Sender\MailgunSender;
use Marketing\Lib\Sender\OutgoingEmail;
use Marketing\Lib\Sender\SenderInterface;
use Marketing\Lib\Sender\SendException;
use Marketing\Lib\Sender\SendGridSender;
use Marketing\Lib\Sender\SesSender;
use Marketing\Model\Entity\MarketingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SenderAdaptersTest extends TestCase
{
    /**
     * @return \Marketing\Lib\Sender\OutgoingEmail
     */
    private function email(): OutgoingEmail
    {
        return new OutgoingEmail(
            'sender@example.org',
            'News',
            'recipient@example.org',
            'Ana',
            'reply@example.org',
            'News for Ana',
            '<p>Hello Ana</p>',
            'Hello Ana',
            ['List-Unsubscribe' => '<https://example.org/remove>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'],
            'ref-123',
        );
    }

    /**
     * @return array<string, array<string>>
     */
    public static function apis(): array
    {
        return [
            'ses' => ['ses', 'https://email.eu-west-1.amazonaws.com/v2/email/outbound-emails', '{"MessageId":"ok"}'],
            'mailgun' => ['mailgun', 'https://api.eu.mailgun.net/v3/example.org/messages.mime', '{"id":"<ok>"}'],
            'sendgrid' => ['sendgrid', 'https://api.sendgrid.com/v3/mail/send', ''],
            'brevo' => ['brevo', 'https://api.brevo.com/v3/smtp/email', '{"messageId":"<ok>"}'],
        ];
    }

    /**
     * @param string $kind API.
     * @param \Cake\Http\Client $client Mock HTTP client.
     * @return \Marketing\Lib\Sender\SenderInterface
     */
    private function adapter(string $kind, Client $client): SenderInterface
    {
        return match ($kind) {
            'ses' => new SesSender(['region' => 'eu-west-1', 'access_key' => 'key', 'secret_key' => 'test'], $client),
            'mailgun' => new MailgunSender(['domain' => 'example.org', 'api_key' => 'test'], $client),
            'sendgrid' => new SendGridSender(['api_key' => 'test'], $client),
            'brevo' => new BrevoSender(['api_key' => 'test'], $client),
        };
    }

    /**
     * @param string $kind API.
     * @param string $url Expected endpoint.
     * @param string $body Provider response.
     * @return void
     */
    #[DataProvider('apis')]
    public function testHttpAdapter(string $kind, string $url, string $body): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('post')->with($url, $this->callback(function ($payload) use ($kind) {
            $this->assertStringContainsString('ref-123', $payload);
            if ($kind === 'ses') {
                $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                $this->assertArrayNotHasKey('FromEmailAddress', $data);
                $payload = base64_decode($data['Content']['Raw']['Data']);
                $this->assertStringContainsString('From: News <sender@example.org>', $payload);
            }
            $this->assertStringContainsString('recipient@example.org', $payload);
            $this->assertStringContainsString('reply@example.org', $payload);
            $this->assertStringContainsString('List-Unsubscribe-Post', $payload);
            $this->assertStringContainsString('List-Unsubscribe=One-Click', $payload);
            $this->assertStringContainsString('Hello Ana', $payload);

            return true;
        }))->willReturn(new Response([
            'HTTP/1.1 202 Accepted', 'Content-Type: application/json', 'X-Message-Id: ok',
        ], $body));

        $this->assertSame('ok', $this->adapter($kind, $client)->send($this->email()));
    }

    /**
     * @param string $kind API.
     * @param string $url Endpoint.
     * @param string $body Provider response.
     * @return void
     */
    #[DataProvider('apis')]
    public function testAttachmentPayloads(string $kind, string $url, string $body): void
    {
        $email = $this->email();
        $email->html = '<img src="cid:test@marketing">';
        $email->attachments = [
            'žaba.png' => ['mimetype' => 'image/png', 'contentId' => 'test@marketing', 'data' => 'picture', 'id' => 'test'],
            'news.pdf' => ['mimetype' => 'application/pdf', 'data' => 'document'],
        ];
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('post')->with($url, $this->callback(function ($payload) use ($kind) {
            if ($kind !== 'mailgun') {
                $json = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            }
            if ($kind === 'sendgrid') {
                $this->assertSame('inline', $json['attachments'][0]['disposition']);
                $this->assertSame('test@marketing', $json['attachments'][0]['content_id']);
                $this->assertSame('attachment', $json['attachments'][1]['disposition']);
            } elseif ($kind === 'brevo') {
                $this->assertSame('test.png', $json['attachment'][0]['name']);
                $this->assertSame('<img src="cid:test.png">', $json['htmlContent']);
                $this->assertSame('news.pdf', $json['attachment'][1]['name']);
            } else {
                if ($kind === 'ses') {
                    $payload = base64_decode($json['Content']['Raw']['Data']);
                }
                $this->assertStringContainsString('Content-ID: <test@marketing>', $payload);
                $this->assertSame(1, substr_count($payload, 'Content-Disposition: inline'));
                $this->assertSame(1, substr_count($payload, 'Content-Disposition: attachment'));
            }
            $this->assertStringContainsString(base64_encode('picture'), $payload);
            $this->assertStringContainsString(base64_encode('document'), $payload);

            return true;
        }))->willReturn(new Response([
            'HTTP/1.1 202 Accepted', 'Content-Type: application/json', 'X-Message-Id: ok',
        ], $body));
        $this->assertSame('ok', $this->adapter($kind, $client)->send($email));
    }

    /**
     * @param string $kind API.
     * @param string $url Endpoint.
     * @param string $body Provider response.
     * @return void
     */
    #[DataProvider('apis')]
    public function testHttpErrors(string $kind, string $url, string $body): void
    {
        foreach ([[302, false, false], [401, false, true], [429, true, true], [503, true, false]] as $error) {
            [$code, $temporary, $stop] = $error;
            $client = $this->createMock(Client::class);
            $client->expects($this->once())->method('post')->with($url)
                ->willReturn(new Response(["HTTP/1.1 $code Error"], $body));
            try {
                $this->adapter($kind, $client)->send($this->email());
                $this->fail("HTTP $code should fail");
            } catch (SendException $e) {
                $this->assertSame($temporary, $e->temporary);
                $this->assertSame($stop, $e->stopProvider);
            }
        }
    }

    /**
     * @return void
     */
    public function testSmtpEnvelopeAndHeaders(): void
    {
        $transport = $this->createMock(SmtpTransport::class);
        $transport->expects($this->once())->method('send')->with($this->callback(function (Message $message): bool {
            $this->assertSame(['recipient@example.org' => 'Ana'], $message->getTo());
            $this->assertArrayHasKey('reply@example.org', $message->getReplyTo());
            $this->assertSame('List-Unsubscribe=One-Click', $message->getHeaders()['List-Unsubscribe-Post']);
            $this->assertSame('Hello Ana', $message->getBodyText());
            $this->assertSame('<p>Hello Ana</p>', $message->getBodyHtml());

            return true;
        }))->willReturn([]);
        $this->assertNotEmpty((new CakeSender($transport))->send($this->email()));
    }

    /**
     * @return void
     */
    public function testSmtpFailures(): void
    {
        foreach ([421 => true, 550 => false] as $code => $temporary) {
            $transport = $this->createMock(SmtpTransport::class);
            $transport->expects($this->once())->method('send')
                ->willThrowException(new SocketException("SMTP Error: $code rejected"));
            try {
                (new CakeSender($transport))->send($this->email());
                $this->fail('Expected SMTP failure');
            } catch (SendException $e) {
                $this->assertSame($temporary, $e->temporary);
                $this->assertSame($temporary, $e->stopProvider);
            }
        }
    }

    /**
     * @return void
     */
    public function testCredentialsValidation(): void
    {
        foreach (
            [
            'cakephp' => ['transport' => 'default'],
            'smtp' => ['host' => 'smtp.example.org', 'port' => '587', 'tls' => '1'],
            'ses' => ['region' => 'eu-west-1', 'access_key' => 'key', 'secret_key' => 'secret'],
            'mailgun' => ['api_key' => 'key', 'domain' => 'example.org'],
            'sendgrid' => ['api_key' => 'key'],
            'brevo' => ['api_key' => 'key'],
            ] as $kind => $valid
        ) {
            $provider = new MarketingProvider(['kind' => $kind]);
            $provider->setCredentials($valid);
            $this->assertNull($provider->invalidCredential(), $kind);
            foreach (array_keys($valid) as $field) {
                $provider->setCredentials([$field => ''] + $valid);
                $this->assertNotNull($provider->invalidCredential(), "$kind $field");
            }
        }
        $provider = new MarketingProvider(['kind' => 'smtp']);
        foreach ([['port' => '70000'], ['username' => 'user'], ['tls' => 'maybe']] as $invalid) {
            $provider->setCredentials($invalid + ['host' => 'smtp.example.org', 'port' => '587', 'tls' => '1']);
            $this->assertNotNull($provider->invalidCredential());
        }
    }

    /**
     * @return void
     */
    public function testNoResponse(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('post')->willThrowException(new RuntimeException('Timeout'));
        $transport = $this->createMock(SmtpTransport::class);
        $transport->expects($this->once())->method('send')->willThrowException(new SocketException('SMTP timeout.'));
        foreach ([$this->adapter('ses', $client), new CakeSender($transport)] as $sender) {
            try {
                $sender->send($this->email());
                $this->fail('Missing response must not be retried automatically');
            } catch (SendException $e) {
                $this->assertTrue($e->uncertain);
                $this->assertTrue($e->stopProvider);
                $this->assertFalse($e->temporary);
            }
        }
    }
}
