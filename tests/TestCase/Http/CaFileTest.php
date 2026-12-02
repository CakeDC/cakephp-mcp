<?php
declare(strict_types=1);

namespace CakeDC\Mcp\Test\TestCase\Http;

use Cake\TestSuite\TestCase;

/**
 * `curl.cainfo` cannot change while PHP runs, so each case is a process of its own.
 */
class CaFileTest extends TestCase
{
    /**
     * The `ssl_cafile` of an MCP client's HTTP client, in a PHP with that `curl.cainfo`.
     */
    private function caFile(string $setting): mixed
    {
        $code = sprintf(
            'require %s; Cake\Core\Configure::write("Mcp.clients.a", ["url" => "https://mcp.example.com/mcp"]);'
            . ' $config = CakeDC\Mcp\Client\ClientConfig::fromConfig("a");'
            . ' echo json_encode((new CakeDC\Mcp\Client\CakeHttpClientFactory())->create($config)->getConfig("ssl_cafile"));',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
        );
        $output = (string)shell_exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, '-d', 'curl.cainfo=' . $setting, '-d', 'display_errors=1', '-r', $code,
        ])));

        return json_decode($output, true, 2, JSON_THROW_ON_ERROR);
    }

    public function testTheAuthoritiesOfPhpIniAreUsed(): void
    {
        $this->assertSame('/etc/company/ca.pem', $this->caFile('/etc/company/ca.pem'));
    }

    public function testWithoutTheSettingCakeUsesItsOwnBundle(): void
    {
        $this->assertNull($this->caFile(''));
    }
}
