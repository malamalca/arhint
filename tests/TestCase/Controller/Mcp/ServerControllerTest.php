<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Mcp;

use App\Service\McpGrantService;
use App\Test\TestCase\Mcp\McpTestTrait;
use Cake\Core\Configure;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * POST /mcp: authentication by bearer token, the JSON-RPC envelope and the OAuth metadata.
 */
class ServerControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use McpTestTrait;

    protected array $fixtures = ['app.Users', 'app.McpClients', 'app.McpGrants', 'app.McpTokens'];

    public function setUp(): void
    {
        parent::setUp();
        $this->enableMcp();
    }

    /**
     * @param string|null $token Bearer token.
     * @return void
     */
    private function asJson(?string $token): void
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $this->configRequest(['headers' => $headers]);
    }

    public function testDisabledServerDoesNotExist(): void
    {
        Configure::write('Mcp.enabled', false);
        $this->asJson(null);

        $this->post('/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));

        $this->assertResponseCode(404);
    }

    public function testWithoutTokenIs401WithMetadataPointer(): void
    {
        $this->asJson(null);

        $this->post('/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));

        $this->assertResponseCode(401);
        $this->assertHeaderContains('WWW-Authenticate', 'resource_metadata=');
    }

    public function testWrongTokenIs401(): void
    {
        $this->asJson('ahmcp_nonsense');

        $this->post('/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));

        $this->assertResponseCode(401);
    }

    public function testGetIsNotAllowed(): void
    {
        $this->asJson(null);

        $this->get('/mcp');

        $this->assertResponseCode(405);
    }

    public function testToolsListWithPersonalToken(): void
    {
        [, $token] = $this->grantWithToken();
        $this->asJson($token);

        $this->post('/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list']));

        $this->assertResponseOk();
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame(7, $body['id']);
        $names = array_column($body['result']['tools'], 'name');
        $this->assertContains('whoami', $names);
        $this->assertContains('search_invoices', $names);
        $this->assertContains('send_document_email', $names);
        foreach (
            [
                'list_users', 'search_projects', 'get_project', 'create_task', 'log_workhours', 'create_milestone',
                'list_tasks', 'save_task', 'delete_task', 'search_events', 'create_event', 'delete_event',
            ] as $name
        ) {
            $this->assertContains($name, $names, $name);
        }
        $this->assertSame($names, array_values(array_unique($names)), 'Tool names are unique.');
        $this->assertDoesNotMatchRegularExpression('/[^a-zA-Z0-9_-]/', implode('', $names));
        $byName = array_column($body['result']['tools'], null, 'name');
        $this->assertTrue($byName['delete_event']['annotations']['destructiveHint']);
        $this->assertTrue($byName['list_tasks']['annotations']['readOnlyHint']);
    }

    public function testRevokedGrantIsRefused(): void
    {
        [$grant, $token] = $this->grantWithToken();
        (new McpGrantService())->revoke($grant);
        $this->asJson($token);

        $this->post('/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));

        $this->assertResponseCode(401);
    }

    public function testNotificationAnswers202(): void
    {
        [, $token] = $this->grantWithToken();
        $this->asJson($token);

        $this->post('/mcp', json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));

        $this->assertResponseCode(202);
    }

    public function testInvalidJsonIs400(): void
    {
        [, $token] = $this->grantWithToken();
        $this->asJson($token);

        $this->post('/mcp', '{not json');

        $this->assertResponseCode(400);
    }

    public function testForeignOriginIsRefused(): void
    {
        [, $token] = $this->grantWithToken();
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $token,
            'Origin' => 'https://evil.example',
        ]]);

        $this->post('/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));

        $this->assertResponseCode(403);
    }

    public function testMetadataWithoutOAuthKeysIs404(): void
    {
        Configure::write('Mcp.oauth.privateKey', '');
        $this->get('/.well-known/oauth-authorization-server');

        $this->assertResponseCode(404);
    }
}
