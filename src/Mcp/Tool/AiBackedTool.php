<?php
declare(strict_types=1);

namespace App\Mcp\Tool;

use App\AppPluginsEnum;
use App\Lib\DryRun;
use App\Mcp\Exception\ToolException;
use App\Mcp\McpContext;
use Cake\Datasource\ConnectionManager;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Http\ServerRequest;
use Cake\Routing\Router;
use stdClass;
use Throwable;

/**
 * An MCP tool whose domain logic is the executor of an AI assistant tool (`App.AIAssistant.executeTool`), so
 * the assistant in the browser and the MCP server create an invoice, a document or a travel order in exactly
 * one way (counters, numbering, totals, authorization of the user). The MCP layer adds what only it needs:
 * its own schema and description, the annotations, the check of the grant scope and `dry_run`.
 *
 * `dry_run` (default true) of a writing tool runs the executor inside a database transaction that is rolled
 * back, so the answer shows the real result (number, totals, errors) and nothing is stored. A tool with
 * effects outside the database (an email) is not run at all: the answer repeats what would be done.
 */
class AiBackedTool extends AbstractTool
{
    /**
     * @param string $name MCP name of the tool.
     * @param string $executor Name of the AI assistant tool that implements it (`Documents.get_invoice`).
     * @param string $title Title.
     * @param string $description Description for the model.
     * @param array<string, array<string, mixed>> $properties JSON Schema of the arguments.
     * @param array<int, string> $required Required arguments.
     * @param bool $readOnly Whether the tool never changes data.
     * @param bool $destructive Whether it has effects a rollback cannot undo (email).
     * @param \App\AppPluginsEnum|null $moduleOverride Module when it is not the prefix of the executor
     *   (`App.read_attachment` serves Documents).
     */
    public function __construct(
        protected string $name,
        protected string $executor,
        protected string $title,
        protected string $description,
        protected array $properties = [],
        protected array $required = [],
        protected bool $readOnly = true,
        protected bool $destructive = false,
        protected ?AppPluginsEnum $moduleOverride = null,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * @inheritDoc
     */
    public function title(): string
    {
        return $this->title;
    }

    /**
     * @inheritDoc
     */
    public function description(): string
    {
        return $this->readOnly ? $this->description : $this->description . ' Writing tool: dry_run is true by '
            . 'default (nothing is stored, the result is only shown); show it to the user and repeat with '
            . 'dry_run=false only after they approve.';
    }

    /**
     * @inheritDoc
     */
    public function inputSchema(): array
    {
        $properties = $this->properties;
        if (!$this->readOnly) {
            $properties['dry_run'] = [
                'type' => 'boolean',
                'default' => true,
                'description' => 'When true (the default) nothing is stored: the tool reports what the call '
                    . 'would do. Repeat with dry_run=false only after the user approved.',
            ];
        }

        return [
            'type' => 'object',
            'properties' => $properties === [] ? new stdClass() : $properties,
            'required' => $this->required,
        ];
    }

    /**
     * @inheritDoc
     */
    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /**
     * @inheritDoc
     */
    public function isDestructive(): bool
    {
        return $this->destructive;
    }

    /**
     * The module of the executor (`Documents.create_invoice` belongs to Documents); null for `App.*`.
     *
     * @inheritDoc
     */
    public function module(): ?AppPluginsEnum
    {
        if ($this->moduleOverride !== null) {
            return $this->moduleOverride;
        }
        $prefix = strstr($this->executor, '.', true);
        foreach (AppPluginsEnum::cases() as $plugin) {
            if ($plugin->name === $prefix) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function run(array $args, McpContext $context): string
    {
        $dryRun = !$this->readOnly && ($args['dry_run'] ?? true) !== false;
        unset($args['dry_run']);
        foreach ($this->required as $name) {
            if (!array_key_exists($name, $args) || $args[$name] === '' || $args[$name] === null) {
                throw new ToolException(sprintf('Argument "%s" is required.', $name));
            }
        }
        if (!$this->readOnly) {
            $context->requireWrite();
        }

        if ($dryRun && $this->destructive) {
            return $this->json([
                'dry_run' => true,
                'would_run' => ['tool' => $this->name, 'arguments' => $args],
                'next' => 'Nothing was done. Show this to the user; call again with dry_run=false only after '
                    . 'they approve.',
            ]);
        }

        if (!$dryRun) {
            return $this->output($this->execute($args, $context), false);
        }

        // The executor runs for real inside a transaction that is always rolled back; `DryRun` tells the code
        // with effects outside the database (FURS, queued jobs) to skip them.
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('default');
        $connection->begin();
        try {
            $result = DryRun::run(fn(): mixed => $this->execute($args, $context));
        } finally {
            $connection->rollback();
        }

        return $this->output($result, true);
    }

    /**
     * Run the executor of the AI assistant tool as the user.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Mcp\McpContext $context Context.
     * @return mixed Result of the executor.
     * @throws \App\Mcp\Exception\ToolException On an error of the executor.
     */
    protected function execute(array $args, McpContext $context): mixed
    {
        // The executors build links of the web application; the `Mcp` prefix of this request must not leak into them.
        $request = Router::getRequest();
        Router::setRequest(new ServerRequest(['url' => '/']));
        try {
            $result = $this->invoke($args, $context);
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ToolException(sprintf('%s failed: %s', $this->name, $e->getMessage()));
        } finally {
            if ($request !== null) {
                Router::setRequest($request);
            }
        }
        if ($result === null) {
            throw new ToolException(sprintf('Tool "%s" is not available.', $this->name));
        }
        if (is_array($result) && isset($result['error'])) {
            $message = (string)$result['error'];
            if (!empty($result['errors'])) {
                $message .= ' ' . $this->json($result['errors']);
            }
            throw new ToolException($message);
        }

        return $result;
    }

    /**
     * The domain logic: the executor of the AI assistant tool. An array with `error` (and `errors`) is an error
     * the model can correct; null means no executor answered.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Mcp\McpContext $context Context.
     * @return mixed
     */
    protected function invoke(array $args, McpContext $context): mixed
    {
        $event = new Event('App.AIAssistant.executeTool', $this, [$this->executor, $args, $context->user()]);
        EventManager::instance()->dispatch($event);

        return $event->getResult();
    }

    /**
     * The answer of a call.
     *
     * @param mixed $result Result of the executor.
     * @param bool $dryRun Whether the call was a dry run.
     * @return string
     */
    protected function output(mixed $result, bool $dryRun): string
    {
        if ($this->readOnly) {
            return $this->json($result);
        }

        return $this->json($dryRun ? [
            'dry_run' => true,
            'result' => $result,
            'next' => 'Nothing was stored (the identifiers and numbers above are not kept). Show the result to '
                . 'the user; call again with dry_run=false only after they approve.',
        ] : [
            'dry_run' => false,
            'result' => $result,
        ]);
    }
}
