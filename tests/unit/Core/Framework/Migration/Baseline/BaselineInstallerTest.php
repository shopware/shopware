<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Baseline;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\BaselineInstaller;
use Shopware\Core\Framework\Migration\Baseline\BaselineLocator;
use Shopware\Core\Framework\Migration\MigrationCollection;
use Shopware\Core\Framework\Migration\MigrationCollectionLoader;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 *
 * The baselines of the fixture bundles are described in BaselineLocatorTest.
 */
#[Package('framework')]
#[CoversClass(BaselineInstaller::class)]
class BaselineInstallerTest extends TestCase
{
    private const BUNDLES = __DIR__ . '/_fixtures/bundles';

    /**
     * @var list<array{sql: string, parameters: array<mixed>, inTransaction: bool}>
     */
    private array $statements = [];

    private bool $inTransaction = false;

    /**
     * @var list<string>
     */
    private array $existingTables = [];

    private bool $migrationsExist = false;

    private ?string $failingStatement = null;

    private Connection&Stub $connection;

    protected function setUp(): void
    {
        $this->connection = static::createStub(Connection::class);
        $this->connection->method('executeStatement')->willReturnCallback(function (string $sql, array $parameters = []): int {
            $this->statements[] = ['sql' => $sql, 'parameters' => $parameters, 'inTransaction' => $this->inTransaction];

            if ($this->failingStatement !== null && str_starts_with($sql, $this->failingStatement)) {
                throw new \RuntimeException('Failed: ' . $sql);
            }

            return 1;
        });
        $this->connection->method('transactional')->willReturnCallback(function (\Closure $callback): mixed {
            $this->inTransaction = true;

            try {
                return $callback($this->connection);
            } finally {
                $this->inTransaction = false;
            }
        });
        $this->connection->method('fetchOne')->willReturnCallback(fn (): string|false => $this->migrationsExist ? '1' : false);
        $this->connection->method('fetchFirstColumn')->willReturnCallback(fn (): array => $this->existingTables);
    }

    public function testImportsSchemaSeedsDataAndMarksMigrationsAsExecuted(): void
    {
        $installed = (new BaselineInstaller(new BaselineLocator()))->install(
            $this->connection,
            $this->createLoader(8, ['Core', 'Storefront']),
            '6.8.0.0'
        );

        static::assertTrue($installed);
        static::assertCount(7, $this->statements);

        static::assertSame([
            "-- Fixture of BaselineTest\nSET FOREIGN_KEY_CHECKS = 0",
            "CREATE TABLE `core` (\n  `id` INT COMMENT 'a;b'\n)",
            'CREATE TABLE `core_translation` (`id` INT)',
            'SET FOREIGN_KEY_CHECKS = 1;',
            'CREATE TABLE `storefront` (`id` INT);',
            'INSERT INTO `core` (`id`) VALUES (1)',
        ], array_column(\array_slice($this->statements, 0, 6), 'sql'));

        static::assertSame(
            [false, false, false, false, false, true, true],
            array_column($this->statements, 'inTransaction'),
            'A statement that changes the schema ends a transaction, so only the data is written in one'
        );

        $insert = $this->statements[6];
        static::assertStringStartsWith('INSERT INTO `migration` (`class`, `creation_timestamp`, `update`, `update_destructive`) VALUES', $insert['sql']);

        $rows = array_chunk($insert['parameters'], 4);
        static::assertSame(
            [
                ['Shopware\Core\Migration\V6_3\Migration1536232600First', 1536232600],
                ['Shopware\Core\Migration\V6_7\Migration1700000000Second', 1700000000],
                ['Shopware\Storefront\Migration\V6_3\Migration1536232700Theme', 1536232700],
            ],
            array_map(static fn (array $row): array => [$row[0], (int) $row[1]], $rows)
        );

        $executedAt = $rows[0][2];
        static::assertIsString($executedAt);
        static::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D', $executedAt);
        static::assertSame(
            array_fill(0, 3, [$executedAt, $executedAt]),
            array_map(static fn (array $row): array => [$row[2], $row[3]], $rows),
            'Update and destructive update of every migration are marked as executed'
        );
    }

