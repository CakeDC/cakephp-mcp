<?php
declare(strict_types=1);

namespace CakeDC\Mcp\Test\TestCase;

use Authentication\AuthenticationService;
use Authentication\Authenticator\TokenAuthenticator;
use Authentication\Identifier\IdentifierFactory;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Loads the Bearer token authenticators the documentation shows, on the installed version of cakephp/authentication:
 * it refuses an `identifier` written for the other one.
 */
class BearerExampleTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function pages(): array
    {
        return ['README.md' => ['README.md', 1], 'authentication.md' => ['docs/authentication.md', 2]];
    }

    #[DataProvider('pages')]
    public function testTheExamplesLoad(string $page, int $examples): void
    {
        $docs = (string)file_get_contents(dirname(__DIR__, 2) . '/' . $page);
        $pattern = '/\$service->loadAuthenticator\(\'Authentication\.Token\', \[.*?^ *\]\);$/ms';
        $this->assertSame($examples, preg_match_all($pattern, $docs, $matches));

        foreach ($matches[0] as $code) {
            if (!class_exists(IdentifierFactory::class)) {
                // The form both pages give for cakephp/authentication 3.3.
                $this->assertStringContainsString("['Authentication.Token' => ['tokenField' => 'api_token']]", $docs);
                $code = preg_replace(
                    "/'identifier' => \[\s*'className' => ('[\w.]+'),(.*)\],(\s*\]\);)$/s",
                    "'identifier' => [$1 => [$2]],$3",
                    $code,
                );
            }
            $file = (string)tempnam(sys_get_temp_dir(), 'bearer');
            file_put_contents($file, "<?php\n" . $code);
            $service = new AuthenticationService();
            try {
                include $file;
            } finally {
                unlink($file);
            }
            $this->assertInstanceOf(TokenAuthenticator::class, $service->authenticators()->get('Token'));
        }
    }
}
