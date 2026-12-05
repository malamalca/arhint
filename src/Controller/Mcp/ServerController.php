<?php
declare(strict_types=1);

namespace App\Controller\Mcp;

use App\Controller\AppController;
use App\Mcp\McpContext;
use App\Mcp\Server;
use App\Middleware\McpCorsMiddleware;
use App\Service\McpAccess;
use App\Service\McpGrantService;
use App\Service\OAuthService;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Routing\Router;

/**
 * The MCP endpoint `POST /mcp`: JSON-RPC
 * 2.0 messages, authenticated by a bearer token — an OAuth access token
 * (league/oauth2-server) or a personal token. The token names one grant
 * and so one user; the session of the browser plays no part.
 */
class ServerController extends AppController
{
    /**
     * No signed-in user and no form token: the bearer token is the credential.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        $this->Authentication->allowUnauthenticated(['handle']);
        $this->FormProtection->setConfig('unlockedActions', ['handle']);
    }

    /**
     * Tools reach data only through the grant of the token (McpContext).
     *
     * @param \Cake\Event\EventInterface<\App\Controller\AppController> $event Event.
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authorization->skipAuthorization();
        $this->autoRender = false;
    }

    /**
     * Handle one MCP request.
     *
     * @return \Cake\Http\Response
     * @throws \Cake\Http\Exception\NotFoundException When the MCP server is off.
     */
    public function handle(): Response
    {
        if (!Configure::read('Mcp.enabled')) {
            throw new NotFoundException();
        }
        if (!$this->request->is('post')) {
            // No server-to-client stream: GET and DELETE are answered as the specification allows.
            return $this->rpcError(405, -32600, 'Use POST with a JSON-RPC message.')->withHeader('Allow', 'POST');
        }
        if (!$this->originAllowed()) {
            return $this->rpcError(403, -32600, 'Origin not allowed.');
        }
        $access = $this->access();
        if ($access === null) {
            $base = rtrim(Router::fullBaseUrl(), '/');

            return $this->rpcError(401, -32001, 'Missing or invalid token.')->withHeader(
                'WWW-Authenticate',
                sprintf('Bearer resource_metadata="%s/.well-known/oauth-protected-resource"', $base),
            );
        }
        if (!$this->withinRate((string)$access->grant->id)) {
            return $this->rpcError(429, -32000, 'Too many requests; try again in a minute.')
                ->withHeader('Retry-After', '60');
        }

        $payload = json_decode((string)$this->request->getBody(), true);
        if (!is_array($payload)) {
            return $this->rpcError(400, -32700, 'Request body is not valid JSON.');
        }
        $server = new Server();
        $context = new McpContext($access);
        // A batch comes only from clients of protocol 2025-03-26 and older.
        $isBatch = array_is_list($payload) && $payload !== [];
        $responses = [];
        foreach ($isBatch ? $payload : [$payload] as $message) {
            if (!is_array($message)) {
                $responses[] = ['jsonrpc' => '2.0', 'id' => null, 'error' => [
                    'code' => -32600,
                    'message' => 'Invalid JSON-RPC message.',
                ]];
                continue;
            }
            $response = $server->handle($message, $context);
            if ($response !== null) {
                $responses[] = $response;
            }
        }
        if ($responses === []) {
            return $this->response->withStatus(202);
        }

        return $this->json($isBatch ? $responses : $responses[0]);
    }

    /**
     * The access of the bearer token of the request.
     *
     * @return \App\Service\McpAccess|null
     */
    protected function access(): ?McpAccess
    {
        $header = $this->request->getHeaderLine('Authorization');
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $match) !== 1) {
            return null;
        }
        $grants = new McpGrantService();
        if (str_starts_with($match[1], McpGrantService::TOKEN_PREFIX)) {
            return $grants->authenticate($match[1]);
        }
        $grantId = (new OAuthService($grants))->grantOfRequest($this->request);

        return $grantId === null ? null : $grants->accessOf($grantId);
    }

    /**
     * Refuse browser requests from other origins (DNS rebinding). MCP clients
     * send no `Origin`.
     *
     * @return bool
     */
    protected function originAllowed(): bool
    {
        $origin = $this->request->getHeaderLine('Origin');
        if ($origin === '') {
            return true;
        }

        return McpCorsMiddleware::isAllowed(rtrim($origin, '/'));
    }

    /**
     * Count a request of a grant; false over `Mcp.rateLimit` requests a minute.
     *
     * @param string $grantId Grant.
     * @return bool
     */
    protected function withinRate(string $grantId): bool
    {
        $limit = (int)Configure::read('Mcp.rateLimit', 120);
        if ($limit <= 0) {
            return true;
        }
        $key = 'mcp_rate_' . str_replace('-', '', $grantId) . '_' . intdiv(time(), 60);
        $count = (int)Cache::read($key);
        if ($count >= $limit) {
            return false;
        }
        Cache::write($key, $count + 1);

        return true;
    }

    /**
     * A JSON-RPC error with an HTTP status.
     *
     * @param int $status HTTP status.
     * @param int $code JSON-RPC code.
     * @param string $message Message.
     * @return \Cake\Http\Response
     */
    protected function rpcError(int $status, int $code, string $message): Response
    {
        $body = ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]];

        return $this->json($body, $status);
    }

    /**
     * A JSON response.
     *
     * @param array<mixed> $body Body.
     * @param int $status HTTP status.
     * @return \Cake\Http\Response
     */
    protected function json(array $body, int $status = 200): Response
    {
        return $this->response
            ->withStatus($status)
            ->withType('application/json')
            ->withStringBody((string)json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
