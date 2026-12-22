<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\Framework\Log\Package;

/**
 * Locates the generated default tax rates migrations and their tests.
 *
 * @internal
 */
#[Package('checkout')]
class GeneratedMigrationFiles
{
    final public const MIGRATION_DIRECTORY = 'src/Core/Migration/V6_6';

    final public const TEST_DIRECTORY = 'tests/migration/Core/V6_6';

    private const PATTERN = '#^(' . self::MIGRATION_DIRECTORY . '/Migration\d+DefaultTaxRates|' . self::TEST_DIRECTORY . '/Migration\d+DefaultTaxRatesTest)\.php\z#';

    public static function isGenerated(string $relativePath): bool
    {
        return preg_match(self::PATTERN, $relativePath) === 1;
    }

    /**
     * @return list<string> paths relative to the project directory
     */
    public function inWorkingTree(string $projectDir): array
    {
        $files = [];
        foreach ([self::MIGRATION_DIRECTORY, self::TEST_DIRECTORY] as $directory) {
            foreach (glob($projectDir . '/' . $directory . '/Migration*DefaultTaxRates*.php') ?: [] as $path) {
                $relative = $directory . '/' . basename($path);
                if (self::isGenerated($relative)) {
                    $files[] = $relative;
                }
            }
        }

        return $files;
    }
}
