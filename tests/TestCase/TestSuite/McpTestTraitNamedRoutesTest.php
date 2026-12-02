<?php
declare(strict_types=1);

namespace CakeDC\Mcp\Test\TestCase\TestSuite;

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\Routing\Router;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use CakeDC\Mcp\TestSuite\McpTestTrait;

/**
 * CakePHP 4 keeps the routes between two applications built in one test and refuses to connect a name twice, so an
 * application whose `routes()` names a route needs McpTestTrait to start each server with no routes.
 */
class McpTestTraitNamedRoutesTest extends TestCase
{
    use IntegrationTestTrait;
    use McpTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::drop('mcp_sessions');
        Cache::setConfig('mcp_sessions', ['className' => ArrayEngine::class]);
        Configure::write('TestApp.namedRoute', true);
        Configure::write('Mcp.discovery.scanDirs', ['src/Mcp', 'src/McpExtra']);
    }

    protected function tearDown(): void
    {
        Cache::drop('mcp_sessions');
        Router::reload();
        parent::tearDown();
    }

    public function testAnApplicationWithNamedRoutesCanCallToolsTwice(): void
    {
        $this->mcpCallTool('echo', ['text' => 'one']);
        $this->assertMcpToolSucceeded();
        $this->assertSame('one', $this->mcpResultText());

        $this->mcpCallTool('echo', ['text' => 'two']);
        $this->assertMcpToolSucceeded();
        $this->assertSame('two', $this->mcpResultText());

        $this->mcpCallTool('article_permalink', ['id' => 5]);
        $this->assertMcpToolSucceeded();
        $this->assertSame('/read/5', $this->mcpResultText());
    }

    public function testAToolCanBeCalledAfterARequest(): void
    {
        $this->get('/no-such-page');
        $this->mcpCallTool('article_permalink', ['id' => 5]);

        $this->assertMcpToolSucceeded();
        $this->assertSame('/read/5', $this->mcpResultText());
    }

    /**
     * An application adds its URL filters in config/bootstrap.php, which CakePHP loads once per process: they have to
     * stay when the routes are connected again.
     */
    public function testTheUrlFiltersOfTheApplicationStay(): void
    {
        Router::addUrlFilter(fn(array $params): array => $params + ['?' => ['lang' => 'es']]);

        $this->mcpCallTool('article_permalink', ['id' => 5]);
        $this->assertSame('/read/5?lang=es', $this->mcpResultText());

        $this->mcpCallTool('article_permalink', ['id' => 6]);
        $this->assertSame('/read/6?lang=es', $this->mcpResultText());
    }
}
