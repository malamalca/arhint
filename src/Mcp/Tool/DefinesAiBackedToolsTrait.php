<?php
declare(strict_types=1);

namespace App\Mcp\Tool;

/**
 * Short constructors for the tools of a module that are backed by AI assistant tools (`AiBackedTool`).
 */
trait DefinesAiBackedToolsTrait
{
    /**
     * A reading tool.
     *
     * @param string $name MCP name.
     * @param string $executor AI assistant tool that implements it.
     * @param string $title Title.
     * @param string $description Description.
     * @param array<string, array<string, mixed>> $properties Arguments.
     * @param array<int, string> $required Required arguments.
     * @return \App\Mcp\Tool\ToolInterface
     */
    private function read(
        string $name,
        string $executor,
        string $title,
        string $description,
        array $properties = [],
        array $required = [],
    ): ToolInterface {
        return new AiBackedTool($name, $executor, $title, $description, $properties, $required);
    }

    /**
     * A writing tool.
     *
     * @param string $name MCP name.
     * @param string $executor AI assistant tool that implements it.
     * @param string $title Title.
     * @param string $description Description.
     * @param array<string, array<string, mixed>> $properties Arguments.
     * @param array<int, string> $required Required arguments.
     * @param bool $destructive Whether it has effects a rollback cannot undo (an email).
     * @return \App\Mcp\Tool\ToolInterface
     */
    private function write(
        string $name,
        string $executor,
        string $title,
        string $description,
        array $properties,
        array $required = [],
        bool $destructive = false,
    ): ToolInterface {
        return new AiBackedTool($name, $executor, $title, $description, $properties, $required, false, $destructive);
    }
}
