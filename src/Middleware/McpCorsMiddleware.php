<?php
declare(strict_types=1);

namespace App\Middleware;

use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\Routing\Router;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * CORS of the MCP server for MCP clients that run in a browser
 * (MCP Inspector): `/mcp`, the OAuth metadata and the program endpoints of
 * OAuth. Only an origin of `Mcp.allowedOrigins` or the application itself
 * gets the headers; any other origin gets none, so the browser keeps the
 * answer from it. The consent page `/oauth/authorize` is a normal page and
 * has no CORS. No credentials (cookies) are allowed: the bearer token is the
 * credential.
 */
class McpCorsMiddleware implements MiddlewareInterface
{
    /**
     * Paths with CORS.
     */
    public const PATHS = [
        '/mcp',
        '/.well-known/oauth-protected-resource',
        '/.well-known/oauth-protected-resource/mcp',
        '/.well-known/oauth-authorization-server',
        '/oauth/register',
        '/oauth/token',
        '/oauth/revoke',
    ];

    /**
     * Request headers a client may send.
     */
    protected const ALLOW_HEADERS = 'Authorization, Content-Type, Accept, Mcp-Protocol-Version, Mcp-Session-Id, '
        . 'Last-Event-ID';

    /**
     * Response headers a client may read.
     */
    protected const EXPOSE_HEADERS = 'WWW-Authenticate, Mcp-Session-Id, Retry-After';

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param \Psr\Http\Server\RequestHandlerInterface $handler Handler.
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = rtrim($request->getHeaderLine('Origin'), '/');
        if (
            !Configure::read('Mcp.enabled')
            || $origin === ''
            || !in_array(rtrim($request->getUri()->getPath(), '/'), self::PATHS, true)
            || !self::isAllowed($origin)
        ) {
            return $handler->handle($request);
        }

        if ($request->getMethod() === 'OPTIONS' && $request->hasHeader('Access-Control-Request-Method')) {
            return (new Response())
                ->withStatus(204)
                ->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', self::ALLOW_HEADERS)
                ->withHeader('Access-Control-Max-Age', '600')
                ->withHeader('Vary', 'Origin');
        }

        return $handler->handle($request)
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Expose-Headers', self::EXPOSE_HEADERS)
            ->withAddedHeader('Vary', 'Origin');
    }

    /**
     * Whether an origin may call the MCP server from a browser: one of
     * `Mcp.allowedOrigins` or the application itself.
     *
     * @param string $origin Origin without a trailing slash.
     * @return bool
     */
    public static function isAllowed(string $origin): bool
    {
        $allowed = array_map(
            fn($value): string => rtrim((string)$value, '/'),
            (array)Configure::read('Mcp.allowedOrigins', []),
        );
        $allowed[] = rtrim(Router::fullBaseUrl(), '/');

        return in_array($origin, $allowed, true);
    }
}
