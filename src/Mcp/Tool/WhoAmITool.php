<?php
declare(strict_types=1);

namespace App\Mcp\Tool;

use App\AppPluginsEnum;
use App\Mcp\McpContext;
use stdClass;

/**
 * The user the connection acts as, and what the connection may do.
 */
class WhoAmITool extends AbstractTool
{
    /**
     * @inheritDoc
     */
    public function name(): string
    {
        return 'whoami';
    }

    /**
     * @inheritDoc
     */
    public function title(): string
    {
        return 'Current user';
    }

    /**
     * @inheritDoc
     */
    public function description(): string
    {
        return 'Returns the user this connection acts as (id, name, company, roles), the modules the user may '
            . 'use and whether the connection may write. Call it first when unsure what is allowed.';
    }

    /**
     * @inheritDoc
     */
    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new stdClass()];
    }

    /**
     * @inheritDoc
     */
    public function run(array $args, McpContext $context): string
    {
        $user = $context->user();
        $modules = [];
        foreach (AppPluginsEnum::cases() as $plugin) {
            if ($user->hasAccess($plugin)) {
                $modules[] = $plugin->name;
            }
        }

        return $this->json([
            'id' => $user->id,
            'name' => $user->name,
            'company_id' => $user->company_id,
            'roles' => array_values(array_filter(
                ['admin', 'editor'],
                fn(string $role): bool => $user->hasRole($role),
            )),
            'modules' => $modules,
            'scope' => $context->grant()->scope,
            'connection' => $context->grant()->label,
        ]);
    }
}
