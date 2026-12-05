<?php
declare(strict_types=1);

namespace App\Test\TestCase\Mcp;

use App\AppPluginsEnum;
use App\Lib\DryRun;
use App\Lib\OAuth\Entity\ScopeEntity;
use App\Mcp\McpContext;
use App\Mcp\Server;
use App\Mcp\Tool\CallbackTool;
use App\Mcp\Tool\WhoAmITool;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use App\Model\Entity\User;
use App\Service\Exception\McpGrantException;
use App\Service\McpGrantService;
use App\Service\OAuthService;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;

/**
 * Module access, grant scope and `dry_run` of the MCP tools.
 */
class ToolRegistryTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = ['app.Users', 'app.McpClients', 'app.McpGrants', 'app.McpTokens'];

    /**
     * A registry with a reading and a writing tool of Documents, a writing tool of Crm and `whoami`. The writing
     * tools rename the user, so a test sees whether the change was kept, and note whether a dry run was active.
     *
     * @param array<string, bool> $seen Dry run state seen by the tools.
     * @return \App\Mcp\ToolRegistry
     */
    private function registry(array &$seen = []): ToolRegistry
    {
        $rename = function (string $tool) use (&$seen) {
            return function (array $args, User $user) use (&$seen, $tool): array {
                $seen[$tool] = DryRun::active();
                TableRegistry::getTableLocator()->get('Users')->updateAll(['name' => $args['name']], ['id' => $user->id]);

                return ['renamed' => $args['name']];
            };
        };

        return new ToolRegistry([
            new WhoAmITool(),
            new CallbackTool('doc_read', 'Documents.doc_read', 'Read', 'Read.', fn(): array => ['ok' => true]),
            new CallbackTool(
                'doc_write',
                'Documents.doc_write',
                'Write',
                'Write.',
                $rename('doc_write'),
                ['name' => ['type' => 'string']],
                ['name'],
                false,
            ),
            new CallbackTool(
                'mail_write',
                'Crm.mail_write',
                'Mail',
                'Mail.',
                $rename('mail_write'),
                ['name' => ['type' => 'string']],
                ['name'],
                false,
                true,
            ),
        ]);
    }

    /**
     * @param \App\Mcp\ToolRegistry $registry Registry.
     * @param \App\Mcp\McpContext $context Context.
     * @param string $method Method.
     * @param array<string, mixed> $params Params.
     * @return array<string, mixed>
     */
    private function call(ToolRegistry $registry, McpContext $context, string $method, array $params = []): array
    {
        return (array)(new Server($registry))->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            $context,
        );
    }

    public function testModuleOfAnAiBackedToolIsThePrefixOfItsExecutor(): void
    {
        $tools = $this->registry();

        $this->assertSame(AppPluginsEnum::Documents, $tools->get('doc_read')->module());
        $this->assertSame(AppPluginsEnum::Crm, $tools->get('mail_write')->module());
        $this->assertNull($tools->get('whoami')->module());
    }

    public function testToolsOfAModuleWithoutAccessAreHiddenAndRefused(): void
    {
        $Users = TableRegistry::getTableLocator()->get('Users');
        $Users->updateAll(['access' => 65535 & ~(1 << AppPluginsEnum::Documents->getOrdinal())], ['id' => USER_COMMON]);
        $context = new McpContext($this->access(USER_COMMON));
        $registry = $this->registry();

        $names = array_column($this->call($registry, $context, 'tools/list')['result']['tools'], 'name');
        $this->assertSame(['whoami', 'mail_write'], $names);

        $response = $this->call($registry, $context, 'tools/call', ['name' => 'doc_read']);
        $this->assertTrue($response['result']['isError']);
        $this->assertStringContainsString('Unknown tool "doc_read"', $response['result']['content'][0]['text']);
        $this->assertStringNotContainsString('doc_write', $response['result']['content'][0]['text']);
    }

    public function testReadOnlyGrantListsOnlyReadingToolsAndRefusesWriting(): void
    {
        $context = new McpContext($this->access(USER_ADMIN, McpGrant::SCOPE_READ));
        $registry = $this->registry();

        $names = array_column($this->call($registry, $context, 'tools/list')['result']['tools'], 'name');
        $this->assertSame(['whoami', 'doc_read'], $names);

        $response = $this->call($registry, $context, 'tools/call', [
            'name' => 'doc_write',
            'arguments' => ['name' => 'X', 'dry_run' => false],
        ]);
        $this->assertTrue($response['result']['isError']);
        $this->assertStringContainsString('read-only', $response['result']['content'][0]['text']);
    }

    public function testDryRunIsRolledBackAndMarked(): void
    {
        $seen = [];
        $registry = $this->registry($seen);
        $context = new McpContext($this->access());
        $Users = TableRegistry::getTableLocator()->get('Users');

        $response = $this->call($registry, $context, 'tools/call', ['name' => 'doc_write', 'arguments' => ['name' => 'Dry']]);
        $this->assertFalse($response['result']['isError']);
        $this->assertTrue($seen['doc_write']);
        $this->assertFalse(DryRun::active());
        $this->assertSame('Admin User', $Users->get(USER_ADMIN)->name);

        $this->call($registry, $context, 'tools/call', [
            'name' => 'doc_write',
            'arguments' => ['name' => 'Real', 'dry_run' => false],
        ]);
        $this->assertFalse($seen['doc_write']);
        $this->assertSame('Real', $Users->get(USER_ADMIN)->name);
    }

    public function testDestructiveDryRunDoesNotRun(): void
    {
        $seen = [];
        $registry = $this->registry($seen);

        $response = $this->call($registry, new McpContext($this->access()), 'tools/call', [
            'name' => 'mail_write',
            'arguments' => ['name' => 'Mail'],
        ]);

        $this->assertFalse($response['result']['isError']);
        $this->assertArrayNotHasKey('mail_write', $seen);
        $this->assertStringContainsString('would_run', $response['result']['content'][0]['text']);
    }

    public function testGrantScopeIsChosenAndChecked(): void
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $service = new McpGrantService();

        $this->assertSame('read', $service->create($user, 'R', null, McpGrant::SCOPE_READ)->scope);
        $this->assertSame('write', $service->create($user, 'W')->scope);

        $this->expectException(McpGrantException::class);
        $service->create($user, 'X', null, 'admin');
    }

    public function testRequestedScopeIsReadOnlyWhenTheClientAskedOnlyForRead(): void
    {
        $request = new AuthorizationRequest();
        $request->setScopes([new ScopeEntity('read')]);
        $this->assertSame('read', OAuthService::requestedScope($request));

        $request->setScopes([new ScopeEntity('read'), new ScopeEntity('write')]);
        $this->assertSame('write', OAuthService::requestedScope($request));

        $request->setScopes([]);
        $this->assertSame('write', OAuthService::requestedScope($request));
    }
}
