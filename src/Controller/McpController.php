<?php
declare(strict_types=1);

namespace CakeDC\Mcp\Controller;

use Cake\Controller\Controller;
use Cake\Http\Response;
use Cake\Log\Log;
use CakeDC\Mcp\Audit\AuditSettings;
use CakeDC\Mcp\Audit\AuditWriter;
use CakeDC\Mcp\Http\ChallengeStatus;
use CakeDC\Mcp\Identity\CurrentIdentity;
use CakeDC\Mcp\Log\McpLogger;
use CakeDC\Mcp\McpConfig;
use CakeDC\Mcp\Middleware\AuditRefusalMiddleware;
use CakeDC\Mcp\Middleware\BodyLimitMiddleware;
use CakeDC\Mcp\Middleware\CatalogScopeMiddleware;
use CakeDC\Mcp\Middleware\HeaderEncodingMiddleware;
use CakeDC\Mcp\Middleware\IdentityMiddleware;
use CakeDC\Mcp\OAuth\AuthSettings;
use CakeDC\Mcp\OAuth\ResourceServer;
use CakeDC\Mcp\OAuth\UndeclaredResourceException;
use CakeDC\Mcp\Server\ServerFactory;
use Closure;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Throwable;

/**
 * The MCP HTTP endpoint (`Mcp.route`, `/mcp` by default). Hands the request to
 * the SDK's Streamable HTTP transport and returns its response. In host mode the identity comes from the
 * host's authentication; in `oauth` and `external` modes from the access token (the host's identity
 * attribute is ignored).
 */
class McpController extends Controller
{
    use ResolvesServerTrait;
    use SkipsHostAuthorizationTrait;

    /**
     * @param \CakeDC\Mcp\Server\ServerFactory $factory Builds the server.
     * @param \CakeDC\Mcp\Identity\CurrentIdentity $identity Shared with the tools.
     * @return \Cake\Http\Response
     */
    public function handle(ServerFactory $factory, CurrentIdentity $identity): Response
    {
        $this->skipHostAuthorization();
        // A long-running worker reuses the container: no request starts with the previous one's identity.
        $identity->set(null);
        $server = $this->mcpServer();
        if ($server === null) {
            return $this->response->withStatus(404);
        }
        $factory = $factory->forServer($server);
        $responseFactory = new ResponseFactory();
        $streamFactory = new StreamFactory();
        $route = [];

        try {
            // The values of a route such as /mcp/{tenant}, for tools (McpRoute), the OAuth resource and the audit.
            $route = $this->mcpRouteValues($server);
            $factory->route()->set($route);
            $maxBodyBytes = McpConfig::maxBodyBytes($server);
            $origins = array_values(array_filter((array)McpConfig::get('http.allowedOrigins', $server), 'is_string'));
            $middleware = [
                new CorsMiddleware($origins),
                // Before the checks that read these headers.
                new HeaderEncodingMiddleware($responseFactory, $streamFactory),
                new DnsRebindingProtectionMiddleware(
                    McpConfig::allowedHosts($server),
                    $origins,
                    $responseFactory,
                    $streamFactory,
                ),
                // Before authentication: an oversized body gets a 413 that names the limit, never a
                // Bearer challenge.
                new BodyLimitMiddleware($maxBodyBytes, $responseFactory, $streamFactory),
            ];
            $audit = AuditSettings::fromConfig($server, $route);
            if ($audit->enabled) {
                // Right before authentication, to record the calls it refuses.
                $middleware[] = new AuditRefusalMiddleware(
                    $audit,
                    new AuditWriter($audit),
                    $identity,
                    fn(string $tool): bool => $factory->isAppOnlyTool($tool),
                );
            }
            $middleware[] = $this->authentication(
                $server,
                $route,
                $identity,
                $responseFactory,
                $streamFactory,
                $maxBodyBytes,
            );
            $catalog = $this->catalogScopes($server, $route, $responseFactory, $streamFactory, $maxBodyBytes);
            if ($catalog !== null) {
                $middleware[] = $catalog;
            }
            $transport = new StreamableHttpTransport(
                $this->request,
                $responseFactory,
                $streamFactory,
                new McpLogger(),
                $middleware,
                $maxBodyBytes,
            );
            $response = $factory->create()->run($transport);
        } catch (Throwable $exception) {
            if ($exception instanceof UndeclaredResourceException && $route !== []) {
                // A value of /mcp/{tenant} whose resource nobody declared: anyone can ask for one, so no log.
                return $this->response->withStatus(404);
            }
            Log::error(sprintf("MCP request failed.\n%s", $exception), ['scope' => [McpLogger::SCOPE]]);

            return $this->internalError();
        }

        return $this->toCakeResponse($response);
    }

