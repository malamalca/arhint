<?php
declare(strict_types=1);

namespace App\Service\Exception;

use RuntimeException;

/**
 * An OAuth 2.1 error of the MCP server,
 * returned to the client as `{"error": …, "error_description": …}`.
 */
class OAuthException extends RuntimeException
{
    /**
     * @param string $error OAuth error code, e.g. `invalid_grant`.
     * @param string $description Readable description.
     * @param int $status HTTP status.
     */
    public function __construct(
        public readonly string $error,
        string $description,
        public readonly int $status = 400,
    ) {
        parent::__construct($description);
    }

    /**
     * Body of the error response.
     *
     * @return array{error: string, error_description: string}
     */
    public function body(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
