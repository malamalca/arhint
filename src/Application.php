<?php
declare(strict_types=1);

namespace App;

use App\Command\HeartBeatCommand;
use App\Event\AppAIToolsEvents;
use App\Event\AppEvents;
use App\Event\CalendarAIToolsEvents;
use App\Event\CalendarEvents;
use App\Event\CalendarMcpEvents;
use App\Event\TasksEvents;
use App\Event\TasksMcpEvents;
use App\Middleware\McpCorsMiddleware;
use Authentication\AuthenticationService;
use Authentication\AuthenticationServiceInterface;
use Authentication\AuthenticationServiceProviderInterface;
use Authentication\Identifier\AbstractIdentifier;
use Authentication\Middleware\AuthenticationMiddleware;
use Authorization\AuthorizationService;
use Authorization\AuthorizationServiceInterface;
use Authorization\AuthorizationServiceProviderInterface;
use Authorization\Exception\MissingIdentityException;
use Authorization\Middleware\AuthorizationMiddleware;
use Authorization\Policy\OrmResolver;
use Cake\Console\CommandCollection;
use Cake\Core\Configure;
use Cake\Datasource\FactoryLocator;
use Cake\Error\Middleware\ErrorHandlerMiddleware;
use Cake\Event\EventManagerInterface;
use Cake\Http\BaseApplication;
use Cake\Http\Middleware\EncryptedCookieMiddleware;
use Cake\Http\Middleware\SessionCsrfProtectionMiddleware;
use Cake\Http\MiddlewareQueue;
use Cake\Http\ServerRequest;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\TableLocator;
use Cake\Routing\Middleware\AssetMiddleware;
use Cake\Routing\Middleware\RoutingMiddleware;
use Cake\Routing\Route\DashedRoute;
use Cake\Routing\RouteBuilder;
use Cake\Routing\Router;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Application setup class.
 *
 * This defines the bootstrapping logic and middleware layers you
 * want to use in your application.
 */
