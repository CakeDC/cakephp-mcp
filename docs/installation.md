# Installation

## Composer

```bash
composer require cakedc/cakephp-mcp:^1.2
```

It installs `mcp/sdk` ^0.9, the official PHP SDK. Require `^1.2`: version 1.0.0
on Packagist is the CakePHP 5 code of 2.0.0, tagged by mistake, and 1.1 has no
OAuth.

The plugin needs PHP 8.2 or 8.3 (CakePHP 4 needs `laminas/laminas-diactoros`
2.x, which stops at PHP 8.3) and CakePHP 4.5.12 or newer, or 4.6.5 or newer:
older ones have known security advisories. It builds on the official `mcp/sdk`.
The `php-http/discovery` Composer plugin is not needed: the plugin passes the
PSR-17 factories of `laminas/laminas-diactoros`, which CakePHP 4 already
requires, to the SDK, so nothing has to be discovered.

## Load the plugin

In `src/Application.php`:

```php
public function bootstrap(): void
{
    parent::bootstrap();
    $this->addPlugin('CakeDC/Mcp');
}
```

## Skip CSRF for the endpoint

MCP clients are not browsers and do not send CSRF tokens. In
`Application::middleware()` let requests to the MCP path through:

```php
use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Cake\Http\ServerRequest;

$csrf = new CsrfProtectionMiddleware();
$csrf->skipCheckCallback(fn (ServerRequest $request): bool => $request->getPath() === '/mcp');

$middlewareQueue->add($csrf);
```

If you change `Mcp.route`, change the path here too.

## OAuth

Remote clients that sign people in (claude.ai connectors, Claude Code, the MCP
Inspector) need `Mcp.auth` set to `oauth` or `external`. Prefer this form of the
skip callback, which follows `Mcp.route`:

```php
use CakeDC\Mcp\McpConfig;

$csrf->skipCheckCallback(fn (ServerRequest $request): bool => McpConfig::isEndpoint($request));
```

`McpConfig::isEndpoint()` is also true for the protected resource metadata
path. That path is only routed for GET and OPTIONS, which the CSRF middleware
never checks (it does not consult the callback for them), so the callback is
not what lets the metadata through; it is the MCP route's POST that needs it.

The setup, the optional packages and `bin/cake mcp check` are described in
[OAuth](oauth.md).

## The route

The plugin connects `/mcp` (methods GET, POST, DELETE and OPTIONS) to its own
controller. GET is routed, but this SDK version answers it with 405 (there is
no standalone server-to-client stream). To use another path:

```php
// config/app_local.php or config/bootstrap.php
Configure::write('Mcp.route', '/api/mcp');
```

To not connect any route (for example when you only use stdio), set it to
`false`:

```php
Configure::write('Mcp.route', false);
```

## Where tools live

By default the plugin scans `src/Mcp/` in your application for classes with
`#[McpTool]`, `#[McpResource]` and `#[McpPrompt]` attributes. Change the
directories with `Mcp.discovery.scanDirs` (paths relative to `ROOT`). See
[Writing tools](tools.md).

If the directory does not exist yet, the endpoint still works and returns an
empty tool list.

### Why symfony/finder is required

The plugin's own code does not use `symfony/finder`, but the SDK's attribute
discovery does, and the SDK only suggests it. Without it the SDK logs a warning,
skips discovery, and the server offers no tools at all. That is why the plugin
requires it. `bin/cake mcp check` fails on its `Discovery` line when
`Mcp.discovery.scanDirs` is set and `symfony/finder` cannot be loaded.

## After deploying new tools

Outside debug mode the discovery result is cached in the `_cake_mcp_` cache
config. After you deploy new or changed tools, clear it:

```bash
bin/cake cache clear _cake_mcp_
```

In debug mode the discovery cache is off, so new tools show up right away.
