<?php
declare(strict_types=1);

namespace CakeDC\Mcp\Client\OAuth;

use CakeDC\Mcp\Client\ClientConfig;
use CakeDC\Mcp\Client\Http\DnsHostResolver;
use CakeDC\Mcp\Client\Http\HostResolverInterface;
use CakeDC\Mcp\Client\Http\HttpRequest;
use CakeDC\Mcp\Client\Http\HttpResponse;
use CakeDC\Mcp\Client\Http\OutboundHttp;
use CakeDC\Mcp\Client\Store\ConnectionStoreInterface;
use CakeDC\Mcp\Client\Store\Registration;

/**
 * The OAuth client the application is at an authorization server: the configured `clientId`, else the one it
 * registered there before (same callback), else a new dynamic registration (RFC 7591) that is stored, so every user
 * signs in with the same client.
 *
 * Adapted from ZuluBrain's Registrar.
 */
final class Registrar
{
    /**
     * The longest client id or secret kept.
     */
    private const MAX_LENGTH = 4096;

    private const AUTH_METHODS = ['none', 'client_secret_basic', 'client_secret_post'];

    /**
     * @param \CakeDC\Mcp\Client\Http\OutboundHttp $http Sends the registration request (always through the guard).
     * @param \CakeDC\Mcp\Client\Store\ConnectionStoreInterface $store Keeps registrations.
     * @param \CakeDC\Mcp\Client\ClientConfig $config The user mode client.
     * @param \CakeDC\Mcp\Client\Http\HostResolverInterface|null $resolver Looks the application's host up, to tell
     *   whether an authorization server can fetch its client metadata document; DNS by default.
     */
    public function __construct(
        private OutboundHttp $http,
        private ConnectionStoreInterface $store,
        private ClientConfig $config,
        private ?HostResolverInterface $resolver = null,
    ) {
    }

    /**
     * @param \CakeDC\Mcp\Client\OAuth\AuthServer $server The authorization server.
     * @param string $redirectUri The callback URL.
     * @param list<string> $stepUpScopes What a step-up sign-in asks for besides the scopes of `$server`: the MCP
     *   server asked for more with insufficient_scope. Empty for any other sign-in.
     * @return \CakeDC\Mcp\Client\Store\Registration
     * @throws \CakeDC\Mcp\Client\OAuth\OAuthException When there is no way to get a client.
     */
    public function clientFor(AuthServer $server, string $redirectUri, array $stepUpScopes = []): Registration
    {
        $config = $this->config;
        if ($config->clientId !== null) {
            return new Registration(
                $config->name,
                $server->issuer,
                $redirectUri,
                $config->clientId,
                $config->clientSecret,
                self::automaticMethod($config->clientSecret !== null, $server->authMethods),
            );
        }
        if ($this->usesMetadataDocument($server)) {
            // Portable across authorization servers: nothing to register or store.
            return new Registration(
                $config->name,
                $server->issuer,
                $redirectUri,
                ClientMetadataDocument::url($config),
                null,
                'none',
            );
        }
        $existing = $this->store->registration($config->name, $server->issuer);
        // A server may hold a client to the scopes it registered with, and the stored registration may not name what
        // a step-up asks for: a scope the MCP server added since, or any scope beyond the sign-in's for a registration
        // made by 2.2.0. A step-up registers again; the connections made with the old client keep it.
        if ($existing !== null && $existing->redirectUri === $redirectUri && $stepUpScopes === []) {
            return $existing;
        }
        if ($server->registrationUrl === null) {
            throw new OAuthException(sprintf(
                'The authorization server of "%s" does not register clients automatically: ask its owner for a '
                . 'client id and set "Mcp.clients.%s.clientId" (and "clientSecret" if it has one).',
                $config->name,
                $config->name,
            ));
        }

        $signIn = array_values(array_unique([...$server->scopes, ...$stepUpScopes]));
        $every = array_values(array_unique([...$signIn, ...$server->resourceScopes]));
        $response = $this->register($server->registrationUrl, $redirectUri, $every);
        if ($response->status !== 200 && $response->status !== 201 && $every !== $signIn) {
            // A server that does not know one of the scopes refuses the whole registration: ask for what this
            // sign-in needs only. A later step-up registers again.
            $response = $this->register($server->registrationUrl, $redirectUri, $signIn);
        }
        $answer = $response->json();
        $clientId = $answer['client_id'] ?? null;
        $secret = $answer['client_secret'] ?? null;
        if (
            ($response->status !== 200 && $response->status !== 201)
            || !self::isCredential($clientId)
            || ($secret !== null && !self::isCredential($secret))
        ) {
            throw new OAuthException(sprintf(
                'The authorization server of "%s" refused to register the application.',
                $config->name,
            ));
        }
        $method = $answer['token_endpoint_auth_method'] ?? null;
        if (!in_array($method, self::AUTH_METHODS, true)) {
            $method = $secret === null ? 'none' : 'client_secret_basic';
        }
        /** @var string $clientId */
        /** @var string|null $secret */
        $registration = new Registration($config->name, $server->issuer, $redirectUri, $clientId, $secret, $method);
        $this->store->saveRegistration($registration);

        return $registration;
    }

