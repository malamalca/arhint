<?php
declare(strict_types=1);

namespace App\Mcp\Tool;

use App\AppPluginsEnum;
use App\Mcp\McpContext;

/**
 * One tool of the MCP server.
 */
interface ToolInterface
{
    /**
     * Name the model calls, snake_case (letters, digits, `_` and `-` only).
     *
     * @return string
     */
    public function name(): string;

    /**
     * Title shown in the client.
     *
     * @return string
     */
    public function title(): string;

    /**
     * What the tool does, when to use it and what not to assume; read by the model.
     *
     * @return string
     */
    public function description(): string;

    /**
     * JSON Schema of the arguments.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /**
     * Whether the tool never changes data.
     *
     * @return bool
     */
    public function isReadOnly(): bool;

    /**
     * Whether the tool has effects outside the database that cannot be undone (an email sent).
     *
     * @return bool
     */
    public function isDestructive(): bool;

    /**
     * Module the tool belongs to; the tool is offered only to users with access to it. Null for core tools.
     *
     * @return \App\AppPluginsEnum|null
     */
    public function module(): ?AppPluginsEnum;

    /**
     * Role a user needs for the tool (`root`, `admin`, `editor`, see `User::hasRole()`); the tool is offered only
     * to users with it. Null for every user.
     *
     * @return string|null
     */
    public function requiredRole(): ?string;

    /**
     * Run the tool under the authorization of the user of the context.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Mcp\McpContext $context Context.
     * @return string Text handed back to the model.
     * @throws \App\Mcp\Exception\ToolException On an error the model can correct.
     */
    public function run(array $args, McpContext $context): string;
}
