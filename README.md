# CakePHP MCP Server

Expose tools, resources and prompts from a CakePHP 4 application to Claude and
any other [Model Context Protocol](https://modelcontextprotocol.io) client.
Built on the official [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk).

This is the 1.x line, for CakePHP 4. It has what the 2.x line has on CakePHP 5,
except for [one example](#not-available-in-1x).

- Remote MCP over Streamable HTTP, mounted as a regular Cake route (`/mcp`).
- `bin/cake mcp server` for local stdio clients, and `bin/cake mcp inspector` to try the server by hand.
- Tools are plain PHP classes with `#[McpTool]` attributes, with constructor injection.
- Authentication stays in your app (`cakephp/authentication`); the plugin reads the identity.
- OAuth 2.1 for remote clients: sign people in with your own login (`cakedc/cakephp-oauth-server`) or accept tokens of Auth0, Keycloak, Microsoft Entra ID or WorkOS, with scopes per tool.
- `bin/cake mcp check` finds what keeps remote clients from connecting, without network calls.
- Per-tool authorization, including `config/permissions.php` rules through `cakedc/auth`.
- `McpTestTrait` to test your tools, and who may call them, from a regular Cake test case.
- An audit log of MCP calls (`Mcp.audit`, off by default): who called which tool, with which arguments, and how it ended, to a log scope or your own table.
- Since 1.2: several MCP servers in one application (`Mcp.servers`), a tool catalog that keeps large tool sets out of `tools/list` (`find_tools` and `call_tools`), MCP Apps rendered from Cake templates, tools registered only when a flag is on (`#[McpWhen]`), cache hints, and an MCP client to call other MCP servers, on behalf of each user after an OAuth sign-in if needed. See the [features overview](docs/features.md).

## Requirements

- PHP 8.2 or 8.3 (CakePHP 4 needs `laminas/laminas-diactoros` 2.x, which stops at PHP 8.3)
- CakePHP 4.5.12 or newer, or 4.6.5 or newer
- For authentication, `cakephp/authentication` 2.x or anything else that sets the `identity` request attribute

| Plugin | CakePHP | PHP | Branch |
| --- | --- | --- | --- |
| 1.x | 4.5 and 4.6 | 8.2 and 8.3 | `1.next-cake4` |
| 2.x | 5 | 8.2 and newer | `2.next-cake5` |

| Plugin | CakePHP | PHP | Branch |
| --- | --- | --- | --- |
| 1.x | 4.5 and 4.6 | 8.2 and 8.3 | `1.next-cake4` |
| 2.x | 5 | 8.2 and newer | `2.next-cake5` |

## Install

```bash
composer require cakedc/cakephp-mcp:^1.2
```

It installs `mcp/sdk` ^0.9, the official PHP SDK. Require `^1.2`: version 1.0.0
on Packagist is the CakePHP 5 code of 2.0.0, tagged by mistake, and 1.1 has no
OAuth.

Load the plugin in `src/Application.php`:

```php
$this->addPlugin('CakeDC/Mcp');
```

Let MCP requests through CSRF protection (in `Application::middleware()`):

```php
$csrf = new CsrfProtectionMiddleware();
$csrf->skipCheckCallback(fn (ServerRequest $request): bool => $request->getPath() === '/mcp');
```

## Your first tool

Create `src/Mcp/ArticleTools.php`:

```php
namespace App\Mcp;

use Cake\ORM\Locator\LocatorAwareTrait;
use Mcp\Capability\Attribute\McpTool;

class ArticleTools
{
    use LocatorAwareTrait;

    /**
     * Lists the titles of the latest articles.
     *
     * @return list<string>
     */
    #[McpTool(name: 'latest_articles')]
    public function latest(int $limit = 5): array
    {
        return $this->fetchTable('Articles')->find()
            ->select(['title'])
            ->order(['created' => 'DESC'])
            ->limit($limit)
            ->all()
            ->extract('title')
            ->toList();
    }
}
```

## Authenticate callers

By default `/mcp` requires an identity. Add an authenticator that reads a Bearer
token, for example with `cakephp/authentication`:

```php
$service->loadIdentifier('Authentication.Token', ['tokenField' => 'api_token']);
$service->loadAuthenticator('Authentication.Token', [
    'header' => 'Authorization',
    'tokenPrefix' => 'Bearer',
]);
```

## Connect Claude

- Claude Code: `claude mcp add --transport http my-app https://example.com/mcp --header "Authorization: Bearer <token>"`
- claude.ai: Customize > Connectors > Add custom connector, with the URL and (where available) a request header. To have people sign in instead, see [OAuth](docs/oauth.md).

## Not available in 1.x

- The example in the 2.x docs that limits requests to the MCP route: CakePHP 4
  has no `RateLimitMiddleware`. Limit them in the web server, or in a middleware
  of your own that asks `McpConfig::isEndpoint($request)`.

## Documentation

- [Features](docs/features.md)
- [Installation](docs/installation.md)
- [Configuration](docs/configuration.md)
- [Writing tools](docs/tools.md)
- [Resources and prompts](docs/resources-and-prompts.md)
- [MCP Apps](docs/apps.md)
- [Authentication](docs/authentication.md)
- [OAuth](docs/oauth.md)
- [Authorization](docs/authorization.md)
- [Testing your tools](docs/testing.md)
- [stdio](docs/stdio.md)
- [Connecting clients](docs/clients.md)
- [Calling other MCP servers](docs/mcp-client.md)
- [Troubleshooting](docs/troubleshooting.md)
- [Protocol conformance](docs/conformance.md)

## License

MIT. Copyright (c) Cake Development Corporation.
