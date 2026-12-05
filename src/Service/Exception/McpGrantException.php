<?php
declare(strict_types=1);

namespace App\Service\Exception;

use RuntimeException;

/**
 * A grant of the MCP server is refused (inactive account, no name). The message is shown to the user.
 */
class McpGrantException extends RuntimeException
{
}
