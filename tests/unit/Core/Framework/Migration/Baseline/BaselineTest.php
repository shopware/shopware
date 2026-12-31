<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Baseline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\Baseline;
use Shopware\Core\Framework\Migration\Baseline\BaselineSeeder;
use Shopware\Core\Framework\Migration\MigrationException;
use Shopware\Tests\Unit\Core\Framework\Migration\Baseline\_fixtures\RecordingSeeder;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Baseline::class)]
class BaselineTest extends TestCase
{
    private const COMPLETE = __DIR__ . '/_fixtures/bundles/Core/Migration/Baseline/V6_8';

    public function testBaselineWithAllFilesIsComplete(): void
    {
        $baseline = new Baseline(self::COMPLETE);

        static::assertTrue($baseline->isComplete());
        static::assertSame(self::COMPLETE . '/schema.sql', $baseline->getPath(Baseline::SCHEMA_FILE));
    }

    #[DataProvider('incompleteBaselineProvider')]
    public function testBaselineWithMissingFileIsNotComplete(string $directory): void
    {
        static::assertFalse((new Baseline(__DIR__ . '/_fixtures/incomplete/' . $directory))->isComplete());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function incompleteBaselineProvider(): iterable
    {
        yield 'schema' => ['without-schema'];
        yield 'manifest' => ['without-migrations'];
        yield 'seeders' => ['without-seeders'];
        yield 'directory' => ['missing'];
    }

    public function testSchemaIsSplitIntoStatements(): void
    {
        static::assertSame([
            "-- Fixture of BaselineTest\nSET FOREIGN_KEY_CHECKS = 0",
            "CREATE TABLE `core` (\n  `id` INT COMMENT 'a;b'\n)",
            'CREATE TABLE `core_translation` (`id` INT)',
            'SET FOREIGN_KEY_CHECKS = 1;',
        ], (new Baseline(self::COMPLETE))->getSchemaStatements());
    }

    public function testMissingSchemaThrows(): void
    {
        $baseline = new Baseline(__DIR__ . '/_fixtures/incomplete/without-schema');

        $this->expectExceptionObject(MigrationException::baselineFileNotReadable($baseline->getPath(Baseline::SCHEMA_FILE)));

        $baseline->getSchemaStatements();
    }

    public function testGetMigrations(): void
    {
        static::assertSame([
            'Shopware\Core\Migration\V6_3\Migration1536232600First' => 1536232600,
            'Shopware\Core\Migration\V6_7\Migration1700000000Second' => 1700000000,
        ], (new Baseline(self::COMPLETE))->getMigrations());
    }

    public function testMissingManifestThrows(): void
    {
        $baseline = new Baseline(__DIR__ . '/_fixtures/incomplete/without-migrations');

        $this->expectExceptionObject(MigrationException::baselineFileNotReadable($baseline->getPath(Baseline::MANIFEST_FILE)));

        $baseline->getMigrations();
    }

    #[DataProvider('invalidManifestProvider')]
    public function testInvalidManifestThrows(string $directory, string $reason): void
    {
        $baseline = new Baseline(__DIR__ . '/_fixtures/invalid/' . $directory);

        $this->expectExceptionObject(MigrationException::invalidBaselineFile($baseline->getPath(Baseline::MANIFEST_FILE), $reason));

        $baseline->getMigrations();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidManifestProvider(): iterable
    {
        yield 'no array' => ['no-array', 'Expected the file to return an array.'];
        yield 'list of classes' => ['list-of-classes', 'Expected a list of creation timestamps indexed by migration class name.'];
        yield 'timestamp as string' => ['timestamp-as-string', 'Expected a list of creation timestamps indexed by migration class name.'];
    }

    public function testGetSeeders(): void
    {
        static::assertSame([RecordingSeeder::class], (new Baseline(self::COMPLETE))->getSeeders());
    }

    public function testMissingSeederFileThrows(): void
    {
        $baseline = new Baseline(__DIR__ . '/_fixtures/incomplete/without-seeders');

        $this->expectExceptionObject(MigrationException::baselineFileNotReadable($baseline->getPath(Baseline::SEEDER_FILE)));

        $baseline->getSeeders();
    }

    #[DataProvider('invalidSeederProvider')]
    public function testInvalidSeederFileThrows(string $directory, string $reason): void
    {
        $baseline = new Baseline(__DIR__ . '/_fixtures/invalid/' . $directory);

        $this->expectExceptionObject(MigrationException::invalidBaselineFile($baseline->getPath(Baseline::SEEDER_FILE), $reason));

        $baseline->getSeeders();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidSeederProvider(): iterable
    {
        $noSeeder = \sprintf('Expected a list of classes implementing "%s".', BaselineSeeder::class);

        yield 'no array' => ['no-array', 'Expected the file to return an array.'];
        yield 'no class name' => ['no-class-name', $noSeeder];
        yield 'class is no seeder' => ['no-seeder', $noSeeder];
        yield 'unknown class' => ['unknown-class', $noSeeder];
    }
}
