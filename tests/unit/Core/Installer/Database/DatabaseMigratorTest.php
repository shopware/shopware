<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Installer\Database;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\BaselineInstaller;
use Shopware\Core\Framework\Migration\MigrationCollection;
use Shopware\Core\Framework\Migration\MigrationCollectionLoader;
use Shopware\Core\Framework\Update\Services\VersionHistory;
use Shopware\Core\Installer\Database\DatabaseMigrator;
use Shopware\Core\Installer\Database\MigrationCollectionFactory;
use Shopware\Core\Installer\Requirements\IniConfigReader;
use Shopware\Core\Kernel;
use Shopware\Core\Maintenance\System\Service\SetupDatabaseAdapter;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DatabaseMigrator::class)]
class DatabaseMigratorTest extends TestCase
{
    private MockObject&SetupDatabaseAdapter $setupAdapter;

    private Connection&Stub $connection;

    private MockObject&MigrationCollection $migrationCollection;

    private MockObject&IniConfigReader $iniConfigReader;

    private MockObject&BaselineInstaller $baselineInstaller;

    private MockObject&MigrationCollectionLoader $migrationLoader;

    private string $maxExecutionTime = '10';

    private DatabaseMigrator $databaseMigrator;

    protected function setUp(): void
    {
        $this->setupAdapter = $this->createMock(SetupDatabaseAdapter::class);

        $this->connection = static::createStub(Connection::class);

        $this->migrationCollection = $this->createMock(MigrationCollection::class);

        $this->migrationLoader = $migrationLoader = $this->createMock(MigrationCollectionLoader::class);
        $migrationLoader->expects($this->once())
            ->method('collectAllForVersion')
            ->with(Kernel::SHOPWARE_FALLBACK_VERSION)
            ->willReturn($this->migrationCollection);

        $this->baselineInstaller = $this->createMock(BaselineInstaller::class);

        $migrationCollectorFactory = $this->createMock(MigrationCollectionFactory::class);
        $migrationCollectorFactory
            ->expects($this->once())
            ->method('getMigrationCollectionLoader')
            ->with($this->connection)
            ->willReturn($migrationLoader);

        $this->iniConfigReader = $this->createMock(IniConfigReader::class);
        $this->iniConfigReader
            ->expects($this->once())
            ->method('get')
            ->with('max_execution_time')
            ->willReturnCallback(fn (): string => $this->maxExecutionTime);

        $this->databaseMigrator = new DatabaseMigrator(
            $this->setupAdapter,
            $migrationCollectorFactory,
            Kernel::SHOPWARE_FALLBACK_VERSION,
            $this->iniConfigReader,
            new NativeClock(),
            $this->baselineInstaller,
        );
    }

    public function testInitialMigrate(): void
    {
        $order = [];

        $this->setupAdapter->expects($this->once())
            ->method('initializeShopwareDb')
            ->with($this->connection)
            ->willReturn(true);

        $this->baselineInstaller->expects($this->once())
            ->method('install')
            ->with($this->connection, $this->migrationLoader, Kernel::SHOPWARE_FALLBACK_VERSION)
            ->willReturnCallback(static function () use (&$order): bool {
                $order[] = 'baseline';

                // there is no baseline for this version
                return false;
            });

        $this->migrationCollection->expects($this->once())
            ->method('sync')
            ->willReturnCallback(static function () use (&$order): void {
                $order[] = 'sync';
            });

        $this->migrationCollection->expects($this->once())
            ->method('migrateInSteps')
            ->with(null, 1)
            ->willReturnCallback(static fn () => yield 'migration');

        $this->migrationCollection->expects($this->never())
            ->method('migrateDestructiveInSteps');

        $this->migrationCollection->expects($this->once())
            ->method('getTotalMigrationCount')
            ->willReturn(5);

        $this->migrationCollection->expects($this->once())
            ->method('getExecutableDestructiveMigrations')
            ->willReturn(['migration']);

        $this->connection->method('executeStatement')->willReturnCallback(
            static fn (): never => static::fail('The install must not be recorded before all migrations ran.')
        );

        $result = $this->databaseMigrator->migrate(0, $this->connection);

        static::assertSame([
            'offset' => 1,
            'total' => 10,
            'isFinished' => false,
        ], $result);
        static::assertSame(['baseline', 'sync'], $order);
    }

