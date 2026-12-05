<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Service\McpGrantService;
use App\Test\TestCase\Mcp\McpTestTrait;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * "Connections with AI assistants": the grants of the user, a personal token and revocation.
 */
class McpGrantsControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use McpTestTrait;

    protected array $fixtures = ['app.Users', 'app.McpClients', 'app.McpGrants', 'app.McpTokens'];

    public function setUp(): void
    {
        parent::setUp();
        $this->enableMcp();
    }

    private function login(string $userId = USER_ADMIN): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get($userId)]);
    }

    public function testPageIsHiddenWhenMcpIsOff(): void
    {
        Configure::write('Mcp.enabled', false);
        $this->login();

        $this->get('/mcp-grants');

        $this->assertResponseCode(404);
    }

    public function testIndexListsOnlyOwnGrants(): void
    {
        $this->grantWithToken(USER_ADMIN);
        [$other] = $this->grantWithToken(USER_COMMON);
        $TableRegistry = TableRegistry::getTableLocator()->get('McpGrants');
        $TableRegistry->updateAll(['label' => 'Own connection'], ['user_id' => USER_ADMIN]);
        $TableRegistry->updateAll(['label' => 'Foreign connection'], ['id' => $other->id]);
        $this->login(USER_ADMIN);

        $this->get('/mcp-grants');

        $this->assertResponseOk();
        $this->assertResponseContains('Own connection');
        $this->assertResponseNotContains('Foreign connection');
    }

    public function testAddShowsTokenOnceAndItWorks(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post('/mcp-grants/add', ['label' => 'Claude Code']);

        $this->assertResponseOk();
        $this->assertResponseContains('claude mcp add --transport http arhint');
        preg_match('/ahmcp_[A-Za-z0-9_-]+/', (string)$this->_response->getBody(), $match);
        $this->assertNotEmpty($match);
        $this->assertNotNull((new McpGrantService())->authenticate($match[0]));
        // Only the hash is stored.
        $this->assertSame(0, TableRegistry::getTableLocator()->get('McpTokens')->find()
            ->where(['token_hash' => $match[0]])->count());
    }

    public function testRevokeOwnGrantOnly(): void
    {
        [$own, $ownToken] = $this->grantWithToken(USER_ADMIN);
        [$foreign, $foreignToken] = $this->grantWithToken(USER_COMMON);
        $this->login(USER_ADMIN);
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post('/mcp-grants/revoke/' . $foreign->id);
        $this->assertResponseCode(404);
        $this->assertNotNull((new McpGrantService())->authenticate($foreignToken));

        $this->post('/mcp-grants/revoke/' . $own->id);
        $this->assertRedirect();
        $this->assertNull((new McpGrantService())->authenticate($ownToken));
    }
}
