<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Exception\ToolException;
use App\Mcp\Tool\AiBackedTool;
use App\Mcp\Tool\ReadLogsTool;
use App\Mcp\Tool\ToolInterface;
use App\Mcp\Tool\WhoAmITool;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventManager;

/**
 * Every tool of the MCP server. The core offers `whoami`; each module (plugin) adds its own tools by
 * listening to `App.Mcp.tools` and appending `ToolInterface` objects to the list in the event.
 */
class ToolRegistry
{
    /**
     * @var array<string, \App\Mcp\Tool\ToolInterface>
     */
    protected array $tools = [];

    /**
     * @param array<int, \App\Mcp\Tool\ToolInterface>|null $tools Tools; those of the modules when null.
     */
    public function __construct(?array $tools = null)
    {
        foreach ($tools ?? self::defaultTools() as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /**
     * The core tools and the tools of the modules.
     *
     * @return array<int, \App\Mcp\Tool\ToolInterface>
     */
    public static function defaultTools(): array
    {
        $list = new ArrayObject([new WhoAmITool(), self::usersTool(), new ReadLogsTool()]);
        EventManager::instance()->dispatch(new Event('App.Mcp.tools', null, [$list]));

        return array_values(array_filter(
            $list->getArrayCopy(),
            fn(mixed $tool): bool => $tool instanceof ToolInterface,
        ));
    }

    /**
     * The tool that lists the users of the company (ids for assignments).
     *
     * @return \App\Mcp\Tool\ToolInterface
     */
    protected static function usersTool(): ToolInterface
    {
        return new AiBackedTool(
            'list_users',
            'App.get_users',
            'List users',
            'Lists the users of the company: id, name, username, email, active. Use the id wherever a tool '
            . 'takes a user, never a name.',
            [
                'active' => ['type' => 'string', 'enum' => ['true', 'false', 'all'], 'default' => 'true'],
                'search' => ['type' => 'string', 'description' => 'Part of the name or username.'],
            ],
        );
    }

    /**
     * Whether the user of the context may use the module of a tool, as in the web application (the
     * `AppController` of each plugin), and has the role the tool needs.
     *
     * @param \App\Mcp\Tool\ToolInterface $tool Tool.
     * @param \App\Mcp\McpContext|null $context Context; null means no restriction.
     * @return bool
     */
    protected function allowed(ToolInterface $tool, ?McpContext $context): bool
    {
        if ($context === null) {
            return true;
        }
        $module = $tool->module();
        $role = $tool->requiredRole();

        return ($module === null || $context->user()->hasAccess($module))
            && ($role === null || $context->user()->hasRole($role));
    }

    /**
     * A tool by name, among those the user of the context may use.
     *
     * @param string $name Name.
     * @param \App\Mcp\McpContext|null $context Context; null means no restriction.
     * @return \App\Mcp\Tool\ToolInterface
     * @throws \App\Mcp\Exception\ToolException When unknown or its module is not available to the user.
     */
    public function get(string $name, ?McpContext $context = null): ToolInterface
    {
        if (!isset($this->tools[$name]) || !$this->allowed($this->tools[$name], $context)) {
            $names = array_keys(array_filter(
                $this->tools,
                fn(ToolInterface $tool): bool => $this->allowed($tool, $context),
            ));

            throw new ToolException(sprintf('Unknown tool "%s". Tools: %s.', $name, implode(', ', $names)));
        }

        return $this->tools[$name];
    }

    /**
     * Descriptors for `tools/list`: the tools of the modules the user may use, and only reading tools when
     * the connection is read-only.
     *
     * @param \App\Mcp\McpContext|null $context Context; null lists every tool.
     * @return array<int, array<string, mixed>>
     */
    public function descriptors(?McpContext $context = null): array
    {
        $descriptors = [];
        foreach ($this->tools as $tool) {
            $writeRefused = $context !== null && !$tool->isReadOnly() && !$context->canWrite();
            if ($writeRefused || !$this->allowed($tool, $context)) {
                continue;
            }
            $descriptors[] = [
                'name' => $tool->name(),
                'title' => $tool->title(),
                'description' => $tool->description(),
                'inputSchema' => $tool->inputSchema(),
                'annotations' => [
                    'title' => $tool->title(),
                    'readOnlyHint' => $tool->isReadOnly(),
                    'destructiveHint' => !$tool->isReadOnly() && $tool->isDestructive(),
                    'idempotentHint' => $tool->isReadOnly(),
                    'openWorldHint' => false,
                ],
            ];
        }

        return $descriptors;
    }
}