    public function testBaselineReplacesTheMigrationsItCovers(): void
    {
        $this->setupAdapter->expects($this->once())
            ->method('initializeShopwareDb')
            ->with($this->connection)
            ->willReturn(true);

        $this->baselineInstaller->expects($this->once())
            ->method('install')
            ->with($this->connection, $this->migrationLoader, Kernel::SHOPWARE_FALLBACK_VERSION)
            ->willReturn(true);

        $this->migrationCollection->expects($this->once())->method('sync');
        $this->migrationCollection->method('getTotalMigrationCount')->willReturn(5);
        $this->migrationCollection->expects($this->once())->method('getExecutableMigrations')->willReturn([]);
        $this->migrationCollection->expects($this->once())->method('migrateInSteps')->willReturn($this->emptyGenerator());
        $this->migrationCollection->expects($this->once())->method('migrateDestructiveInSteps')->willReturn($this->emptyGenerator());
        $this->migrationCollection->expects($this->once())->method('getExecutableDestructiveMigrations')->willReturn([]);

        $result = $this->databaseMigrator->migrate(0, $this->connection);

        static::assertSame([
            'offset' => 10,
            'total' => 10,
            'isFinished' => true,
        ], $result);
    }

    public function testMigrationsAddedAfterTheBaselineAreExecuted(): void
    {
        $this->setupAdapter->expects($this->once())->method('initializeShopwareDb')->willReturn(true);
        $this->baselineInstaller->expects($this->once())->method('install')->willReturn(true);

        $this->migrationCollection->expects($this->once())->method('sync');
        $this->migrationCollection->method('getTotalMigrationCount')->willReturn(5);
        $this->migrationCollection->expects($this->once())->method('getExecutableMigrations')->willReturn(['first', 'second']);
        $this->migrationCollection->expects($this->exactly(3))
            ->method('migrateInSteps')
            ->with(null, 1)
            ->willReturnOnConsecutiveCalls(
                $this->nonEmptyGenerator(),
                $this->nonEmptyGenerator(),
                $this->emptyGenerator(),
            );
        $this->migrationCollection->expects($this->exactly(2))
            ->method('migrateDestructiveInSteps')
            ->with(null, 1)
            ->willReturnOnConsecutiveCalls(
                $this->nonEmptyGenerator(),
                $this->emptyGenerator(),
            );
        $this->migrationCollection->expects($this->once())->method('getExecutableDestructiveMigrations')->willReturn(['second']);

        $result = $this->databaseMigrator->migrate(0, $this->connection);

        // 3 of 5 migrations are covered by the baseline, 2 updates and 1 destructive update were executed
        static::assertSame([
            'offset' => 9,
            'total' => 10,
            'isFinished' => false,
        ], $result);
    }

    public function testExistingDatabaseIsLeftToTheBaselineInstaller(): void
    {
        $this->setupAdapter->expects($this->once())
            ->method('initializeShopwareDb')
            ->with($this->connection)
            ->willReturn(false);

        // it continues an import the last request did not finish, and does nothing if migrations were executed before
        $this->baselineInstaller->expects($this->once())
            ->method('install')
            ->with($this->connection, $this->migrationLoader, Kernel::SHOPWARE_FALLBACK_VERSION)
            ->willReturn(false);

        $this->migrationCollection->expects($this->once())->method('sync');
        $this->migrationCollection->method('migrateInSteps')->willReturnCallback(static fn () => yield 'migration');
        $this->migrationCollection->method('getTotalMigrationCount')->willReturn(5);
        $this->migrationCollection->method('getExecutableDestructiveMigrations')->willReturn(['migration']);

        $result = $this->databaseMigrator->migrate(0, $this->connection);

        static::assertFalse($result['isFinished']);
    }

