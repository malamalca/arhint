<?php
declare(strict_types=1);

namespace App\Controller\Mcp;

use App\Controller\AppController;
use App\Service\OAuthService;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Routing\Router;

/**
 * OAuth metadata of the MCP server: the protected resource (RFC 9728) and
 * the authorization server (RFC 8414). Public documents.
 */
class WellKnownController extends AppController
{
    /**
     * Public: no user, no form.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        $this->Authentication->allowUnauthenticated(['protectedResource', 'authorizationServer']);
    }

    /**
     * Nothing to authorize.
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
     * `/.well-known/oauth-protected-resource` (also with the path `/mcp`).
     *
     * @return \Cake\Http\Response
     */
    public function protectedResource(): Response
    {
        return $this->document(OAuthService::resourceMetadata($this->base()));
    }

    /**
     * `/.well-known/oauth-authorization-server`.
     *
     * @return \Cake\Http\Response
     */
    public function authorizationServer(): Response
    {
        return $this->document(OAuthService::serverMetadata($this->base()));
    }

    /**
     * Base URL of the application.
     *
     * @return string
     * @throws \Cake\Http\Exception\NotFoundException When the MCP server or OAuth is off.
     */
    protected function base(): string
    {
        if (!Configure::read('Mcp.enabled') || !OAuthService::isConfigured()) {
            throw new NotFoundException();
        }

        return rtrim(Router::fullBaseUrl(), '/');
    }

    /**
     * A JSON document readable from any origin.
     *
     * @param array<string, mixed> $body Body.
     * @return \Cake\Http\Response
     */
    protected function document(array $body): Response
    {
        return $this->response
            ->withType('application/json')
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Cache-Control', 'public, max-age=3600')
            ->withStringBody((string)json_encode($body, JSON_UNESCAPED_SLASHES));
    }
}
