<?php
declare(strict_types=1);

namespace Marketing\Lib\Sender;

use RuntimeException;
use Throwable;

/**
 * A failed send.
 *
 * - temporary: the message may be sent later (429, 5xx)
 * - uncertain: the provider may have accepted the message before the connection failed
 * - stopProvider: nothing more goes through this provider in this run (bad credentials, paused account, quota)
 */
class SendException extends RuntimeException
{
    /**
     * @param string $message Error.
     * @param bool $temporary Retry later.
     * @param bool $stopProvider Stop the provider for this run; the message stays queued.
     * @param \Throwable|null $previous Previous.
     * @param bool $uncertain Never automatically retry a potentially accepted message.
     */
    public function __construct(
        string $message,
        public readonly bool $temporary = false,
        public readonly bool $stopProvider = false,
        ?Throwable $previous = null,
        public readonly bool $uncertain = false,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @param string $provider Provider.
     * @param \Throwable $cause Transport error without a response.
     * @return self
     */
    public static function noResponse(string $provider, Throwable $cause): self
    {
        return new self(
            $provider . ': ' . $cause->getMessage(),
            stopProvider: true,
            previous: $cause,
            uncertain: true,
        );
    }

    /**
     * Exception of an HTTP API answer that is not a success.
     *
     * @param string $provider Provider name.
     * @param int $status HTTP status.
     * @param string $body Response body.
     * @return self
     */
    public static function fromHttp(string $provider, int $status, string $body): self
    {
        $text = sprintf('%s: HTTP %d %s', $provider, $status, mb_substr(trim(strip_tags($body)), 0, 500));

        return new self(
            $text,
            temporary: $status === 429 || $status >= 500,
            stopProvider: in_array($status, [401, 403, 429], true),
        );
    }
}