    /**
     * With the tool catalog on and access tokens checked, the step that requires the scopes of the tools a
     * `call_tools` runs. Null otherwise.
     *
     * @param string $server The MCP server.
     * @param array<string, string> $route The values of its route's parameters.
     * @param \Laminas\Diactoros\ResponseFactory $responseFactory For its 403.
     * @param \Laminas\Diactoros\StreamFactory $streamFactory For the body it hands on.
     * @param int $maxBodyBytes The largest body it reads.
     * @return \CakeDC\Mcp\Middleware\CatalogScopeMiddleware|null
     */
    private function catalogScopes(
        string $server,
        array $route,
        ResponseFactory $responseFactory,
        StreamFactory $streamFactory,
        int $maxBodyBytes,
    ): ?CatalogScopeMiddleware {
        $settings = AuthSettings::fromConfig($server, $route);
        $policy = $settings->mode === AuthSettings::HOST ? null : $settings->scopePolicy();
        if ($policy === null || McpConfig::get('catalog.enabled', $server) !== true) {
            return null;
        }

        return new CatalogScopeMiddleware(
            $policy,
            (new ResourceServer($settings))->metadata(),
            array_values(array_filter((array)McpConfig::get('catalog.tools', $server), 'is_string')),
            $responseFactory,
            $streamFactory,
            $maxBodyBytes,
        );
    }

    /**
     * The middleware that identifies the caller: the host's identity in host mode, an OAuth access
     * token otherwise. Invalid settings throw, so the endpoint fails closed.
     *
     * @param string $server The MCP server.
     * @param array<string, string> $route The values of its route's parameters.
     * @param \CakeDC\Mcp\Identity\CurrentIdentity $identity Shared with the tools.
     * @param \Laminas\Diactoros\ResponseFactory $responseFactory For its responses.
     * @param \Laminas\Diactoros\StreamFactory $streamFactory For their bodies.
     * @param int $maxBodyBytes The body limit, for the token middleware's scope policy.
     * @return \Psr\Http\Server\MiddlewareInterface
     */
    private function authentication(
        string $server,
        array $route,
        CurrentIdentity $identity,
        ResponseFactory $responseFactory,
        StreamFactory $streamFactory,
        int $maxBodyBytes,
    ): MiddlewareInterface {
        $settings = AuthSettings::fromConfig($server, $route);
        if ($settings->mode !== AuthSettings::HOST) {
            return (new ResourceServer($settings))->middleware(
                $identity,
                $responseFactory,
                $streamFactory,
                $maxBodyBytes,
            );
        }
        $scopes = McpConfig::get('identity.scopes', $server);

        return new IdentityMiddleware(
            $identity,
            $responseFactory,
            $streamFactory,
            McpConfig::get('identity.required', $server) !== false,
            (string)McpConfig::get('identity.attribute', $server),
            is_callable($scopes) ? Closure::fromCallable($scopes) : null,
        );
    }

    /**
     * @param mixed $response What the transport returned.
     * @return \Cake\Http\Response
     */
    private function toCakeResponse(mixed $response): Response
    {
        if (!$response instanceof ResponseInterface) {
            return $this->internalError();
        }
        if (!$response instanceof Response) {
            $converted = (new Response())
                ->withStatus($response->getStatusCode(), $response->getReasonPhrase())
                ->withBody($response->getBody());
            foreach ($response->getHeaders() as $name => $values) {
                $converted = $converted->withHeader($name, $values);
            }
            $response = $converted;
        }
        if (str_starts_with($response->getHeaderLine('Content-Type'), 'text/event-stream')) {
            $response = $response->withHeader('X-Accel-Buffering', 'no');
        }
        // A 403 insufficient_scope carries a Bearer challenge, which PHP would turn into a 401.
        ChallengeStatus::keep($response);

        return $response;
    }

    /**
     * Never Cake's HTML error page, never a stack trace, even in debug mode.
     *
     * @return \Cake\Http\Response
     */
    private function internalError(): Response
    {
        return $this->response
            ->withStatus(500)
            ->withType('application/json')
            ->withStringBody((string)json_encode([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32603, 'message' => 'Internal error'],
            ]));
    }
}