class Application extends BaseApplication implements
    AuthenticationServiceProviderInterface,
    AuthorizationServiceProviderInterface
{
    public const REMEMBERME_COOKIE_NAME = 'ARHINT';

    /**
     * Load all the application configuration and bootstrap logic.
     *
     * @return void
     */
    public function bootstrap(): void
    {
        // Call parent to load bootstrap from files.
        parent::bootstrap();

        if (PHP_SAPI !== 'cli') {
            // The bake plugin requires fallback table classes to work properly
            FactoryLocator::add('Table', (new TableLocator())->allowFallbackClass(false));
        }
    }

    /**
     * Build routes
     *
     * @param \Cake\Routing\RouteBuilder $routes Route builder
     * @return void
     */
    public function routes(RouteBuilder $routes): void
    {
        $routes->setRouteClass(DashedRoute::class);

        $routes->setExtensions(['json', 'aht', 'xml', 'pdf', 'txt', 'png']);

        $routes->scope('/', function (RouteBuilder $builder): void {
            $builder->connect('/', ['controller' => 'Pages', 'action' => 'dashboard']);

            // MCP server: JSON-RPC at /mcp, OAuth 2.1 and its metadata.
            $builder->connect('/mcp', ['prefix' => 'Mcp', 'controller' => 'Server', 'action' => 'handle']);
            $builder->connect(
                '/.well-known/oauth-protected-resource',
                ['prefix' => 'Mcp', 'controller' => 'WellKnown', 'action' => 'protectedResource'],
            );
            $builder->connect(
                '/.well-known/oauth-protected-resource/mcp',
                ['prefix' => 'Mcp', 'controller' => 'WellKnown', 'action' => 'protectedResource'],
            );
            $builder->connect(
                '/.well-known/oauth-authorization-server',
                ['prefix' => 'Mcp', 'controller' => 'WellKnown', 'action' => 'authorizationServer'],
            );
            $builder->connect('/oauth/register', ['prefix' => 'Mcp', 'controller' => 'OAuth', 'action' => 'register']);
            $builder->connect('/oauth/authorize', ['controller' => 'OAuthConsent', 'action' => 'consent']);
            $builder->connect('/oauth/token', ['prefix' => 'Mcp', 'controller' => 'OAuth', 'action' => 'token']);
            $builder->connect('/oauth/revoke', ['prefix' => 'Mcp', 'controller' => 'OAuth', 'action' => 'revoke']);

            $builder->connect('/calendar/events', [
                'controller' => 'Events', 'action' => 'index', 'legacyCalendar' => true,
            ]);
            $builder->connect('/calendar/events/{action}/*', ['controller' => 'Events', 'legacyCalendar' => true])
                ->setPatterns(['action' => 'index|view|edit|delete']);

            $builder->fallbacks();
        });
    }

    /**
     * Setup the middleware queue your application will use.
     *
     * @param \Cake\Http\MiddlewareQueue $middlewareQueue The middleware queue to setup.
     * @return \Cake\Http\MiddlewareQueue The updated middleware queue.
     */
    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        $authorizationMiddleware = new AuthorizationMiddleware($this, [
            'unauthorizedHandler' => [
                'className' => 'Authorization.Redirect',
                'url' => $this->getLoginPath(),
                'queryParam' => 'redirect',
                'exceptions' => [
                    MissingIdentityException::class,
                ],
            ],
            'identityDecorator' => function ($auth, $user) {
                return $user->setAuthorization($auth);
            },
        ]);

        $csrf = new SessionCsrfProtectionMiddleware();
        $csrf->skipCheckCallback(function ($request) {
            if ($this->isApiRequest($request) || $this->isMcpProgramRequest($request)) {
                return true;
            }

            return $this->checkParams($request->getAttribute('params'), [
                ['controller' => 'ProjectsWorkhours', 'action' => 'import'],
                ['controller' => 'Projects', 'action' => 'linkEmail'],
                ['controller' => ['Invoices', 'Documents'], 'action' => 'edit', $request->hasHeader('Lil-Scan')],
                [
                    'plugin' => null,
                    'controller' => 'Tasks',
                    'action' => 'edit',
                    $request->getHeaderLine('Content-Type') === 'application/json',
                ],
                [
                    'plugin' => 'Projects',
                    'controller' => 'ProjectsLogs',
                    'action' => 'edit',
                    $request->getHeaderLine('Content-Type') === 'application/json',
                ],
                [
                    'plugin' => 'Projects',
                    'controller' => 'ProjectsTasks',
                    'action' => 'edit',
                    $request->getHeaderLine('Content-Type') === 'application/json',
                ],
                // One-click unsubscribe of mail clients (RFC 8058) and notifications of e-mail providers.
                ['plugin' => 'Marketing', 'controller' => 'Track', 'action' => 'unsubscribe'],
                ['plugin' => 'Marketing', 'controller' => 'Webhooks', 'action' => 'receive'],
                // The DSM task uses a company-scoped token and never authenticates via browser cookies.
                ['plugin' => 'Cde', 'controller' => 'Sync', 'action' => 'exchange'],
            ]);
        });

        $middlewareQueue
        // Catch any exceptions in the lower layers,
        // and make an error page/response
        ->add(new ErrorHandlerMiddleware(Configure::read('Error')))

        // CORS of the MCP server for browser clients, before routing so a preflight needs no route.
        ->add(new McpCorsMiddleware())

        // Handle plugin/theme assets like CakePHP normally does.
        ->add(new AssetMiddleware([
            'cacheTime' => Configure::read('Asset.cacheTime'),
        ]))

        // Add routing middleware.
        // If you have a large number of routes connected, turning on routes
        // caching in production could improve performance. For that when
        // creating the middleware instance specify the cache config name by
        // using it's second constructor argument:
        // `new RoutingMiddleware($this, '_cake_routes_')`
        ->add(new RoutingMiddleware($this))

        ->add($csrf)
        ->add(new EncryptedCookieMiddleware([self::REMEMBERME_COOKIE_NAME], Configure::read('Security.cookieKey')))
        ->add(new AuthenticationMiddleware($this))
        ->add(function (
            ServerRequestInterface $request,
            RequestHandlerInterface $handler,
        ) use ($authorizationMiddleware): ResponseInterface {
            // REST API controllers check access themselves and answer with JSON
            if ($this->isApiRequest($request)) {
                return $handler->handle($request);
            }

            return $authorizationMiddleware->process($request, $handler);
        });

        return $middlewareQueue;
    }

    /**
     * Register custom event listeners here
     *
     * @param \Cake\Event\EventManagerInterface $eventManager
     * @return \Cake\Event\EventManagerInterface
     * @link https://book.cakephp.org/5/en/core-libraries/events.html#registering-listeners
     */
    public function events(EventManagerInterface $eventManager): EventManagerInterface
    {
        $eventManager->on(new AppEvents());
        $eventManager->on(new AppAIToolsEvents());
        $eventManager->on(new TasksEvents());
        $eventManager->on(new TasksMcpEvents());
        $eventManager->on(new CalendarEvents());
        $eventManager->on(new CalendarAIToolsEvents());
        $eventManager->on(new CalendarMcpEvents());

        return $eventManager;
    }

    /**
     * Returns a service provider instance.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request
     * @return \Authentication\AuthenticationServiceInterface
     */
    public function getAuthenticationService(ServerRequestInterface $request): AuthenticationServiceInterface
    {
        // REST API: stateless HTTP Basic, no redirects, no session or cookies
        if ($this->isApiRequest($request)) {
            $service = new AuthenticationService();
            $service->loadAuthenticator('Authentication.HttpBasic', [
                'realm' => 'arhint',
                'fields' => [
                    AbstractIdentifier::CREDENTIAL_USERNAME => 'username',
                    AbstractIdentifier::CREDENTIAL_PASSWORD => 'passwd',
                ],
            ]);

            return $service;
        }

        $service = new AuthenticationService([
            'unauthenticatedRedirect' => $this->getLoginPath(),
            'loginUrl' => $this->getLoginPath(),
            'queryParam' => 'redirect',
        ]);

        $fields = [
            AbstractIdentifier::CREDENTIAL_USERNAME => 'username',
            AbstractIdentifier::CREDENTIAL_PASSWORD => 'passwd',
        ];

        $service->loadAuthenticator('Authentication.Form', [
            'fields' => $fields,
            'loginUrl' => [$this->getLoginPath()],
        ]);

        $service->loadAuthenticator('Authentication.Session');

        $service->loadAuthenticator('Authentication.Cookie', [
            'fields' => $fields,
            'cookie' => [
                'name' => self::REMEMBERME_COOKIE_NAME,
                'expires' => (new DateTime())->addDays(30)->toDateTimeString(),
            ],
        ]);

        if (
            $this->checkParams($request->getAttribute('params'), [
                ['controller' => 'Projects', 'action' => 'view', '_ext' => 'txt'],
            ['controller' => 'Projects', 'action' => 'index', '_ext' => ['txt', 'json', 'xml']],
            ['controller' => 'Projects', 'action' => 'view', '_ext' => 'xml'],

            ['controller' => 'Calendars', 'action' => 'view'],
            ['controller' => 'ProjectsWorkhours', 'action' => 'import'],
            ['controller' => 'ProjectsMilestones', 'action' => 'index'],
            ['controller' => 'ProjectsTasks', 'action' => 'edit'],
            ['controller' => 'ProjectsLogs', 'action' => 'edit'],
            ['controller' => ['Invoices', 'Documents'], 'action' => 'edit'],
            ['plugin' => null, 'controller' => 'Tasks', 'action' => 'edit'],
            ['plugin' => null, 'controller' => 'TasksFolders', 'action' => 'index'],
            ])
        ) {
            $service->loadAuthenticator('Authentication.HttpBasic', ['realm' => 'intranet', 'fields' => $fields]);
        }

        return $service;
    }

    /**
     * Returns a service provider instance.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request
     * @return \Authorization\AuthorizationServiceInterface
     */
    public function getAuthorizationService(ServerRequestInterface $request): AuthorizationServiceInterface
    {
        $ormResolver = new OrmResolver();

        return new AuthorizationService($ormResolver);
    }

    /**
     * Setup console actions
     *
     * @param \Cake\Console\CommandCollection $commands Commands
     * @return \Cake\Console\CommandCollection
     */
    public function console(CommandCollection $commands): CommandCollection
    {
        parent::console($commands);

        $commands->add('hourly', HeartBeatCommand::class);

        return $commands;
    }

    /**
     * Validate groups of param values
     *
     * @param array<array-key, mixed> $params Array of passed params (request); there is an OR condition
     * @param array<array-key, mixed> $checkList Checklist array
     * @return bool
     */
    private function checkParams(array $params, array $checkList): bool
    {
        $result = true;
        foreach ($checkList as $conditions) {
            foreach ($conditions as $paramName => $paramValue) {
                if (is_numeric($paramName) && !$paramValue) {
                    $result = false;
                    break;
                }
                if (is_numeric($paramName)) {
                    continue;
                }

                if (!array_key_exists($paramName, $params)) {
                    $result = false;
                    break;
                }

                if (is_array($paramValue) && !in_array($params[$paramName], $paramValue, true)) {
                    $result = false;
                    break;
                }

                if (!is_array($paramValue) && $params[$paramName] !== $paramValue) {
                    $result = false;
                    break;
                }
            }

            if ($result === true) {
                return true;
            }
            $result = true;
        }

        return false;
    }

    /**
     * Returns login path
     *
     * @return string
     */
    private function getLoginPath(): string
    {
        return Router::url('/users/login');
    }

    /**
     * Whether the request targets an endpoint of the MCP server used by programs (`/mcp`,
     * `/oauth/register`, `/oauth/token`, `/oauth/revoke`): no session and no CSRF, a bearer token or the
     * OAuth request is the credential. The consent page `/oauth/authorize` is a normal page with CSRF.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @return bool
     */
    private function isMcpProgramRequest(ServerRequestInterface $request): bool
    {
        return $request instanceof ServerRequest
            && $request->getParam('prefix') === 'Mcp'
            && in_array($request->getParam('action'), ['handle', 'register', 'token', 'revoke'], true);
    }

    /**
     * Whether the request targets the REST API (`Api` routing prefix).
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @return bool
     */
    private function isApiRequest(ServerRequestInterface $request): bool
    {
        return $request instanceof ServerRequest && $request->getParam('prefix') === 'Api';
    }
}