    /**
     * Sends a dynamic registration request.
     *
     * @param string $url The registration endpoint.
     * @param string $redirectUri The callback URL.
     * @param list<string> $scopes The scopes to register.
     * @return \CakeDC\Mcp\Client\Http\HttpResponse
     */
    private function register(string $url, string $redirectUri, array $scopes): HttpResponse
    {
        return $this->http->send(new HttpRequest(
            'POST',
            $url,
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            (string)json_encode(self::registrationRequest($redirectUri, $scopes), JSON_UNESCAPED_SLASHES),
            (float)$this->config->timeout,
        ), false);
    }

    /**
     * The dynamic registration request (RFC 7591). `application_type` is `native` for a callback on this machine
     * and `web` otherwise, as the MCP specification asks of OpenID Connect servers. `scope` is the most the client
     * may ever ask for, and the registration is kept: so it names what the sign-in asks for and every other scope the
     * server has, or a later step-up would be trimmed.
     *
     * @param string $redirectUri The callback URL.
     * @param list<string> $scopes The scopes to register.
     * @return array<string, mixed>
     */
    private static function registrationRequest(string $redirectUri, array $scopes): array
    {
        $host = strtolower(trim((string)parse_url($redirectUri, PHP_URL_HOST), '[]'));
        $local = $host === 'localhost' || str_ends_with($host, '.localhost')
            || filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false;
        $request = [
            'client_name' => (string)ClientConfig::setting('name'),
            'redirect_uris' => [$redirectUri],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'application_type' => $local ? 'native' : 'web',
        ];
        if ($scopes !== []) {
            $request['scope'] = implode(' ', $scopes);
        }

        return $request;
    }

    /**
     * Whether the client id is the URL of the Client ID Metadata Document: `registration` `metadata`, or `auto`
     * when the authorization server supports such documents and the application's base URL is public https.
     *
     * @param \CakeDC\Mcp\Client\OAuth\AuthServer $server The authorization server.
     * @return bool
     * @throws \CakeDC\Mcp\Client\OAuth\OAuthException When `metadata` is forced but cannot work.
     */
    private function usesMetadataDocument(AuthServer $server): bool
    {
        $config = $this->config;
        if ($config->registration === 'dynamic') {
            return false;
        }
        if ($config->registration === 'auto') {
            // Only where an authorization server can fetch the document: a site on this machine or a private
            // network registers dynamically, as it can.
            return $server->metadataDocuments
                && ClientMetadataDocument::servable($config, $this->resolver ?? new DnsHostResolver());
        }
        $servable = ClientMetadataDocument::servable($config);
        if (!$servable) {
            throw new OAuthException(sprintf(
                '"Mcp.clients.%s.registration" is "metadata", but App.fullBaseUrl is not a public https address, so '
                . 'the authorization server cannot fetch %s.',
                $config->name,
                ClientMetadataDocument::url($config),
            ));
        }
        if (!$server->metadataDocuments) {
            throw new OAuthException(sprintf(
                '"Mcp.clients.%s.registration" is "metadata", but the authorization server %s does not say '
                . 'client_id_metadata_document_supported. Use "auto" or "dynamic".',
                $config->name,
                $server->issuer,
            ));
        }

        return true;
    }

    /**
     * How a configured client authenticates: `none` without a secret; with one, `client_secret_basic` (the RFC 8414
     * default) unless the server lists `client_secret_post` and not basic.
     *
     * @param bool $hasSecret Whether there is a client secret.
     * @param list<string> $supported The server's `token_endpoint_auth_methods_supported`.
     * @return string
     */
    public static function automaticMethod(bool $hasSecret, array $supported): string
    {
        if (!$hasSecret) {
            return 'none';
        }
        if (!in_array('client_secret_basic', $supported, true) && in_array('client_secret_post', $supported, true)) {
            return 'client_secret_post';
        }

        return 'client_secret_basic';
    }

    /**
     * @param mixed $value A client id or secret from the server.
     * @return bool Whether it can be kept and sent back.
     */
    private static function isCredential(mixed $value): bool
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= self::MAX_LENGTH
            && preg_match('/\A[\x20-\x7E]+\z/', $value) === 1;
    }
}
