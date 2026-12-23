<?php
declare(strict_types=1);

namespace Marketing\Mcp;

use App\Mcp\McpContext;
use App\Mcp\Tool\CallbackTool;

/**
 * Apply the web application's admin requirement to discovery as well as execution.
 */
class MarketingTool extends CallbackTool
{
    /**
     * @inheritDoc
     */
    public function requiredRole(): string
    {
        return 'admin';
    }

    /**
     * @inheritDoc
     */
    protected function invoke(array $args, McpContext $context): mixed
    {
        $user = $context->user();
        if (!$user->hasRole($this->requiredRole()) || !$user->company_id) {
            return ['error' => 'Marketing requires an administrator with a company.'];
        }
        foreach ($args as $key => $value) {
            $schema = $this->properties[$key] ?? [];
            $valid = match ($schema['type'] ?? null) {
                'string' => is_string($value),
                'integer' => is_int($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value) && $value !== []
                    && count($value) <= $schema['maxItems']
                    && !array_filter($value, fn($item) => !is_string($item) || trim($item) === ''),
                default => false,
            };
            if (!$valid || (isset($schema['enum']) && !in_array($value, $schema['enum'], true))) {
                return ['error' => sprintf('Invalid argument "%s".', $key)];
            }
        }

        return parent::invoke($args, $context);
    }
}
