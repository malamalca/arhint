<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

/**
 * Sends one e-mail through a provider.
 */
interface SenderInterface
{
    /**
     * @param \Marketing\Lib\Sender\OutgoingEmail $email E-mail.
     * @return string|null Id of the message at the provider.
     * @throws \Marketing\Lib\Sender\SendException
     */
    public function send(OutgoingEmail $email): ?string;
}
