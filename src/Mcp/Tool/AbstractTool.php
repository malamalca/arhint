<?php
declare(strict_types=1);

namespace App\Mcp\Tool;

use App\AppPluginsEnum;
use App\Mcp\Exception\ToolException;

/**
 * Arguments and output shared by the tools.
 */
abstract class AbstractTool implements ToolInterface
{
    /**
     * @inheritDoc
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function isDestructive(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function module(): ?AppPluginsEnum
    {
        return null;
    }

    /**
     * @inheritDoc
     */
    public function requiredRole(): ?string
    {
        return null;
    }

    /**
     * A required string argument.
     *
     * @param array<string, mixed> $args Arguments.
     * @param string $name Argument.
     * @return string
     * @throws \App\Mcp\Exception\ToolException When missing or empty.
     */
    protected function requireString(array $args, string $name): string
    {
        $value = $args[$name] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new ToolException(sprintf('Argument "%s" is required and must be a non-empty string.', $name));
        }

        return trim($value);
    }

    /**
     * An optional string argument.
     *
     * @param array<string, mixed> $args Arguments.
     * @param string $name Argument.
     * @return string|null
     */
    protected function optionalString(array $args, string $name): ?string
    {
        $value = $args[$name] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Data as pretty JSON text.
     *
     * @param mixed $data Data.
     * @return string
     */
    protected function json(mixed $data): string
    {
        return (string)json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
                | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
    }
}
