<?php
declare(strict_types=1);

namespace App\Service;

use App\Lib\OAuth\BearerResponse;
use App\Lib\OAuth\Entity\GrantSubject;
use App\Lib\OAuth\Repository\AccessTokenRepository;
use App\Lib\OAuth\Repository\AuthCodeRepository;
use App\Lib\OAuth\Repository\ClientRepository;
use App\Lib\OAuth\Repository\RefreshTokenRepository;
use App\Lib\OAuth\Repository\ScopeRepository;
use App\Lib\OAuth\Repository\TokenStore;
use App\Lib\OAuth\TokenInspector;
use App\Model\Entity\McpGrant;
use App\Model\Entity\User;
use App\Service\Exception\OAuthException;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateInterval;
use Defuse\Crypto\Exception\BadFormatException;
use Defuse\Crypto\Key;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\OAuth2\Server\ResourceServer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * OAuth 2.1 of the MCP server on
 * league/oauth2-server: authorization code with PKCE (S256 only) and refresh
 * tokens with rotation. Public clients only (no secrets).
 *
 * What the library does not cover is here: the dynamic client registration
 * (RFC 7591, every MCP client may register, O-MCP1) and the metadata of the
 * authorization server and of the protected resource (RFC 8414, RFC 9728).
 *
 * The "user" of the library is the MCP grant (`GrantSubject`): the consent
 * page creates the grant, and its id is the subject of
 * every token. The keys are `Mcp.oauth.*`; without them OAuth is off and only
 * personal tokens work.
 */
class OAuthService
{
    use LocatorAwareTrait;

    /**
     * Most redirect URIs of one client.
     */
    protected const MAX_REDIRECTS = 10;

    /**
     * @param \App\Service\McpGrantService $grants Grants.
     */
    public function __construct(protected McpGrantService $grants = new McpGrantService())
    {
    }

    /**
     * Whether the keys of OAuth are configured.
     *
     * @return bool
     */
    public static function isConfigured(): bool
    {
        return (string)Configure::read('Mcp.oauth.privateKey') !== ''
            && (string)Configure::read('Mcp.oauth.publicKey') !== ''
            && (string)Configure::read('Mcp.oauth.encryptionKey') !== '';
    }

    /**
     * The authorization server with the code and refresh grants.
     *
     * @return \League\OAuth2\Server\AuthorizationServer
     */
    public function authorizationServer(): AuthorizationServer
    {
        $server = new AuthorizationServer(
            new ClientRepository(),
            new AccessTokenRepository(),
            new ScopeRepository(),
            new CryptKey((string)Configure::read('Mcp.oauth.privateKey')),
            self::encryptionKey(),
            new BearerResponse(),
        );
        $server->setDefaultScope(McpGrant::SCOPE_WRITE);
        $access = new DateInterval('PT' . max(60, (int)Configure::read('Mcp.accessTtl', 3600)) . 'S');
        $refresh = new DateInterval('P' . max(1, (int)Configure::read('Mcp.grantDays', 90)) . 'D');

        $code = new AuthCodeGrant(
            new AuthCodeRepository(),
            new RefreshTokenRepository(),
            new DateInterval('PT' . max(10, (int)Configure::read('Mcp.codeTtl', 60)) . 'S'),
        );
        $code->setRefreshTokenTTL($refresh);
        $server->enableGrantType($code, $access);

        $rotate = new RefreshTokenGrant(new RefreshTokenRepository());
        $rotate->setRefreshTokenTTL($refresh);
        $server->enableGrantType($rotate, $access);

        return $server;
    }

    /**
     * The resource server that checks access tokens of `/mcp`.
     *
     * @return \League\OAuth2\Server\ResourceServer
     */
    public function resourceServer(): ResourceServer
    {
        return new ResourceServer(
            new AccessTokenRepository(),
            new CryptKey((string)Configure::read('Mcp.oauth.publicKey')),
        );
    }