    public function testDoesNothingWithoutBaseline(): void
    {
        $installed = (new BaselineInstaller(new BaselineLocator()))->install(
            $this->connection,
            $this->createLoader(8, ['Administration', 'Elasticsearch']),
            '6.8.0.0'
        );

        static::assertFalse($installed);
        static::assertSame([], $this->statements);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testBaselineIsNotUsedBeforeItsMajorVersion(): void
    {
        $installed = (new BaselineInstaller(new BaselineLocator()))->install(
            $this->connection,
            $this->createLoader(7, ['Core']),
            '6.7.5.0'
        );

        static::assertFalse($installed);
        static::assertSame([], $this->statements);
    }

    public function testBaselineIsUsedWhenTheMajorVersionIsSimulated(): void
    {
        $installed = (new BaselineInstaller(new BaselineLocator()))->install(
            $this->connection,
            $this->createLoader(7, ['Storefront']),
            '6.7.5.0'
        );

        static::assertTrue($installed);
        static::assertSame('CREATE TABLE `storefront` (`id` INT);', $this->statements[0]['sql']);
    }

    public function testNewerBaselineIsUsedForNewerVersion(): void
    {
        $installed = (new BaselineInstaller(new BaselineLocator()))->install(
            $this->connection,
            $this->createLoader(9, ['Core']),
            '6.9.1.0'
        );

        static::assertTrue($installed);
        static::assertSame('CREATE TABLE `core_9` (`id` INT);', $this->statements[0]['sql']);
    }

    public function testDoesNothingIfMigrationsWereAddedBefore(): void
    {
        $this->migrationsExist = true;

        $installed = (new BaselineInstaller(new BaselineLocator()))->install(
            $this->connection,
            $this->createLoader(8, ['Core']),
            '6.8.0.0'
        );

        static::assertFalse($installed);
        static::assertSame([], $this->statements);
    }

    public function testContinuesAnInterruptedImport(): void
    {
        $this->existingTables = ['migration', 'plugin', 'core'];

        $installed = (new BaselineInstaller(new BaselineLocator()))->install(
            $this->connection,
            $this->createLoader(8, ['Core', 'Storefront']),
            '6.8.0.0'
        );

        static::assertTrue($installed);
        static::assertSame([
            "-- Fixture of BaselineTest\nSET FOREIGN_KEY_CHECKS = 0",
            'CREATE TABLE `core_translation` (`id` INT)',
            'SET FOREIGN_KEY_CHECKS = 1;',
            'CREATE TABLE `storefront` (`id` INT);',
            'INSERT INTO `core` (`id`) VALUES (1)',
        ], array_column(\array_slice($this->statements, 0, 5), 'sql'), 'The table that exists is not created again');
        static::assertStringStartsWith('INSERT INTO `migration`', $this->statements[5]['sql']);
    }

    public function testRemovesItsTablesIfTheImportFails(): void
    {
        try {
            (new BaselineInstaller(new BaselineLocator()))->install(
                $this->connection,
                $this->createLoader(8, ['Core', 'Failing']),
                '6.8.0.0'
            );
            static::fail('The exception of the seeder has to be thrown');
        } catch (\RuntimeException $e) {
            static::assertSame('The seeder failed', $e->getMessage());
        }

        static::assertSame([
            "-- Fixture of BaselineTest\nSET FOREIGN_KEY_CHECKS = 0",
            "CREATE TABLE `core` (\n  `id` INT COMMENT 'a;b'\n)",
            'CREATE TABLE `core_translation` (`id` INT)',
            'SET FOREIGN_KEY_CHECKS = 1;',
            'CREATE TABLE `failing` (`id` INT);',
            'INSERT INTO `core` (`id`) VALUES (1)',
            'SET FOREIGN_KEY_CHECKS = 0',
            'DROP TABLE IF EXISTS `core`',
            'DROP TABLE IF EXISTS `core_translation`',
            'DROP TABLE IF EXISTS `failing`',
            'SET FOREIGN_KEY_CHECKS = 1',
        ], array_column($this->statements, 'sql'), 'No migration is marked as executed, and the tables are removed outside of the transaction');
        static::assertFalse($this->statements[6]['inTransaction']);
    }

    public function testReportsTheErrorOfTheImportIfRemovingTheTablesFailsAsWell(): void
    {
        $this->failingStatement = 'DROP TABLE';

        $this->expectExceptionObject(new \RuntimeException('The seeder failed'));

        (new BaselineInstaller(new BaselineLocator()))->install(
            $this->connection,
            $this->createLoader(8, ['Failing']),
            '6.8.0.0'
        );
    }

    public function testRemovesItsTablesIfTheSchemaCannotBeImported(): void
    {
        $this->failingStatement = 'CREATE TABLE `core_translation`';

        try {
            (new BaselineInstaller(new BaselineLocator()))->install($this->connection, $this->createLoader(8, ['Core']), '6.8.0.0');
            static::fail('The exception of the statement has to be thrown');
        } catch (\RuntimeException $e) {
            static::assertSame('Failed: CREATE TABLE `core_translation` (`id` INT)', $e->getMessage());
        }

        static::assertSame(
            ['SET FOREIGN_KEY_CHECKS = 0', 'DROP TABLE IF EXISTS `core`', 'DROP TABLE IF EXISTS `core_translation`', 'SET FOREIGN_KEY_CHECKS = 1'],
            array_column(\array_slice($this->statements, 3), 'sql')
        );
    }

    /**
     * @param list<string> $bundles
     */
    private function createLoader(int $major, array $bundles): MigrationCollectionLoader&Stub
    {
        $directories = [];
        foreach ($bundles as $bundle) {
            $directories[self::BUNDLES . '/' . $bundle . '/Migration/V6_7'] = 'Shopware\\' . $bundle . '\Migration\V6_7';
        }

        $collection = static::createStub(MigrationCollection::class);
        $collection->method('getSourceDirectories')->willReturn($directories);

        $loader = static::createStub(MigrationCollectionLoader::class);
        $loader->method('getLastSafeMajorVersion')->willReturn($major);
        $loader->method('collectAllForVersion')->willReturn($collection);

        return $loader;
    }
}
