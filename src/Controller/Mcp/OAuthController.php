<?php
declare(strict_types=1);

namespace App\Controller\Mcp;

use App\Controller\AppController;
use App\Service\Exception\OAuthException;
use App\Service\OAuthService;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;

/**
 * OAuth 2.1 of the MCP server for programs: the dynamic registration of clients, the token endpoint and the
 * revocation (league/oauth2-server). The consent page is `OAuthConsentController`.
 */
class OAuthController extends AppController
{
    /**
     * Registration and tokens come from programs: no user, no form token.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        $this->Authentication->allowUnauthenticated(['register', 'token', 'revoke']);
        $this->FormProtection->setConfig('unlockedActions', ['register', 'token', 'revoke']);
    }

    /**
     * Access is checked by the OAuth requests and by `McpGrantService`
     * (only the user's own projects).
     *
     * @param \Cake\Event\EventInterface<\App\Controller\AppController> $event Event.
     * @return void
     * @throws \Cake\Http\Exception\NotFoundException When the MCP server or OAuth is off.
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authorization->skipAuthorization();
        if (!Configure::read('Mcp.enabled') || !OAuthService::isConfigured()) {
            throw new NotFoundException();
        }
    }

    /**
     * `POST /oauth/register`: dynamic client registration (RFC 7591).
     *
     * @return \Cake\Http\Response
     */
    public function register(): Response
    {
        $this->request->allowMethod('post');
        if (!$this->registrationAllowed()) {
            return $this->json(['error' => 'slow_down', 'error_description' => 'Too many registrations.'], 429);
        }
        $metadata = json_decode((string)$this->request->getBody(), true);
        if (!is_array($metadata)) {
            return $this->json(
                ['error' => 'invalid_client_metadata', 'error_description' => 'Body is not JSON.'],
                400,
            );
        }
        try {
            return $this->json((new OAuthService())->register($metadata), 201);
        } catch (OAuthException $e) {
            return $this->json($e->body(), $e->status);
        }
    }

    /**
     * `POST /oauth/token`: exchange a code or a refresh token.
     *
     * @return \Cake\Http\Response
     */
    public function token(): Response
    {
        $this->request->allowMethod('post');
        /** @var \Cake\Http\Response $response */
        $response = (new OAuthService())->token($this->request, $this->response);

        return $response->withHeader('Cache-Control', 'no-store');
    }

    /**
     * `POST /oauth/revoke`: revoke a token (RFC 7009). The answer is 200 also
     * for an unknown token.
     *
     * @return \Cake\Http\Response
     */
    public function revoke(): Response
    {
        $this->request->allowMethod('post');
        try {
            (new OAuthService())->revoke((array)$this->request->getData());
        } catch (OAuthException $e) {
            return $this->json($e->body(), $e->status);
        }

        return $this->response->withStatus(200)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Count a registration of the client address; false over
     * `Mcp.registerRateLimit` registrations an hour.
     *
     * @return bool
     */
    protected function registrationAllowed(): bool
    {
        $limit = (int)Configure::read('Mcp.registerRateLimit', 20);
        if ($limit <= 0) {
            return true;
        }
        $key = 'mcp_register_' . sha1((string)$this->request->clientIp()) . '_' . intdiv(time(), 3600);
        $count = (int)Cache::read($key);
        if ($count >= $limit) {
            return false;
        }
        Cache::write($key, $count + 1);

        return true;
    }

    /**
     * A JSON response.
     *
     * @param array<string, mixed> $body Body.
     * @param int $status HTTP status.
     * @return \Cake\Http\Response
     */
    protected function json(array $body, int $status = 200): Response
    {
        return $this->response
            ->withStatus($status)
            ->withType('application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withStringBody((string)json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