    /**
     * The grant of an OAuth access token in the request, or null.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request with `Authorization: Bearer …`.
     * @return string|null Grant id.
     */
    public function grantOfRequest(ServerRequestInterface $request): ?string
    {
        if (!self::isConfigured()) {
            return null;
        }
        try {
            $grantId = $this->resourceServer()->validateAuthenticatedRequest($request)->getAttribute('oauth_user_id');
        } catch (OAuthServerException) {
            return null;
        }

        return is_string($grantId) && $grantId !== '' ? $grantId : null;
    }

    /**
     * A checked authorization request. PKCE is required with S256; `plain`
     * is refused even though the library knows it. Requested scopes other
     * than `read` and `write` are ignored (the user chooses the scope).
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request of `/oauth/authorize`.
     * @return \League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface
     * @throws \League\OAuth2\Server\Exception\OAuthServerException When the request is not acceptable.
     */
    public function authorizationRequest(ServerRequestInterface $request): AuthorizationRequestInterface
    {
        $query = $request->getQueryParams();
        // The library reports both of these as an unsupported grant type; say what is actually missing.
        if (isset($query['response_type']) && $query['response_type'] !== 'code') {
            throw OAuthServerException::invalidRequest('response_type', 'Only response_type=code is supported.');
        }
        if (isset($query['response_type']) && trim((string)($query['client_id'] ?? '')) === '') {
            throw OAuthServerException::invalidRequest(
                'client_id',
                'The client_id parameter is missing: the AI application did not register with this server '
                . '(/oauth/register). An assistant that runs in the cloud cannot reach a local address such as '
                . 'localhost; connect it to a public address of this server.',
            );
        }
        $scopes = array_intersect(explode(' ', (string)($query['scope'] ?? '')), McpGrant::SCOPES);
        unset($query['scope']);
        if ($scopes !== []) {
            $query['scope'] = implode(' ', $scopes);
        }
        $authRequest = $this->authorizationServer()->validateAuthorizationRequest($request->withQueryParams($query));
        if ($authRequest->getCodeChallengeMethod() !== 'S256') {
            throw OAuthServerException::invalidRequest('code_challenge_method', 'PKCE with S256 is required.');
        }

        return $authRequest;
    }

    /**
     * The widest scope the client asked for: `read` when it asked only for `read`, otherwise `write` (a client
     * that names no scope gets the default, `write`). The user may grant less, never more.
     *
     * @param \League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface $authRequest Checked request.
     * @return string
     */
    public static function requestedScope(AuthorizationRequestInterface $authRequest): string
    {
        $scopes = array_map(fn($scope): string => $scope->getIdentifier(), $authRequest->getScopes());

        return $scopes === [McpGrant::SCOPE_READ] ? McpGrant::SCOPE_READ : McpGrant::SCOPE_WRITE;
    }

    /**
     * The user consented: create the grant with the scope they chose and redirect to the client with the code.
     *
     * @param \League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface $authRequest Checked request.
     * @param \App\Model\Entity\User $user User on the consent page.
     * @param \Psr\Http\Message\ResponseInterface $response Response to fill.
     * @param string|null $scope Scope chosen by the user; null for the scope the client asked for. Never wider
     *   than what the client asked for.
     * @return \Psr\Http\Message\ResponseInterface Redirect to the client.
     * @throws \App\Service\Exception\McpGrantException When the grant is refused.
     */
    public function approve(
        AuthorizationRequestInterface $authRequest,
        User $user,
        ResponseInterface $response,
        ?string $scope = null,
    ): ResponseInterface {
        $requested = self::requestedScope($authRequest);
        if ($scope === null || $requested === McpGrant::SCOPE_READ) {
            $scope = $requested;
        }
        $client = $authRequest->getClient();
        $grant = $this->grants->create($user, $client->getName(), $client->getIdentifier(), $scope);
        $this->fetchTable('McpClients')->updateAll(['last_used' => new DateTime()], ['id' => $client->getIdentifier()]);
        $authRequest->setUser(new GrantSubject((string)$grant->id));
        $authRequest->setAuthorizationApproved(true);

        return $this->authorizationServer()->completeAuthorizationRequest($authRequest, $response);
    }

