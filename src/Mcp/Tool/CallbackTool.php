<?php
declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Mcp\McpContext;
use Closure;

/**
 * An MCP tool whose domain logic is a closure instead of an AI assistant executor, for modules without one
 * (Expenses). Everything else — schema, scope check, module access, `dry_run` in a rolled-back transaction,
 * errors as an array with `error` — is that of `AiBackedTool`.
 *
 * The `executor` is only a label `Module.name`; its prefix names the module of the tool.
 */
class CallbackTool extends AiBackedTool
{
    /**
     * @param string $name MCP name of the tool.
     * @param string $executor Label `Module.name`; the prefix is the module.
     * @param string $title Title.
     * @param string $description Description for the model.
     * @param \Closure(array<string, mixed>, \App\Model\Entity\User): mixed $callback Domain logic.
     * @param array<string, array<string, mixed>> $properties JSON Schema of the arguments.
     * @param array<int, string> $required Required arguments.
     * @param bool $readOnly Whether the tool never changes data.
     * @param bool $destructive Whether it has effects a rollback cannot undo.
     */
    public function __construct(
        string $name,
        string $executor,
        string $title,
        string $description,
        protected Closure $callback,
        array $properties = [],
        array $required = [],
        bool $readOnly = true,
        bool $destructive = false,
    ) {
        parent::__construct($name, $executor, $title, $description, $properties, $required, $readOnly, $destructive);
    }

    /**
     * @inheritDoc
     */
    protected function invoke(array $args, McpContext $context): mixed
    {
        return ($this->callback)($args, $context->user());
    }
}