    public function testUnfinishedMigration(): void
    {
        $this->baselineInstaller->expects($this->never())->method('install');

        $this->setupAdapter->expects($this->never())
            ->method('initializeShopwareDb')
            ->with($this->connection);

        $this->migrationCollection->expects($this->never())
            ->method('sync');

        $this->migrationCollection->expects($this->exactly(2))
            ->method('migrateInSteps')
            ->with(null, 1)
            ->willReturnOnConsecutiveCalls(
                $this->nonEmptyGenerator(),
                $this->emptyGenerator(),
            );

        $this->migrationCollection->expects($this->exactly(2))
            ->method('migrateDestructiveInSteps')
            ->with(null, 1)
            ->willReturnOnConsecutiveCalls(
                $this->nonEmptyGenerator(),
                $this->emptyGenerator(),
            );

        $this->migrationCollection->expects($this->once())
            ->method('getTotalMigrationCount')
            ->willReturn(5);

        $this->migrationCollection->expects($this->once())
            ->method('getExecutableDestructiveMigrations')
            ->willReturn(['migration']);

        $result = $this->databaseMigrator->migrate(1, $this->connection);

        static::assertSame([
            'offset' => 3,
            'total' => 10,
            'isFinished' => false,
        ], $result);
    }

    #[DataProvider('maxExecutionTimeProvider')]
    public function testFinishedMigration(string $maxExecutionTime): void
    {
        $this->maxExecutionTime = $maxExecutionTime;

        $this->baselineInstaller->expects($this->never())->method('install');

        $this->setupAdapter->expects($this->never())
            ->method('initializeShopwareDb')
            ->with($this->connection);

        $this->migrationCollection->expects($this->never())
            ->method('sync');

        $this->migrationCollection->expects($this->exactly(3))
            ->method('migrateInSteps')
            ->with(null, 1)
            ->willReturnOnConsecutiveCalls(
                $this->nonEmptyGenerator(),
                $this->nonEmptyGenerator(),
                $this->emptyGenerator(),
            );

        $this->migrationCollection->expects($this->exactly(3))
            ->method('migrateDestructiveInSteps')
            ->with(null, 1)
            ->willReturnOnConsecutiveCalls(
                $this->nonEmptyGenerator(),
                $this->nonEmptyGenerator(),
                $this->emptyGenerator(),
            );

        $this->migrationCollection->expects($this->once())
            ->method('getTotalMigrationCount')
            ->willReturn(5);

        $this->migrationCollection->expects($this->once())
            ->method('getExecutableDestructiveMigrations')
            ->willReturn([]);

        $writtenConfig = [];
        $this->connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use (&$writtenConfig): int {
                $writtenConfig[$params['key']] = json_decode($params['value'], true);

                return 1;
            }
        );

        $result = $this->databaseMigrator->migrate(6, $this->connection);

        static::assertSame([
            'offset' => 10,
            'total' => 10,
            'isFinished' => true,
        ], $result);
        static::assertSame(
            [[Kernel::SHOPWARE_FALLBACK_VERSION, 'install']],
            array_map(
                static fn (array $entry): array => [$entry['version'], $entry['type']],
                $writtenConfig[VersionHistory::STORAGE_KEY],
            ),
        );
    }

    public static function maxExecutionTimeProvider(): \Generator
    {
        yield 'configured above installer cap' => ['10'];
        yield 'unlimited php runtime' => ['0'];
        yield 'unlimited php runtime from cli option' => ['-1'];
    }

    /**
     * @return \Generator<string>
     */
    private function nonEmptyGenerator(): \Generator
    {
        yield 'migration';
    }

    /**
     * @return \Generator<null>
     */
    private function emptyGenerator(): \Generator
    {
        yield from [];
    }
}