    /**
     * The user refused: redirect to the client with `access_denied`.
     *
     * @param \League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface $authRequest Checked request.
     * @param \Psr\Http\Message\ResponseInterface $response Response to fill.
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function deny(AuthorizationRequestInterface $authRequest, ResponseInterface $response): ResponseInterface
    {
        // The library needs a subject even for a refusal; no grant is created.
        $authRequest->setUser(new GrantSubject('denied'));
        $authRequest->setAuthorizationApproved(false);
        try {
            return $this->authorizationServer()->completeAuthorizationRequest($authRequest, $response);
        } catch (OAuthServerException $e) {
            return $e->generateHttpResponse($response);
        }
    }

    /**
     * The token endpoint: exchange a code or a refresh token.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param \Psr\Http\Message\ResponseInterface $response Response to fill.
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function token(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            return $this->authorizationServer()->respondToAccessTokenRequest($request, $response);
        } catch (OAuthServerException $e) {
            // A failed exchange makes the client start the connection again; record why (never the token itself).
            $data = (array)$request->getParsedBody();
            Log::warning(sprintf(
                'MCP token request failed: grant_type %s, client %s: %s (%s)%s',
                substr(preg_replace('/[^\w:.-]/', '', (string)($data['grant_type'] ?? '-')) ?? '', 0, 40) ?: '-',
                substr(preg_replace('/[^\w-]/', '', (string)($data['client_id'] ?? '-')) ?? '', 0, 40) ?: '-',
                $e->getErrorType(),
                $e->getMessage(),
                $e->getHint() !== null ? ' Hint: ' . $e->getHint() : '',
            ));

            return $e->generateHttpResponse($response);
        }
    }

    /**
     * Revoke a token (RFC 7009): an access or refresh token of
     * the client, or a personal token. Revocation ends the whole grant (the
     * connection), so neither the access nor the refresh tokens of it work
     * any more. A token that is unknown, expired or issued to another client
     * changes nothing and is not reported (RFC 7009 §2.2).
     *
     * @param array<string, mixed> $data Form data: `token`, `token_type_hint`, `client_id`.
     * @return void
     * @throws \App\Service\Exception\OAuthException Without a token or a known client.
     */
    public function revoke(array $data): void
    {
        $token = trim((string)($data['token'] ?? ''));
        if ($token === '') {
            throw new OAuthException('invalid_request', 'Missing token.');
        }
        if (str_starts_with($token, McpGrantService::TOKEN_PREFIX)) {
            $access = $this->grants->authenticate($token);
            if ($access !== null) {
                $this->grants->revoke($access->grant, 'client_revoke');
            }

            return;
        }
        $clientId = (string)($data['client_id'] ?? '');
        if ($clientId === '' || (new ClientRepository())->getClientEntity($clientId) === null) {
            throw new OAuthException('invalid_client', 'Unknown client.', 401);
        }
        if (!self::isConfigured()) {
            return;
        }
        $inspector = new TokenInspector($this->resourceServer(), self::encryptionKey());
        $readers = [$inspector->accessToken(...), $inspector->refreshToken(...)];
        if (($data['token_type_hint'] ?? null) === 'refresh_token') {
            $readers = array_reverse($readers);
        }
        $subject = null;
        foreach ($readers as $read) {
            $subject = $read($token);
            if ($subject !== null) {
                break;
            }
        }
        if ($subject === null || $subject['client'] !== $clientId) {
            return;
        }
        $grant = (new TokenStore($this->grants))->grant($subject['grant']);
        if ($grant !== null && $grant->client_id === $clientId) {
            $this->grants->revoke($grant, 'client_revoke');
        }
    }

