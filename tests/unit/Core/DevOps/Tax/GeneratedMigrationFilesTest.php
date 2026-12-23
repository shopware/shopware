<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\GeneratedMigrationFiles;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(GeneratedMigrationFiles::class)]
class GeneratedMigrationFilesTest extends TestCase
{
    #[DataProvider('pathProvider')]
    public function testIsGenerated(string $path, bool $expected): void
    {
        static::assertSame($expected, GeneratedMigrationFiles::isGenerated($path));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function pathProvider(): iterable
    {
        yield 'migration' => ['src/Core/Migration/V6_6/Migration1700000000DefaultTaxRates.php', true];
        yield 'migration test' => ['tests/migration/Core/V6_6/Migration1700000000DefaultTaxRatesTest.php', true];
        yield 'other migration' => ['src/Core/Migration/V6_6/Migration1700000000AddColumn.php', false];
        yield 'migration in other directory' => ['src/Core/Migration/V6_7/Migration1700000000DefaultTaxRates.php', false];
        yield 'migration without timestamp' => ['src/Core/Migration/V6_6/MigrationDefaultTaxRates.php', false];
        yield 'nested path' => ['src/Core/Migration/V6_6/sub/Migration1700000000DefaultTaxRates.php', false];
        yield 'trailing newline' => ["src/Core/Migration/V6_6/Migration1700000000DefaultTaxRates.php\n", false];
    }

    public function testListsGeneratedFilesInTheWorkingTree(): void
    {
        static::assertSame(
            ['src/Core/Migration/V6_6/Migration1700000000DefaultTaxRates.php'],
            (new GeneratedMigrationFiles())->inWorkingTree(__DIR__ . '/_fixtures/generated-migrations')
        );
    }

    public function testListsNothingWithoutDirectories(): void
    {
        static::assertSame([], (new GeneratedMigrationFiles())->inWorkingTree(__DIR__ . '/_fixtures/nowhere'));
    }
}
