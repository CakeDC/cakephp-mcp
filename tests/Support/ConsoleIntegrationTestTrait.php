<?php
declare(strict_types=1);

namespace CakeDC\Mcp\Test\Support;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait as CakeConsoleIntegrationTestTrait;

/**
 * CakePHP's console test trait with the exec() of CakePHP 5, so the tests of both lines read the same: each call runs
 * the application's command runner, not the legacy shell dispatcher, and its output starts empty.
 */
trait ConsoleIntegrationTestTrait
{
    use CakeConsoleIntegrationTestTrait {
        exec as private cakeExec;
    }

    /**
     * @param string $command The command.
     * @param array<string> $input What an interactive command reads.
     * @return void
     */
    public function exec(string $command, array $input = []): void
    {
        $this->cleanupConsoleTrait();
        $this->useCommandRunner();
        $this->cakeExec($command, $input);
    }
}