    /**
     * Register a client (RFC 7591). Every MCP client may register (O-MCP1);
     * the consent page shows the name it gave itself as not verified.
     *
     * @param array<string, mixed> $metadata Client metadata as sent.
     * @return array<string, mixed> Registration response.
     * @throws \App\Service\Exception\OAuthException When the metadata is not acceptable.
     */
    public function register(array $metadata): array
    {
        $uris = $metadata['redirect_uris'] ?? null;
        if (!is_array($uris) || $uris === [] || count($uris) > self::MAX_REDIRECTS || !array_is_list($uris)) {
            throw new OAuthException('invalid_redirect_uri', 'redirect_uris must be a list of 1 to 10 URIs.');
        }
        foreach ($uris as $uri) {
            if (!is_string($uri) || !self::isAcceptableRedirect($uri)) {
                throw new OAuthException(
                    'invalid_redirect_uri',
                    'Every redirect URI must be https, or http on localhost, without a fragment.',
                );
            }
        }
        if (($metadata['token_endpoint_auth_method'] ?? 'none') !== 'none') {
            throw new OAuthException(
                'invalid_client_metadata',
                'Only public clients are supported (token_endpoint_auth_method "none").',
            );
        }
        $grantTypes = $metadata['grant_types'] ?? ClientRepository::GRANT_TYPES;
        if (!is_array($grantTypes) || array_diff($grantTypes, ClientRepository::GRANT_TYPES) !== []) {
            throw new OAuthException(
                'invalid_client_metadata',
                'Supported grant types: authorization_code, refresh_token.',
            );
        }
        $responseTypes = $metadata['response_types'] ?? ['code'];
        if (!is_array($responseTypes) || array_diff($responseTypes, ['code']) !== []) {
            throw new OAuthException('invalid_client_metadata', 'The only supported response type is "code".');
        }
        $name = is_string($metadata['client_name'] ?? null) ? trim($metadata['client_name']) : '';
        $name = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name)), 0, 200);

        /** @var \App\Model\Table\McpClientsTable $clients */
        $clients = $this->fetchTable('McpClients');
        $client = $clients->newEmptyEntity();
        $client->patch([
            'name' => $name !== '' ? $name : 'MCP',
            'redirect_uris' => array_values(array_map('strval', $uris)),
        ], ['guard' => false]);
        $clients->saveOrFail($client);

        return [
            'client_id' => (string)$client->id,
            'client_id_issued_at' => $client->created->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'token_endpoint_auth_method' => 'none',
            'grant_types' => array_values($grantTypes),
            'response_types' => ['code'],
        ];
    }

    /**
     * Whether a redirect URI may be registered: absolute `https`, or `http` on
     * a loopback host (local clients), without a fragment.
     *
     * @param string $uri URI.
     * @return bool
     */
    public static function isAcceptableRedirect(string $uri): bool
    {
        if (strlen($uri) > 2000 || preg_match('/[\x00-\x20\x7F]/', $uri) === 1) {
            return false;
        }
        $parts = parse_url($uri);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));

        return $scheme === 'https'
            || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true));
    }

    /**
     * Metadata of the authorization server (RFC 8414).
     *
     * @param string $base Base URL without a trailing slash.
     * @return array<string, mixed>
     */
    public static function serverMetadata(string $base): array
    {
        return [
            'issuer' => $base,
            'authorization_endpoint' => $base . '/oauth/authorize',
            'token_endpoint' => $base . '/oauth/token',
            'registration_endpoint' => $base . '/oauth/register',
            'revocation_endpoint' => $base . '/oauth/revoke',
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'response_types_supported' => ['code'],
            'grant_types_supported' => ClientRepository::GRANT_TYPES,
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => McpGrant::SCOPES,
        ];
    }

    /**
     * Metadata of the protected resource `/mcp` (RFC 9728).
     *
     * @param string $base Base URL without a trailing slash.
     * @return array<string, mixed>
     */
    public static function resourceMetadata(string $base): array
    {
        return [
            'resource' => $base . '/mcp',
            'authorization_servers' => [$base],
            'scopes_supported' => McpGrant::SCOPES,
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'arhint',
        ];
    }

    /**
     * The encryption key of codes and refresh tokens: a key from
     * `vendor/bin/generate-defuse-key`, else the text as a password.
     *
     * @return \Defuse\Crypto\Key|string
     */
    protected static function encryptionKey(): Key|string
    {
        $key = (string)Configure::read('Mcp.oauth.encryptionKey');
        try {
            return Key::loadFromAsciiSafeString($key);
        } catch (BadFormatException) {
            return $key;
        }
    }
}
