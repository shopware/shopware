<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Json;

/**
 * @internal
 */
#[Package('framework')]
class RectorToolchainTest extends TestCase
{
    public function testRectorUsesThePhpStanVersionOfTheProject(): void
    {
        $root = \dirname(__DIR__, 5);
        $projectRequirements = self::devRequirements($root . '/composer.json');

        static::assertArrayHasKey('phpstan/phpstan', $projectRequirements);
        static::assertSame(
            $projectRequirements['phpstan/phpstan'],
            self::devRequirements($root . '/vendor-bin/rector/composer.json')['phpstan/phpstan'] ?? null,
            'Rector analyses the project with its own PHPStan next to the phpdoc-parser of the project, so it has to pin the PHPStan version of the project',
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function devRequirements(string $composerFile): array
    {
        $requirements = Json::decodeToArray((string) file_get_contents($composerFile))['require-dev'] ?? [];
        static::assertIsArray($requirements);

        return $requirements;
    }
}
