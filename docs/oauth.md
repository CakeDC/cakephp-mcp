# OAuth 2.1

With OAuth, remote MCP clients sign people in instead of carrying a hand made
token. This page covers the whole setup: choosing a mode, configuring it,
connecting clients, testing and fixing what goes wrong.

- [What OAuth gives you](#what-oauth-gives-you)
- [Choosing a mode](#choosing-a-mode)
- [oauth mode step by step](#oauth-mode-step-by-step)
- [external mode](#external-mode)
- [Scopes and tool authorization](#scopes-and-tool-authorization)
- [Connecting clients](#connecting-clients)
- [Subdirectory installs and proxies](#subdirectory-installs-and-proxies)
- [Testing](#testing)
- [Troubleshooting](#troubleshooting)

## What OAuth gives you

Clients such as claude.ai custom connectors, Claude Code and the MCP Inspector
find the sign-in on their own:

1. They call `/mcp` without a token and get a `401` with
   `WWW-Authenticate: Bearer resource_metadata="..."`.
2. That URL is the protected resource metadata (RFC 9728), served by the plugin
   at `/.well-known/oauth-protected-resource/mcp`. It names the authorization
   server.
3. The person signs in there, the client receives an access token and sends it
   as `Authorization: Bearer <token>`.

Your tools do not change. They still receive the identity through
`CurrentIdentity` and the token through `RequestContext::getAccessToken()`, as
described in [Writing tools](tools.md).

## Choosing a mode

`Mcp.auth.mode` has three values:

| Mode | Use it when | Who signs people in | Identity tools see |
| --- | --- | --- | --- |
| `host` (default) | Clients send a token your own authentication understands (2.0 behaviour). | Nobody: you issue the tokens. | What your `cakephp/authentication` setup put in the request. |
| `oauth` | The application has its own login and you want MCP clients to use it. | `cakedc/cakephp-oauth-server` in the same application: your login page, a consent page and a page where people see and revoke connections. | The application identity of the token owner, so RBAC rules keep working. |
| `external` | People already sign in at Auth0, Keycloak, Microsoft Entra ID, WorkOS or any other RFC 8414 or OpenID Connect issuer that issues JWT access tokens. | The external provider. | A small `ArrayObject` built from the token claims, or whatever `Mcp.auth.identity` returns. |

In `oauth` and `external` modes the identity attribute of your own
authentication (`Mcp.identity.attribute`) is ignored on the MCP route: the
caller is whoever the access token says. A browser session cookie alone never
runs an MCP call.

## oauth mode step by step

### 1. Install the oauth plugin

`oauth` mode needs CakePHP 5.1.10 or newer and `cakephp/authentication` 3.3.7
or newer (4.2.1 or newer in 4.x), the floors of the oauth plugin. On
`cakephp/authentication` 4 it needs `cakedc/cakephp-oauth-server` 2.1.1 or newer.

```bash
composer require cakedc/cakephp-oauth-server:^2.0
```

It brings the framework independent core, `cakedc/oauth-server`, along. Its 1.0.0
and 1.0.1 were this same plugin for CakePHP 5 and still work here; newer 1.x
releases are for CakePHP 4.

Load the plugin in `Application::bootstrap()`:

```php
$this->addPlugin('CakeDC/OAuthServer');
```

Run its migrations:

```bash
bin/cake migrations migrate -p CakeDC/OAuthServer
```

If all your migrations live in `config/Migrations/`, copy the plugin's files
there instead, as the
[oauth plugin installation notes](https://github.com/CakeDC/cakephp-oauth-server/blob/2.next-cake5/docs/installation.md#migrations)
describe. Do not run both. An application that already has a table called
`oauth_clients`, `oauth_tokens`, `oauth_consents` or `oauth_authorization_codes`
sets `OAuthServer.tablePrefix` before migrating.

The oauth plugin looks people up with a finder called `active` of your `Users`
table, so that a deactivated person loses access at once. `cakedc/users` has it.
Otherwise add it, or `bin/cake oauth check` fails and nobody can connect:

```php
// src/Model/Table/UsersTable.php
use Cake\ORM\Query\SelectQuery;

public function findActive(SelectQuery $query): SelectQuery
{
    return $query->where([$this->aliasField('active') => true]);
}
```

### 2. Declare the MCP endpoint as a resource

In the `OAuthServer` configuration the resource is keyed by the exact URL of
your endpoint: `App.fullBaseUrl`, the base path of the application
(`App.base`, see [Subdirectory installs](#subdirectory-installs-and-proxies))
and `Mcp.route`. It must be the same string everywhere, because a token is issued
for one resource and refused anywhere else.

```php
// config/app_local.php
'OAuthServer' => [
    'resources' => [
        'https://example.com/mcp' => [
            'name' => 'Example MCP',
            'scopes' => [
                'content:read' => 'Read your posts',
                'content:write' => 'Edit drafts',
                'content:publish' => 'Publish posts',
            ],
            'implies' => [
                'content:publish' => ['content:write'],
                'content:write' => ['content:read'],
            ],
            'defaultScopes' => ['content:read'],
        ],
    ],
],
```

The description of each scope is what the person reads on the consent page.
The oauth plugin has the other settings (issuer, token lifetimes, client
registration) in its own documentation.

### 3. Configure `Mcp.auth`

```php
Configure::write('Mcp.auth', [
    'mode' => 'oauth',
    'scopes' => [
        'methods' => ['tools/call' => ['content:read']],
        'tools' => [
            'create_draft' => ['content:write'],
            'publish_post' => ['content:publish'],
        ],
    ],
]);
```

Every scope named in `Mcp.auth.scopes` must be declared by the resource. If one
is not, the endpoint fails closed with a `500` and logs the name of the
scope. See [Scopes and tool authorization](#scopes-and-tool-authorization) for
how the policy works and every key in [Configuration](configuration.md#mcpauth).

### 4. CSRF

MCP clients and the OAuth endpoints are not browsers and cannot send a CSRF
token. Skip the check for both, and only for them:

```php
use CakeDC\Mcp\McpConfig;
use CakeDC\OAuthServer\OAuthServer;

$csrf = new CsrfProtectionMiddleware();
$csrf->skipCheckCallback(
    fn (ServerRequestInterface $request): bool => McpConfig::isEndpoint($request)
        || OAuthServer::csrfSkip($request),
);
```

`McpConfig::isEndpoint()` is true for the MCP route and for its metadata path,
and follows `Mcp.route`, so you do not hard code `/mcp`. It reads the path as
the router does, and once routing has run it follows the route that matched.

### 5. Keep the oauth Token authenticator off the MCP route

The oauth plugin ships an authenticator, `CakeDC/OAuthServer.Token`, for the
other APIs of your application. On the MCP route it must not run: it answers a
token it does not accept for that path with its own `401` before this plugin
sees the request, and every MCP call fails. Load it only for other requests,
and before the session authenticator:

```php
public function getAuthenticationService(ServerRequestInterface $request): AuthenticationServiceInterface
{
    $service = new AuthenticationService();

    if (!McpConfig::isEndpoint($request)) {
        $service->loadAuthenticator('OAuthToken', [
            'className' => 'CakeDC/OAuthServer.Token',
            'resource' => 'https://example.com/api',
        ]);
    }
    $service->loadAuthenticator('Authentication.Session', ['sessionKey' => 'Auth']);

    return $service;
}
```

The order matters: the first authenticator that succeeds wins. With the
session first, a request that carries a session cookie and a revoked or
foreign bearer token would run as the signed in person, and the token would
never be checked. `bin/cake oauth check` fails when a session, cookie or form
authenticator comes before the Token authenticator.

If the application protects no other API with the oauth plugin, do not load
the authenticator at all.

The example gives the authenticator its own alias, `OAuthToken`. Both
`Authentication.Token` and `CakeDC/OAuthServer.Token` default to the alias
`Token`, so a host that loads both must rename one of them.

On a `cakedc/users` application the oauth plugin loads its authenticator for
you, on every request; see [cakedc/users](#cakedcusers).

`bin/cake mcp check` reports this mistake (see below).

### 6. Check the setup

```bash
bin/cake oauth check
bin/cake mcp check
```

`bin/cake oauth check` is the oauth plugin's own check of its configuration,
tables and routes. When the MCP endpoint is the only resource, so that you did
not load the Token authenticator in step 5, it warns `no Token authenticator
(CakeDC/OAuthServer.Token) in the authentication service ...`. That warning is
expected: this plugin validates the MCP tokens itself.

`bin/cake mcp check` makes no network call and checks the MCP side:

| Check | What it looks at |
| --- | --- |
| Endpoint | The URL of the endpoint, or a warning when `Mcp.route` is disabled. For a named server on a route with parameters, the pattern and its parameters and a warning in host mode (a server whose configured resource or audience lacks a parameter is not served, and its `Server` line fails); for one with `'route' => false`, that it is served over stdio only. Fails when `Mcp.route` has parameters. |
| Authentication | The mode, or the `Mcp.auth` setting that is invalid. |
| Resource | The resource URL, the metadata URL and the scopes it advertises. In `oauth` mode it fails when the resource is not declared in `OAuthServer.resources`. In `external` mode it lists the accepted audiences and warns when the resource URL is not among them. |
| Metadata route | That the plugin routes are connected, and warns when the path the application serves differs from the advertised one (subdirectory installs need a rewrite, see below). |
| Allowed hosts | That the host of the resource is in `Mcp.http.allowedHosts`. |
| CSRF | That the CSRF middleware skips POST requests to the MCP route. |
| Authenticators | In `oauth` mode, that no authenticator of the application answers access tokens on the MCP route before the plugin. On a `cakedc/users` application it reads `Auth.Authenticators` (see [cakedc/users](#cakedcusers)). Fails with an install hint when `cakedc/cakephp-oauth-server` is missing. |
| Discovery | Fails when `Mcp.discovery.scanDirs` is set and `symfony/finder` is missing: the SDK then skips discovery and the server has no tools. |
| Tools | Every tool registered on the server, built as the endpoint builds it, catalogued and app-only tools included. Warns when there is none (a class outside `Mcp.discovery.scanDirs`, or without a namespace, is skipped without an error). |
| Tool schemas | Warns about type arrays, arrays without an item type and optional parameters without a description, in every registered tool, nested objects and array items included (`filter.date_from`, `rows[].tags`). |
| Conditions | What `#[McpWhen]` left out of the server, and why. |
| Catalog | With `Mcp.catalog` on, the tools behind `find_tools` and `call_tools`, the tools a pattern matched that stay in `tools/list` because they link to an app, and patterns that match no tool. |
| Apps | With apps announced (`Mcp.apps.enabled`, or the extension enabled in `Mcp.server.configure`), the app pages; fails when a tool links to something that is not an app page, or when tools link to apps the server does not announce; it reads each page through the server and warns about one that does not render (it reads them without a caller, so a page that needs one may warn here and render for a user). |
| Authorizer | The configured authorizer. With `RbacToolAuthorizer` it warns when there are no rules, or no rule for plugin `CakeDC/Mcp` and controller `Tools` (wildcards count), because then no one can call a tool, and when a rule for plugin `CakeDC/Mcp` names a controller the plugin does not have (`Resource` for `Resources`, say), which decides nothing. It also says whether resources and prompts are covered: by an authorizer that implements `ResourceAuthorizerInterface` or `PromptAuthorizerInterface`, and for `RbacToolAuthorizer` only with rules for controller `Resources` or `Prompts` (see [Authorization](authorization.md#resources-and-prompts)). |
| Tool scopes | In `oauth` and `external` modes, warns about registered tools (catalogued and app-only ones included, `find_tools` and `call_tools` left out) that need no scope (no line in `Mcp.auth.scopes.tools`, and no `default` or `tools/call` scope), which any valid token may call, and about names in `Mcp.auth.scopes.tools` that are not tools. In host mode it warns when `auth.scopes` is set, since host mode checks no scopes. |
| Cache hints | The `Mcp.server.cache` hints: says when `tools/list` is sent private because the authorizer can give users different tools or MCP Apps is on, and warns when `resources/read` is public (an authorizer that decides who reads which resource makes it private, and the line says so). |
| Logging | That a Log engine takes the errors of the `mcp` scope. Without one, a failing tool only answers "Error while executing tool" and its error is lost (the `debug` and `error` engines of the skeleton have `'scopes' => null`). See [Logging](configuration.md#logging). |
| Audit | When the [audit log](configuration.md#audit-log) is on, that a Log engine takes its lines. |
| Servers | With several servers, after the lines of each one (also with `--server`): fails when two share a route (also two patterns of the same shape, `/mcp/{tenant}` and `/mcp/{partner}`), when a fixed route fits another server's pattern (the router sends that value to the fixed one), or when two share a resource or an external audience, and warns when a scan directory of one holds another's. A `Server <name>` line fails for an entry of `Mcp.servers` that is not served because of a mistake. |
| Clients | The MCP clients of `Mcp.clients`: each config valid, and for user mode and `client_credentials` the connect and callback routes and the token store's tables and columns. It says which registration each user mode client uses (configured client id, metadata document, dynamic registration), shows `Mcp.client.proxy` without its password and a token callable without calling it, and warns for each client with `allowPrivateNetwork`. |

Sample output:

```
[PASS] Endpoint: https://example.com/mcp
[PASS] Authentication: oauth mode: access tokens of cakedc/cakephp-oauth-server in this application
[PASS] Resource: https://example.com/mcp, metadata at https://example.com/.well-known/oauth-protected-resource/mcp, scopes: content:read content:write content:publish
[PASS] Metadata route: /.well-known/oauth-protected-resource/mcp
[PASS] Allowed hosts: example.com, localhost, 127.0.0.1, [::1]
[PASS] CSRF: the MCP route is skipped
[PASS] Authenticators: no authenticator answers access tokens at the MCP route first
[PASS] Discovery: scans src/Mcp
[PASS] Tools: 3 tools: find_posts, create_post, publish_post
[PASS] Tool schemas: 3 tools, no problems
[PASS] Conditions: nothing skipped
[PASS] Catalog: off
[PASS] Apps: off
[PASS] Authorizer: RbacToolAuthorizer, 2 of 14 rules for the tools; resources and prompts are not covered (no rule for controller Resources or Prompts)
[PASS] Tool scopes: every tool needs a scope
[PASS] Cache hints: off (private, not cached)
[PASS] Logging: the mcp scope goes to mcp
[PASS] Audit: off
[PASS] Clients: none
```

With `Mcp.servers`, each server's lines come under a `Server <name>` heading,
followed by one line for all of them before `Clients`:

```
[PASS] Servers: 2 servers: default, admin
```

A failing check looks like this, and the command exits with an error code:

```
[FAIL] Authenticators: an authenticator of the application (the CakeDC/OAuthServer.Token one) answers access tokens at /mcp before the MCP plugin sees them; leave it out for the MCP route, see McpConfig::isEndpoint()
```

### 7. The web server

The well-known paths must reach Cake. Many nginx configurations deny every
path that starts with a dot (`location ~ /\. { deny all; }`), which also blocks
`/.well-known/`. Add this before that rule:

```nginx
location ^~ /.well-known/oauth- {
    try_files $uri /index.php?$args;
}
```

Apache with Cake's `.htaccess` needs nothing.

### cakedc/users

On an application built on `cakedc/users`, two more things matter.

**RBAC.** `cakedc/users` authorizes the route before the controller runs, so
without a rule an anonymous MCP call and the metadata are sent to the login
page instead of the `401` and the JSON that clients need. Add the plugin's rule
to `config/permissions.php`:

```php
// config/permissions.php
use CakeDC\Mcp\McpConfig;

return [
    'CakeDC/Auth.permissions' => array_merge(McpConfig::rbacPermissions(), [
        // ... your rules
    ]),
];
```

`McpConfig::rbacPermissions()` returns one rule: role `*`, plugin
`CakeDC/Mcp`, controllers `Mcp` and `ProtectedResource`, actions `handle` and
`metadata`, `bypassAuth` `true`. With a user mode client in `Mcp.clients` it
returns two more: one for any logged-in user on the client's `connect` and
`callback` routes, and one with `bypassAuth` on its `metadata` action, so an
authorization server can fetch the client's `client.json` without a session
(see [Calling other MCP servers](mcp-client.md)). The plugin decides access
itself. The oauth
plugin adds the rule for its own endpoints, see its
[cakedc/users page](https://github.com/CakeDC/cakephp-oauth-server/blob/2.next-cake5/docs/cakedc-users.md).

**The Token authenticator.** With `cakedc/users` loaded, the oauth plugin
registers its Token authenticator itself (`Auth.Authenticators.OAuthServerToken`)
and `cakedc/users` runs it on every request, the MCP route included, so
[step 5](#5-keep-the-oauth-token-authenticator-off-the-mcp-route) cannot be
followed as written. That authenticator answers every access token of the
authorization server: below its paths it validates the token for its resource,
anywhere else it refuses it with `401` ("not valid at this address"). Its
resource decides whether MCP calls get through:

- **The MCP endpoint is the only resource, or the default one** (the first in
  `OAuthServer.resources`, unless `OAuthServer.defaultResource` names another). Leave `OAuthServer.users.resource`
  unset, or set it to the URL of the endpoint. The authenticator then validates MCP tokens on `/mcp` for the MCP
  resource, the same check this plugin makes, and calls work. A token it
  refuses (expired, revoked) gets its own `401`, which names the metadata URL
  only when its `resourceMetadataUrl` option is set. Set that one option once
  the plugins have bootstrapped, so the authenticator keeps its place at the
  top of the list:

  ```php
  // src/Application.php
  public function pluginBootstrap(): void
  {
      parent::pluginBootstrap();

      // After CakeDC/OAuthServer has put its Token authenticator first.
      Configure::write(
          'Auth.Authenticators.OAuthServerToken.resourceMetadataUrl',
          'https://example.com/.well-known/oauth-protected-resource/mcp',
      );
  }
  ```

  Don't declare the authenticator in `config/users.php` for this.
  `cakedc/users` merges `'Auth' => ['Authenticators' => [...]]` over its own
  list, so the entry lands after the Session authenticator and
  `bin/cake oauth check` fails. A dotted `'Auth.Authenticators'` key replaces
  the whole list instead: `cakedc/users` then leaves its Form and Cookie
  authenticators without a `className`, and every page answers 500. List every
  authenticator yourself only when you override them wholesale, as the oauth
  plugin's cakedc/users page describes under "When you override the
  authenticators".

- **Your API and the MCP endpoint are both resources.** List both in
  `OAuthServer.users.resource` (cakedc/cakephp-oauth-server 1.0.0 or newer). The
  authenticator then checks each request against the resource whose token
  paths (`OAuthServer.tokenPaths`, by default the path of each resource) cover
  it, so MCP tokens are validated on `/mcp` for the MCP resource and API tokens
  below `/api`. Set `resourceMetadataUrl` as above so a refused MCP token names
  the metadata:

  ```php
  // config/app_local.php
  'OAuthServer' => [
      'users' => ['resource' => ['https://example.com/api', 'https://example.com/mcp']],
  ],
  ```

- **The authenticator is for another resource only**, because
  `OAuthServer.users.resource` names just your API or the API is the default
  resource. It then refuses every MCP token on `/mcp` and every MCP call fails
  with `401`. Either list the MCP endpoint as well (above), or give it a class
  that leaves the MCP endpoint to this plugin:

  ```php
  // src/Authenticator/ApiTokenAuthenticator.php
  namespace App\Authenticator;

  use Authentication\Authenticator\Result;
  use Authentication\Authenticator\ResultInterface;
  use CakeDC\Mcp\McpConfig;
  use CakeDC\OAuthServer\Authenticator\TokenAuthenticator;
  use Psr\Http\Message\ServerRequestInterface;

  class ApiTokenAuthenticator extends TokenAuthenticator
  {
      public function authenticate(ServerRequestInterface $request): ResultInterface
      {
          if (McpConfig::isEndpoint($request)) {
              return new Result(null, Result::FAILURE_CREDENTIALS_MISSING);
          }

          return parent::authenticate($request);
      }

      public function unauthorizedChallenge(ServerRequestInterface $request): void
      {
          if (!McpConfig::isEndpoint($request)) {
              parent::unauthorizedChallenge($request);
          }
      }
  }
  ```

  Swap the class in the same place, so it keeps the resource and the first
  place the oauth plugin gave it:

  ```php
  // src/Application.php (with use App\Authenticator\ApiTokenAuthenticator; at the top)
  public function pluginBootstrap(): void
  {
      parent::pluginBootstrap();

      Configure::write('Auth.Authenticators.OAuthServerToken.className', ApiTokenAuthenticator::class);
  }
  ```

`bin/cake mcp check` reads `Auth.Authenticators` when `CakeDC/Users` is loaded
and reports these cases on its `Authenticators` line: `FAIL` when the Token
authenticator refuses MCP tokens on the MCP route, `WARN` when it validates
them without `resourceMetadataUrl`, `PASS` otherwise.

## external mode

Use it when an identity provider you do not run issues the tokens. The plugin
validates JWT access tokens: the signature against the provider's published
keys, `iss`, `aud`, the expiry and the scopes. Install the two libraries it
needs:

```bash
composer require firebase/php-jwt psr/cache
```

Configure it:

```php
Configure::write('Mcp.auth', [
    'mode' => 'external',
    'external' => [
        'issuer' => 'https://login.example.com/',
    ],
    'scopes' => [
        'methods' => ['tools/call' => ['content:read']],
    ],
]);
```

The settings (all in [Configuration](configuration.md#mcpauth)):

- `issuer`: required, compared verbatim with the `iss` claim, so a trailing
  slash counts.
- `audience`: what `aud` must contain. The default is the resource URL
  (`Mcp.auth.resource`, or derived from `App.fullBaseUrl` and `Mcp.route`).
- `algorithms`: asymmetric algorithms only, default `['RS256']`.
- `scopeClaim`: the claim with the scopes, default `scope`.
- `tokenType`: a required `typ` header, `null` by default.
- `leeway`: tolerated clock skew in seconds, up to 300.
- `cache`: the Cake cache config for discovery metadata and keys.
- `httpClient`: a PSR-18 client, for proxies or tests.

The plugin fetches the issuer's discovery document and signing keys the first
time a token arrives, not at boot, and keeps them in the `mcp_oauth` cache
config (a file cache is created when you define none). To use Redis, define a
`mcp_oauth` cache config yourself. Nothing is fetched when you run
`bin/cake mcp check`.

### Provider notes

These are starting points. Providers change their defaults and their settings
differ per account: decode a real access token from your provider and check
its `iss`, `aud`, `typ` and scope claim against the values below before you
rely on them.

- **Auth0.** Issuer `https://YOUR_TENANT.auth0.com/` (with the trailing slash).
  Create an API in Auth0 and use its identifier as `audience`. Scopes are
  usually in the `scope` claim.
- **Keycloak.** Issuer `https://HOST/realms/REALM`. Add an audience mapper to
  the client scope so that `aud` carries the resource you set in `audience`.
- **Microsoft Entra ID.** Issuer `https://login.microsoftonline.com/TENANT_ID/v2.0`.
  Delegated scopes are usually in the `scp` claim, so set
  `'scopeClaim' => 'scp'`. The audience is typically the application ID of the
  API you registered.
- **WorkOS AuthKit.** The issuer is your AuthKit domain.

`bin/cake mcp check` prints the accepted audiences and warns when the resource
URL is not one of them. That is fine when your provider uses an API identifier
as `aud`, as long as you set `audience` to that identifier.

### Identity in external mode

Without `Mcp.auth.identity` the tools and the authorizer see an `ArrayObject`
with two keys:

```php
new ArrayObject(['id' => $sub, 'claims' => $allClaimsOfTheToken]);
```

The claims are never merged at the top level. That is deliberate: a `role`
claim set by the identity provider could otherwise pass as the role of your
application. As a result `RbacToolAuthorizer` sees no role and `cakedc/auth`
applies its `default_role`. A host that uses RBAC in external mode maps the
token to one of its own users with `Mcp.auth.identity`:

```php
use Authentication\Identity;
use Cake\Core\Configure;
use Cake\Datasource\FactoryLocator;
use Mcp\Server\Authorization\AccessToken;

Configure::write('Mcp.auth.identity', function (AccessToken $token, mixed $identity): mixed {
    $email = $token->getClaims()['email'] ?? null;
    if (!is_string($email)) {
        return null;
    }
    $user = FactoryLocator::get('Table')->get('Users')->find()
        ->where(['email' => $email, 'active' => true])
        ->first();

    return $user === null ? null : new Identity($user);
});
```

The callable receives the access token and the default identity, and returns
the identity to use: whatever your authentication normally produces (here an
`Authentication\Identity` wrapping the user entity). An identity is an array
or an object: returning `null`, `false` or any other scalar rejects the token
with `401 invalid_token`, so people unknown to your application cannot call
tools.

A JWT without a `sub` claim has no default identity, so in `external` mode it
is rejected with `401 invalid_token` unless `Mcp.auth.identity` maps it (for
example from an `email` claim, as above).

`Mcp.auth.identity` also works in `oauth` mode, where the default identity is
the application identity of the token owner.

## Scopes and tool authorization

`Mcp.auth.scopes` is the policy:

```php
'scopes' => [
    'default' => ['content:read'],                       // every request
    'methods' => ['tools/call' => ['content:write']],    // per JSON-RPC method
    'tools' => ['publish_post' => ['content:publish']],  // per tool, on top of the method
    'implies' => ['content:publish' => ['content:write']],
],
```

- A request needs the `default` scopes, the scopes of its method and, for
  `tools/call`, the scopes of that tool.
- `implies` makes a scope grant others, so a token with `content:publish` also
  satisfies `content:write`.
- A token that lacks scopes gets `403` with
  `WWW-Authenticate: Bearer error="insufficient_scope", scope="..."`, where
  `scope` lists the scopes the call needs. Clients use it to ask the person
  for more (step-up) instead of failing.
- `tools/list` still lists tools whose scopes the token lacks. The policy
  decides on calls.

The tool authorizer (`RbacToolAuthorizer` or yours, see
[Authorization](authorization.md)) still runs after the scope check, so a call
needs both the scope and the permission. In `oauth` mode the identity is the
application identity of the token owner, so the rules you already have keep
working.

### Which scopes the clients ask for

The metadata advertises as `scopes_supported` every scope the resource
declares in `oauth` mode (and, in `external` mode, every scope named in
`Mcp.auth.scopes`), and the `scope` of the `401` challenge lists the same.
MCP clients typically request all of them the first time they connect. If you
declare ten scopes on the resource, the person is asked to approve ten.

To keep to least privilege, declare only the scopes the MCP endpoint needs
on its resource (the scopes of other resources are not advertised here), or
declare a small default set and rely on step-up: the client asks for more only
when a call answers `insufficient_scope`.

## Connecting clients

The endpoint and the authorization server must be reachable over https from
wherever the client runs. For a server on your own machine use a tunnel when
the client is a hosted service.

### claude.ai

Add a custom connector (Customize > Connectors > Add custom connector) with the URL of your endpoint,
for example `https://example.com/mcp`. The client has to reach it from the
internet. How a client registers with your authorization server (a client
metadata document or dynamic registration) is handled by the oauth plugin,
which supports both; see its documentation on clients for the switches.

### Claude Code

```bash
claude mcp add --transport http my-app https://example.com/mcp
```

Then run `/mcp` inside Claude Code and choose the server to sign in.

### MCP Inspector

```bash
bin/cake mcp inspector --http
```

Use the OAuth sign-in the Inspector offers when the server answers `401`.

### Consent on every connection

A public client (one without a client secret) whose redirect URI is a
loopback address or a private scheme, the kind native tools use such as
Claude Code or the MCP Inspector, is asked for consent on every new
connection: any program on the computer could pose as it. Refresh tokens keep
an existing connection alive without asking again. A client with an https
redirect URI (claude.ai) and a confidential client, whatever its redirect URI,
are approved silently once the person has consented. Redirect URIs with a
private scheme are refused unless `OAuthServer.registration.allowPrivateSchemes`
is `true` (it is `false` by default); see the oauth plugin's configuration.

## Subdirectory installs and proxies

The resource carries the base path, for example `https://example.com/app/mcp`,
but RFC 9728 puts the metadata at the host root:
`https://example.com/.well-known/oauth-protected-resource/app/mcp`. That is
outside the application, so the web server must send it to the application.
In nginx:

```nginx
location = /.well-known/oauth-protected-resource/app/mcp {
    rewrite ^ /app/.well-known/oauth-protected-resource/mcp last;
}
```

`bin/cake mcp check` warns about the mismatch (`Metadata route`) because the
path the application serves and the advertised one differ, as they do on a
subdirectory install. The warning is the reminder to add the rewrite.

The base path is read from `App.base`. When Cake detects the base path itself
(`App.base` left at `false`, the skeleton default), the derived resource has
no base path (`https://example.com/mcp` instead of
`https://example.com/app/mcp`), so on a subdirectory install set `App.base`
(`'/app'`) or `Mcp.auth.resource` explicitly.

Behind a proxy that terminates TLS, set `App.fullBaseUrl` to the public https
URL, or set `Mcp.auth.resource` explicitly. The resource must be the URL the
client types, not the internal one.

### Caching the metadata

The metadata answers `Cache-Control: public, max-age=300`. Cake's CSRF
middleware adds its cookie on GET requests even when your skip callback covers
the path (the callback is only consulted for state-changing methods), so the
response can carry a `Set-Cookie`. Keep shared caches from storing responses
with `Set-Cookie`: the defaults of nginx `proxy_cache`, Varnish and Cloudflare
already refuse them. Otherwise scope the CSRF middleware away from the
well-known path.

## Testing

In a Cake test case, `McpTestTrait` acts as a token with scopes without HTTP.
With the resource and the `Mcp.auth` of the steps above:

```php
$this->mcpActingAs($user, ['content:read']);
$this->mcpCallTool('publish_post', ['id' => 1]);
$this->assertMcpInsufficientScope(['content:read', 'content:publish']);

$this->mcpActingAs($user, ['content:publish']);
$this->mcpCallTool('publish_post', ['id' => 1]);
$this->assertMcpToolSucceeded();
```

The second call passes because the trait expands the scopes with the
`implies` of the resource, as the authorization server does:
`content:publish` also grants `content:write` and `content:read`.

See [Testing your tools](testing.md#scopes). To test the HTTP endpoint with
real tokens, use the oauth plugin's `OAuthTestTrait` (it issues personal
tokens, which are enabled by default in `OAuthServer.personalTokens`, so
this works unless you disabled them) next to `IntegrationTestTrait`. Its tokens
live in the oauth plugin's tables, so the test database needs that plugin's
migrations: see
[The test database](https://github.com/CakeDC/cakephp-oauth-server/blob/2.next-cake5/docs/testing.md#the-test-database).
Send the
request the way an MCP client of the 2026-07-28 revision does, without a
session: the protocol version in `params._meta` and in the
`MCP-Protocol-Version` header, and the method in the `Mcp-Method` header.
Without them the endpoint expects the older handshake and answers `400`
("A valid session id is REQUIRED").

```php
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use CakeDC\OAuthServer\TestSuite\OAuthTestTrait;
use stdClass;

class McpEndpointTest extends TestCase
{
    use IntegrationTestTrait;
    use OAuthTestTrait;

    public function testReaderCanListTools(): void
    {
        $token = $this->oauthTokenFor(1, ['content:read'], 'https://example.com/mcp');
        $this->configRequest([
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json, text/event-stream',
                'Content-Type' => 'application/json',
                'MCP-Protocol-Version' => '2026-07-28',
                'Mcp-Method' => 'tools/list',
            ],
        ]);

        $this->post('/mcp', (string)json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
            ]],
        ]));

        $this->assertResponseOk();
        $tools = json_decode((string)$this->_response?->getBody(), true)['result']['tools'] ?? [];
        $this->assertContains('publish_post', array_column($tools, 'name'));
    }
}
```

A `tools/call` also sends the tool name in an `Mcp-Name` header.

## Troubleshooting

**The client loops on sign-in.** Request the endpoint without a token and look
at the challenge, then fetch the metadata URL it names:

```bash
curl -i -X POST https://example.com/mcp
curl -i https://example.com/.well-known/oauth-protected-resource/mcp
```

The first answers `401` with a `resource_metadata` URL. The second answers `200`
JSON that lists your authorization server. If either is wrong, run
`bin/cake mcp check`.

**"issued for another resource" or `401 invalid_token`.** The resource URL
differs from the one the client used when it asked for the token. Compare
`App.fullBaseUrl`, the base path, the scheme (`http` or `https`) and a trailing
slash in the metadata, in `OAuthServer.resources` and in the URL the client
typed.

**The well-known path answers 403 or 404 from the web server.** The web server
is blocking dot paths or not sending them to `index.php`. See
[The web server](#7-the-web-server).

**403 `insufficient_scope`.** The token lacks scopes the call needs. The
`scope` of the `WWW-Authenticate` header lists them. A well behaved client asks
the person for more; otherwise reconnect and approve the scopes.

**Every token is rejected with "not valid at this address".** The oauth
plugin's `Token` authenticator is running on the MCP route and answers before
this plugin. Load it only when `!McpConfig::isEndpoint($request)`; see
[step 5](#5-keep-the-oauth-token-authenticator-off-the-mcp-route), or
[cakedc/users](#cakedcusers) when `cakedc/users` loads it for you.
`bin/cake mcp check` fails the `Authenticators` check in this case.

**500 on `/mcp` after enabling OAuth.** The configuration is invalid (an unknown
`Mcp.auth` key, a scope the resource does not declare, a resource that is not
in `OAuthServer.resources`). The response is always the generic
`Internal error`; the reason is in the `mcp` log scope. Run
`bin/cake mcp check` to see it.

**403 "Invalid Host header".** DNS rebinding protection. The host of the
resource must be in `Mcp.http.allowedHosts`; by default only the host of
`App.fullBaseUrl` and localhost are. See [Troubleshooting](troubleshooting.md).
