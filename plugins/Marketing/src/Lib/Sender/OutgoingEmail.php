<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

use Cake\Mailer\Message;

/**
 * One e-mail ready to send to one recipient.
 */
class OutgoingEmail
{
    /**
     * @param string $fromEmail Sender address.
     * @param string|null $fromName Sender name.
     * @param string $toEmail Recipient address.
     * @param string|null $toName Recipient name.
     * @param string|null $replyTo Reply-To address.
     * @param string $subject Subject.
     * @param string $html HTML document.
     * @param string $text Text alternative.
     * @param array<string, string> $headers Extra headers (List-Unsubscribe ...).
     * @param string|null $reference Id of the message in the queue, for notifications of the provider.
     * @param array<string, array> $attachments Files keyed by filename, contentId for inline images.
     */
    public function __construct(
        public string $fromEmail,
        public ?string $fromName,
        public string $toEmail,
        public ?string $toName,
        public ?string $replyTo,
        public string $subject,
        public string $html,
        public string $text,
        public array $headers = [],
        public ?string $reference = null,
        public array $attachments = [],
    ) {
    }

    /**
     * CakePHP message of the e-mail.
     *
     * @return \Cake\Mailer\Message
     */
    public function toMessage(): Message
    {
        $message = new Message();
        $message
            ->setFrom($this->fromName ? [$this->fromEmail => $this->fromName] : $this->fromEmail)
            ->setTo($this->toName ? [$this->toEmail => $this->toName] : $this->toEmail)
            ->setSubject($this->subject)
            ->setEmailFormat(Message::MESSAGE_BOTH)
            ->setBodyText($this->text)
            ->setBodyHtml($this->html)
            ->setAttachments($this->attachments)
            ->addHeaders($this->headers);
        if ($this->replyTo) {
            $message->setReplyTo($this->replyTo);
        }

        return $message;
    }

    /**
     * Whole MIME message (headers and body) for APIs that take a raw message.
     *
     * @return string
     */
    public function toMime(): string
    {
        $message = $this->toMessage();
        $headers = $message->getHeadersString([
            'from', 'replyTo', 'to', 'subject', 'returnPath', 'readReceipt', 'sender', 'cc', 'bcc',
        ]);

        return $headers . "\r\n\r\n" . $message->getBodyString();
    }
}
