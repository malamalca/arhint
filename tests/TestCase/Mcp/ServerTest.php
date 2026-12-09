<?php
declare(strict_types=1);

namespace App\Test\TestCase\Mcp;

use App\Mcp\McpContext;
use App\Mcp\Server;
use App\Mcp\Tool\WhoAmITool;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use Cake\TestSuite\TestCase;
use stdClass;

/**
 * App\Mcp\Server Test Case
 */
class ServerTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = ['app.Users', 'app.McpClients', 'app.McpGrants', 'app.McpTokens'];

    /**
     * @param string $method Method.
     * @param array<string, mixed> $params Params.
     * @param string $scope Scope of the grant.
     * @return array<string, mixed>|null
     */
    private function call(string $method, array $params = [], string $scope = McpGrant::SCOPE_WRITE): ?array
    {
        $server = new Server(new ToolRegistry([new WhoAmITool()]));

        return $server->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            new McpContext($this->access(USER_ADMIN, $scope)),
        );
    }

    public function testInitializeNegotiatesVersionAndReturnsInstructions(): void
    {
        $response = $this->call('initialize', ['protocolVersion' => '2025-03-26']);

        $this->assertSame('2025-03-26', $response['result']['protocolVersion']);
        $this->assertSame('arhint', $response['result']['serverInfo']['name']);
        $this->assertStringContainsString('dry_run', $response['result']['instructions']);
        $this->assertArrayHasKey('tools', $response['result']['capabilities']);
    }

    public function testUnknownVersionFallsBackToLatest(): void
    {
        $response = $this->call('initialize', ['protocolVersion' => '1999-01-01']);

        $this->assertSame(Server::LATEST_PROTOCOL_VERSION, $response['result']['protocolVersion']);
    }

    public function testNotificationHasNoResponse(): void
    {
        $server = new Server(new ToolRegistry([]));
        $response = $server->handle(
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            new McpContext($this->access()),
        );

        $this->assertNull($response);
    }

    public function testUnknownMethodIsAnRpcError(): void
    {
        $response = $this->call('nope/nothing');

        $this->assertSame(-32601, $response['error']['code']);
    }

    public function testToolsListHasAnnotationsAndSchemas(): void
    {
        $tools = $this->call('tools/list')['result']['tools'];

        $this->assertSame('whoami', $tools[0]['name']);
        $this->assertTrue($tools[0]['annotations']['readOnlyHint']);
        $this->assertSame('object', $tools[0]['inputSchema']['type']);
    }

    public function testWhoAmIReportsTheUser(): void
    {
        $response = $this->call('tools/call', ['name' => 'whoami']);

        $this->assertFalse($response['result']['isError']);
        $data = json_decode($response['result']['content'][0]['text'], true);
        $this->assertSame(USER_ADMIN, $data['id']);
        $this->assertSame(COMPANY_FIRST, $data['company_id']);
        $this->assertSame('write', $data['scope']);
        $this->assertContains('Documents', $data['modules']);
    }

    public function testUnknownToolIsAToolError(): void
    {
        $response = $this->call('tools/call', ['name' => 'drop_database']);

        $this->assertTrue($response['result']['isError']);
        $this->assertStringContainsString('Unknown tool', $response['result']['content'][0]['text']);
    }

    public function testPingIsAnEmptyObject(): void
    {
        $response = $this->call('ping');

        $this->assertEquals(new stdClass(), $response['result']);
    }
}
