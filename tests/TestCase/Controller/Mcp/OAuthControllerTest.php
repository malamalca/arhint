<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Mcp;

use App\Service\McpGrantService;
use App\Test\TestCase\Mcp\McpTestTrait;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\LogTestTrait;
use Cake\TestSuite\TestCase;
use stdClass;

/**
 * OAuth 2.1 of the MCP server (league/oauth2-server): registration, consent, code with PKCE, tokens,
 * rotation and revocation.
 */
class OAuthControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use LogTestTrait;
    use McpTestTrait;

    protected const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    protected array $fixtures = ['app.Users', 'app.McpClients', 'app.McpGrants', 'app.McpTokens'];

    protected string $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk-test-verifier';

    public function setUp(): void
    {
        parent::setUp();
        $this->enableMcp();
    }

    public function testMetadata(): void
    {
        $this->get('/.well-known/oauth-authorization-server');
        $this->assertResponseOk();
        $server = json_decode((string)$this->_response->getBody(), true);
        $this->assertStringEndsWith('/oauth/token', $server['token_endpoint']);
        $this->assertStringEndsWith('/oauth/register', $server['registration_endpoint']);
        $this->assertSame(['S256'], $server['code_challenge_methods_supported']);

        $this->get('/.well-known/oauth-protected-resource');
        $this->assertResponseOk();
        $resource = json_decode((string)$this->_response->getBody(), true);
        $this->assertStringEndsWith('/mcp', $resource['resource']);
    }

    public function testFullFlowAndRefreshRotation(): void
    {
        $this->setupLog(['info']);
        $clientId = $this->registerClient();

        // The consent page needs a signed-in user.
        $this->get($this->authorizeUrl($clientId));
        $this->assertRedirectContains('/users/login');

        $this->login(USER_ADMIN);
        $this->get($this->authorizeUrl($clientId));
        $this->assertResponseOk();
        $this->assertResponseContains('claude.ai');

        $this->consentPost($clientId, 'allow');
        $this->assertResponseCode(302);
        $location = $this->_response->getHeaderLine('Location');
        $this->assertStringStartsWith(self::REDIRECT . '?', $location);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('st-1', $query['state']);

        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => (string)$query['code'],
            'code_verifier' => $this->verifier,
        ]);
        $this->assertResponseOk();
        $this->assertSame('Bearer', $tokens['token_type']);

        // The access token is a user of the application.
        $whoami = $this->callWhoAmI((string)$tokens['access_token']);
        $this->assertSame(USER_ADMIN, $whoami['id']);

        // Refresh rotates the pair.
        $refreshed = $this->refresh($clientId, (string)$tokens['refresh_token'], '+1 hour');
        $this->assertResponseOk();
        $this->assertNotSame($tokens['refresh_token'], $refreshed['refresh_token']);
        $this->assertSame(USER_ADMIN, $this->callWhoAmI((string)$refreshed['access_token'])['id']);

        // The client lost the rotated token and sends the old one again: its successor was never used, so it is
        // accepted and rotated again, and the connection stays.
        $again = $this->refresh($clientId, (string)$tokens['refresh_token'], '+1 day');
        $this->assertResponseOk();
        $this->assertSame(USER_ADMIN, $this->callWhoAmI((string)$again['access_token'])['id']);

        // A successor is used: from now on the first token is a stolen one, and it ends the grant.
        $this->refresh($clientId, (string)$refreshed['refresh_token'], '+1 day +1 hour');
        $this->assertResponseOk();
        $this->refresh($clientId, (string)$tokens['refresh_token'], '+1 day +2 hours');
        $this->assertResponseCode(400);
        $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], (string)$again['access_token']);
        $this->assertResponseCode(401);
        $this->assertLogMessageContains('info', 'revoked (refresh_reuse)');
    }

    public function testReuseOutsideTheWindowEndsTheGrant(): void
    {
        $this->setupLog(['info']);
        [$clientId, $tokens] = $this->connect();
        $this->refresh($clientId, (string)$tokens['refresh_token'], '+1 hour');
        $this->assertResponseOk();

        // 49 hours after its use the old token is no longer a lost one: the connection ends.
        $this->refresh($clientId, (string)$tokens['refresh_token'], '+50 hours');
        $this->assertResponseCode(400);
        $this->assertLogMessageContains('info', 'after the reuse window of 48 h');
        $this->assertLogMessageContains('info', 'revoked (refresh_reuse)');
    }

    public function testReuseWindowCanBeTurnedOff(): void
    {
        Configure::write('Mcp.refreshReuseHours', 0);
        [$clientId, $tokens] = $this->connect();
        $this->refresh($clientId, (string)$tokens['refresh_token'], '+1 hour');
        $this->assertResponseOk();
        $this->refresh($clientId, (string)$tokens['refresh_token'], '+1 hour +1 minute');
        $this->assertResponseCode(400);
    }

    /**
     * A client with its first pair of tokens.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected function connect(): array
    {
        $clientId = $this->registerClient();
        $this->login(USER_ADMIN);
        $this->get($this->authorizeUrl($clientId));
        $this->consentPost($clientId, 'allow');
        parse_str((string)parse_url($this->_response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => (string)$query['code'],
            'code_verifier' => $this->verifier,
        ]);

        return [$clientId, $tokens];
    }

    public function testCleanupKeepsTheLastUsedRefreshToken(): void
    {
        $this->setupLog(['info']);
        $clientId = $this->registerClient();
        $this->login(USER_ADMIN);
        $this->get($this->authorizeUrl($clientId));
        $this->consentPost($clientId, 'allow');
        parse_str((string)parse_url($this->_response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => (string)$query['code'],
            'code_verifier' => $this->verifier,
        ]);
        $first = $this->refresh($clientId, (string)$tokens['refresh_token'], '+1 hour');
        $this->refresh($clientId, (string)$first['refresh_token'], '+2 hours');

        // Two days later the cleanup deletes the superseded refresh token, never the last used one.
        DateTime::setTestNow(new DateTime('+2 days'));
        (new McpGrantService())->cleanup();
        $used = TableRegistry::getTableLocator()->get('McpTokens')->find()
            ->where(['kind' => 'refresh', 'used IS NOT' => null])
            ->count();
        $this->assertSame(1, $used);

        // The last used one is still accepted (its successor was never used); the superseded one is unknown.
        $this->refresh($clientId, (string)$first['refresh_token'], '+2 days +1 hour');
        $this->assertResponseOk();
        $this->refresh($clientId, (string)$tokens['refresh_token'], '+2 days +2 hours');
        $this->assertResponseCode(400);
        $this->assertLogMessageContains('info', 'MCP refresh refused: unknown.');
    }

    /**
     * A refresh request at a moment after now (the `used` column counts whole seconds).
     *
     * @param string $clientId Client.
     * @param string $refreshToken Refresh token.
     * @param string $at Relative time of the request.
     * @return array<string, mixed>
     */
    protected function refresh(string $clientId, string $refreshToken, string $at): array
    {
        DateTime::setTestNow(null);
        DateTime::setTestNow(new DateTime($at));
        try {
            return $this->tokenRequest([
                'grant_type' => 'refresh_token',
                'client_id' => $clientId,
                'refresh_token' => $refreshToken,
            ]);
        } finally {
            // The library dates the new access token by the real clock; check it by the same clock.
            DateTime::setTestNow(null);
        }
    }

    public function tearDown(): void
    {
        DateTime::setTestNow(null);
        parent::tearDown();
    }

    public function testUserMayGrantReadOnly(): void
    {
        $clientId = $this->registerClient();
        $this->login(USER_ADMIN);

        $this->consentPost($clientId, 'allow', ['scope' => 'read']);

        $this->assertResponseCode(302);
        $grant = TableRegistry::getTableLocator()->get('McpGrants')->find()->firstOrFail();
        $this->assertSame('read', $grant->scope);
    }

    public function testClientAskingForReadNeverGetsWrite(): void
    {
        $clientId = $this->registerClient();
        $this->login(USER_ADMIN);

        $this->get($this->authorizeUrl($clientId, ['scope' => 'read']));
        $this->assertResponseOk();
        $this->assertResponseNotContains('value="write"');

        $this->consentPost($clientId, 'allow', ['scope' => 'write'], ['scope' => 'read']);

        $this->assertResponseCode(302);
        $grant = TableRegistry::getTableLocator()->get('McpGrants')->find()->firstOrFail();
        $this->assertSame('read', $grant->scope);
    }

    public function testDenyRedirectsWithAccessDenied(): void
    {
        $clientId = $this->registerClient();
        $this->login(USER_ADMIN);

        $this->consentPost($clientId, 'deny');

        $this->assertResponseCode(302);
        $this->assertStringContainsString('error=access_denied', $this->_response->getHeaderLine('Location'));
        $this->assertSame(0, TableRegistry::getTableLocator()->get('McpGrants')->find()->count());
    }

    public function testPkceIsRequiredAndRedirectMustBeRegistered(): void
    {
        $clientId = $this->registerClient();
        $this->login(USER_ADMIN);

        // PKCE `plain` is refused on a page, nothing is redirected.
        $this->get($this->authorizeUrl($clientId, ['code_challenge_method' => 'plain']));
        $this->assertResponseOk();
        $this->assertResponseContains('S256');

        $this->get($this->authorizeUrl($clientId, ['redirect_uri' => 'https://evil.example/cb']));
        $this->assertResponseOk();
        $this->assertResponseContains('cannot be accepted');
    }

    public function testMissingClientIdIsNamed(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'redirect_uri' => self::REDIRECT,
            'code_challenge' => 'x',
            'code_challenge_method' => 'S256',
        ]));
        $this->assertResponseOk();
        $this->assertResponseContains('cannot be accepted');
        $this->assertResponseContains('client_id parameter is missing');

        $this->get($this->authorizeUrl($this->registerClient(), ['response_type' => 'token']));
        $this->assertResponseOk();
        $this->assertResponseContains('Only response_type=code is supported.');
    }

    public function testWrongVerifierGetsNoTokens(): void
    {
        $clientId = $this->registerClient();
        $this->login(USER_ADMIN);
        $this->consentPost($clientId, 'allow');
        parse_str((string)parse_url($this->_response->getHeaderLine('Location'), PHP_URL_QUERY), $query);

        $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => (string)$query['code'],
            'code_verifier' => str_repeat('a', 50),
        ]);

        $this->assertResponseCode(400);
    }

    public function testFailedRefreshIsLogged(): void
    {
        $this->setupLog(['warning']);
        $clientId = $this->registerClient();

        $this->tokenRequest([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => 'not-a-token',
        ]);

        $this->assertResponseCode(400);
        $this->assertLogMessageContains(
            'warning',
            'MCP token request failed: grant_type refresh_token, client ' . $clientId
                . ': invalid_grant (The refresh token is invalid.) Hint: Cannot decrypt the refresh token',
        );
    }

    public function testRegistrationRejectsBadRedirects(): void
    {
        foreach (['http://example.com/cb', 'https://claude.ai/cb#frag', 'javascript:alert(1)'] as $uri) {
            $this->register(['client_name' => 'x', 'redirect_uris' => [$uri]]);
            $this->assertResponseCode(400, $uri);
        }
        $this->register(['client_name' => 'Local', 'redirect_uris' => ['http://localhost:6274/cb']]);
        $this->assertResponseCode(201);
    }

    public function testRevokeEndsTheGrant(): void
    {
        $clientId = $this->registerClient();
        $this->login(USER_ADMIN);
        $this->consentPost($clientId, 'allow');
        parse_str((string)parse_url($this->_response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => (string)$query['code'],
            'code_verifier' => $this->verifier,
        ]);

        $this->_request = [];
        $this->post('/oauth/revoke', ['token' => (string)$tokens['access_token'], 'client_id' => $clientId]);
        $this->assertResponseOk();

        $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], (string)$tokens['access_token']);
        $this->assertResponseCode(401);
    }

    /**
     * Answer the consent page as the signed-in user.
     *
     * @param string $clientId Client.
     * @param string $decision `allow` or `deny`.
     * @param array<string, string> $data Other form data.
     * @param array<string, string> $query Parameters of the authorization request to change.
     * @return void
     */
    private function consentPost(string $clientId, string $decision, array $data = [], array $query = []): void
    {
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post($this->authorizeUrl($clientId, $query), ['decision' => $decision] + $data);
    }

    /**
     * @param string $userId User.
     * @return void
     */
    private function login(string $userId): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get($userId)]);
    }

    /**
     * @return string
     */
    private function registerClient(): string
    {
        $this->register(['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]]);
        $this->assertResponseCode(201);

        return (string)json_decode((string)$this->_response->getBody(), true)['client_id'];
    }

    /**
     * @param array<string, mixed> $metadata Client metadata.
     * @return void
     */
    private function register(array $metadata): void
    {
        $this->_request = [];
        $this->configRequest([
            'headers' => ['Content-Type' => 'application/json'],
            'input' => (string)json_encode($metadata),
        ]);
        $this->post('/oauth/register');
        $this->_request = [];
    }

    /**
     * @param string $clientId Client.
     * @param array<string, string> $override Parameters to change.
     * @return string
     */
    private function authorizeUrl(string $clientId, array $override = []): string
    {
        return '/oauth/authorize?' . http_build_query($override + [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'state' => 'st-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Post to the token endpoint, without a session.
     *
     * @param array<string, string> $data Form data.
     * @return array<string, mixed>
     */
    private function tokenRequest(array $data): array
    {
        $this->_request = [];
        $this->_session = [];
        $this->post('/oauth/token', $data);

        return (array)json_decode((string)$this->_response->getBody(), true);
    }

    /**
     * @param array<string, mixed> $message JSON-RPC message.
     * @param string $token Bearer token.
     * @return void
     */
    private function rpc(array $message, string $token): void
    {
        $this->_request = [];
        $this->_session = [];
        $this->configRequest([
            'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token],
            'input' => (string)json_encode($message),
        ]);
        $this->post('/mcp');
    }

    /**
     * @param string $token Bearer token.
     * @return array<string, mixed>
     */
    private function callWhoAmI(string $token): array
    {
        $this->rpc([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'whoami', 'arguments' => new stdClass()],
        ], $token);
        $this->assertResponseOk();
        $body = json_decode((string)$this->_response->getBody(), true);

        return (array)json_decode($body['result']['content'][0]['text'], true);
    }
}
