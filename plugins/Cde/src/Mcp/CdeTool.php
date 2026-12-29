<?php
declare(strict_types=1);

namespace Cde\Mcp;

use App\AppPluginsEnum;
use App\Mcp\Exception\ToolException;
use App\Mcp\McpContext;
use App\Mcp\Tool\AiBackedTool;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cde\Lib\StorageException;
use Throwable;

/**
 * Database-only changes use the server's rollback. NAS operations must stop before any external write.
 */
final class CdeTool extends AiBackedTool
{
    /**
     * Build the schema from named required and optional properties.
     */
    public function __construct(
        string $name,
        string $description,
        array $required,
        array $optional = [],
        bool $write = false,
        bool $external = false,
        private bool $admin = false,
    ) {
        parent::__construct(
            $name,
            'Projects.' . $name,
            str_replace('Cde', 'CDE', ucwords(str_replace('_', ' ', $name))),
            $description,
            $required + $optional,
            array_keys($required),
            !$write,
            $external,
        );
    }

    /**
     * @inheritDoc
     */
    public function requiredRole(): ?string
    {
        return $this->admin ? 'admin' : null;
    }

    /**
     * Validate the entire request before passing it to the transaction or NAS preview.
     */
    public function run(array $args, McpContext $context): string
    {
        $user = $context->user();
        if (!$user->hasAccess(AppPluginsEnum::Projects) || ($this->admin && !$user->hasRole('admin'))) {
            throw new ToolException('CDE access denied.');
        }
        foreach ($this->required as $key) {
            if (!isset($args[$key]) || $args[$key] === '') {
                throw new ToolException("Missing CDE argument $key.");
            }
        }
        $properties = $this->inputSchema()['properties'];
        foreach ($args as $key => $value) {
            $spec = $properties[$key] ?? [];
            $valid = match ($spec['type'] ?? '') {
                'string' => is_string($value) && mb_check_encoding($value, 'UTF-8'),
                'boolean' => is_bool($value),
                'integer' => is_int($value) && $value >= ($spec['minimum'] ?? 0)
                    && $value <= ($spec['maximum'] ?? PHP_INT_MAX),
                'array' => is_array($value) && array_is_list($value),
                default => false,
            };
            if (!$valid || (isset($spec['enum']) && !in_array($value, $spec['enum'], true))) {
                throw new ToolException("Invalid CDE argument $key.");
            }
        }
        if ($this->destructive && ($args['dry_run'] ?? true)) {
            $context->requireWrite();
            unset($args['dry_run']);
            $preview = $this->execute($args + ['_preview' => true], $context);
            unset($args['base64']);

            return $this->output(['arguments' => $args, 'preview' => $preview], true);
        }

        return parent::run($args, $context);
    }

    /**
     * Resolve a fresh workspace for every call and keep internal exception details off the wire.
     */
    protected function invoke(array $args, McpContext $context): array
    {
        try {
            $workspace = new Workspace($context->user(), !$this->readOnly, $args['_preview'] ?? false);
            unset($args['_preview']);

            return $workspace->run($this->name, $args);
        } catch (StorageException $e) {
            throw new ToolException($e->getMessage());
        } catch (ForbiddenException | NotFoundException | RecordNotFoundException) {
            throw new ToolException('CDE item not found or action not permitted.');
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Database errors and transport exceptions may contain internal paths or connection details.
            throw new ToolException('CDE operation failed. Refresh the project before retrying.', 0, $e);
        }
    }
}
