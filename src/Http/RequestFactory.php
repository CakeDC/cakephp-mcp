<?php
declare(strict_types=1);

namespace CakeDC\Mcp\Http;

use Cake\Http\Client\Request;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Requests of Cake's HTTP client, as the factory of CakePHP 5 makes them: with a `User-Agent`, which some servers
 * refuse to do without. The one of laminas-diactoros sends none.
 *
 * @internal
 */
final class RequestFactory implements RequestFactoryInterface
{
    /**
     * @param string $method The HTTP method.
     * @param \Psr\Http\Message\UriInterface|string $uri The URI.
     * @return \Psr\Http\Message\RequestInterface
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function createRequest(string $method, $uri): RequestInterface
    {
        return new Request((string)$uri, $method);
    }
}
