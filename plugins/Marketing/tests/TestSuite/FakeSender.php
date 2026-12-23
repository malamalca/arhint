<?php
declare(strict_types=1);

namespace Marketing\Test\TestSuite;

use Marketing\Lib\Sender\OutgoingEmail;
use Marketing\Lib\Sender\SenderInterface;
use Marketing\Lib\Sender\SendException;

/**
 * Collects e-mails instead of sending them; can fail with a prepared exception.
 */
class FakeSender implements SenderInterface
{
    /**
     * @var array<\Marketing\Lib\Sender\OutgoingEmail>
     */
    public array $sent = [];

    /**
     * Exceptions thrown by the next sends, in order.
     *
     * @var array<\Marketing\Lib\Sender\SendException>
     */
    public array $failures = [];

    /**
     * @inheritDoc
     */
    public function send(OutgoingEmail $email): ?string
    {
        $failure = array_shift($this->failures);
        if ($failure instanceof SendException) {
            throw $failure;
        }
        $this->sent[] = $email;

        return 'provider-' . count($this->sent);
    }
}
