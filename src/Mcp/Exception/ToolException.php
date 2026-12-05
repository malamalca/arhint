<?php
declare(strict_types=1);

namespace App\Mcp\Exception;

use Exception;

/**
 * An error of a tool the calling model should see and can correct: returned
 * as a result with `isError: true`, not as a JSON-RPC error.
 */
class ToolException extends Exception
{
}
