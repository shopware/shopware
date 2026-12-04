<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class RectorToolchainTest extends TestCase
{
    public function testRectorUsesThePhpStanVersionOfTheProject(): void
    {
        $root = \dirname(__DIR__, 5);
        $projectVersion = self::phpStanVersion($root . '/composer.json');

        static::assertIsString($projectVersion);
        static::assertSame(
            $projectVersion,
            self::phpStanVersion($root . '/vendor-bin/rector/composer.json'),
            'Rector analyses the project with its own PHPStan next to the phpdoc-parser of the project, so it has to pin the PHPStan version of the project',
        );
    }

    private static function phpStanVersion(string $composerFile): mixed
    {
        $composer = json_decode((string) file_get_contents($composerFile), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($composer);

        $requireDev = $composer['require-dev'] ?? [];
        static::assertIsArray($requireDev);

        return $requireDev['phpstan/phpstan'] ?? null;
    }
}
