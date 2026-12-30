<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\Baseline;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\Database\MySQLFactory;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\Baseline;
use Shopware\Core\Framework\Migration\Baseline\BaselineDumper;
use Shopware\Core\Framework\Migration\Baseline\BaselineInstaller;
use Shopware\Core\Framework\Migration\Baseline\BaselineLocator;
use Shopware\Core\Framework\Migration\MigrationCollectionLoader;
use Shopware\Core\Framework\Migration\MigrationRuntime;
use Shopware\Core\Framework\Migration\MigrationSource;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Kernel;
use Shopware\Core\Maintenance\System\Service\SetupDatabaseAdapter;

/**
 * @internal
 *
 * A new installation imports the baseline instead of executing the migrations it covers. This test makes sure
 * that both ways lead to the same database: one database is created by all migrations, the other one by the
 * baseline and the migrations that are not part of it.
 *
 * The seeders in src/Core/Migration/Baseline are what is tested here, but the migrations are replayed as well and
 * must not receive coverage from this test.
 */
#[Package('framework')]
#[CoversNothing]
class BaselineParityTest extends TestCase
{
    use EnvTestBehaviour;
    use KernelTestBehaviour;

    private const DATABASE_SUFFIXES = ['_baseline_migrated', '_baseline_imported', '_baseline_imported_again'];

    /**
     * @var list<Connection>
     */
    private array $connections = [];

    public function testManifestsOnlyContainExistingMigrations(): void
    {
        $baselines = $this->locateBaselines(static::getContainer()->get(MigrationCollectionLoader::class));
        static::assertNotSame([], $baselines);

        $covered = 0;
        foreach ($baselines as $baseline) {
            foreach ($baseline->getMigrations() as $class => $creationTimestamp) {
                static::assertTrue(
                    is_subclass_of($class, MigrationStep::class),
                    \sprintf('%s lists "%s", which is no migration. Regenerate the baseline with "bin/console database:dump-baseline".', $baseline->getPath(Baseline::MANIFEST_FILE), $class)
                );
                static::assertSame((new $class())->getCreationTimestamp(), $creationTimestamp, 'Creation timestamp of ' . $class);
                ++$covered;
            }

            // the seeders have to be instantiable without arguments
            foreach ($baseline->getSeeders() as $seeder) {
                static::assertSame([], (new \ReflectionClass($seeder))->getConstructor()?->getParameters() ?? [], $seeder);
            }
        }

        static::assertGreaterThan(900, $covered);
    }

    /**
     * Some migrations create other base data if the installer creates the database, and so do the seeders.
     * The bundles are separate packages, so the core also has to be complete without the baselines of the others.
     */
    #[DataProvider('installationProvider')]
    public function testBaselineCreatesTheSameDatabaseAsTheMigrations(?string $installEnvironment, bool $coreOnly): void
    {
        $this->setEnvVars([MigrationStep::INSTALL_ENVIRONMENT_VARIABLE => $installEnvironment]);

        $version = static::getContainer()->getParameter('kernel.shopware_version');
        $loader = $coreOnly ? $this->createCoreLoader() : static::getContainer()->get(MigrationCollectionLoader::class);
        $migrations = $loader->collectAllForVersion($version)->getMigrationSteps();
        uasort($migrations, static fn (MigrationStep $a, MigrationStep $b): int => [$a->getCreationTimestamp(), $a::class] <=> [$b->getCreationTimestamp(), $b::class]);

        $migrated = $this->createDatabase(self::DATABASE_SUFFIXES[0]);
        $this->migrate($migrated, $migrations);

        $imported = $this->createDatabase(self::DATABASE_SUFFIXES[1]);
        $this->importBaseline($imported, $loader, $version);

        /** @var list<string> $covered */
        $covered = $imported->fetchFirstColumn('SELECT `class` FROM `migration` WHERE `update` IS NOT NULL AND `update_destructive` IS NOT NULL');
        static::assertCount(
            array_sum(array_map(static fn (Baseline $baseline): int => \count($baseline->getMigrations()), $this->locateBaselines($loader))),
            $covered
        );
        static::assertSame([], array_diff($covered, array_keys($migrations)), 'The baseline covers migrations that are not executed for this version.');

        // everything the baseline does not cover is executed on top of it, like in an installation
        $this->migrate($imported, array_diff_key($migrations, array_flip($covered)));

        static::assertSame($this->dumpSchema($migrated), $this->dumpSchema($imported));

        $migratedData = iterator_to_array((new BaselineDumper($migrated))->dumpData());
        $importedData = iterator_to_array((new BaselineDumper($imported))->dumpData());
        static::assertSame([], BaseDataComparator::compare($migratedData, $importedData));

        // Every installation gets its own ids. Only ids the migrations also use for every installation may be fixed.
        $importedAgain = $this->createDatabase(self::DATABASE_SUFFIXES[2]);
        $this->importBaseline($importedAgain, $loader, $version);

        static::assertSame([], array_values(array_diff(
            BaseDataComparator::sharedIds($importedData, iterator_to_array((new BaselineDumper($importedAgain))->dumpData())),
            BaseDataComparator::sharedIds($migratedData, $importedData),
        )), 'The seeders use the same id in every installation, but the migrations generate it.');
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function installationProvider(): iterable
    {
        yield 'web installer' => ['1', false];
        yield 'system:install' => [null, false];
        yield 'system:install with the core only' => [null, true];
    }

    #[After]
    public function dropDatabases(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];

        $connection = static::getContainer()->get(Connection::class);
        foreach (self::DATABASE_SUFFIXES as $suffix) {
            $connection->executeStatement('DROP DATABASE IF EXISTS `' . $connection->getDatabase() . $suffix . '`');
        }
    }

    private function importBaseline(Connection $connection, MigrationCollectionLoader $loader, string $version): void
    {
        // the first baseline belongs to 6.8, until then it is only used if the major version is simulated
        $installed = Feature::fake(
            ['v6.8.0.0'],
            static fn (): bool => (new BaselineInstaller(new BaselineLocator()))->install($connection, $loader, $version)
        );

        static::assertTrue($installed, 'There is no baseline for the version ' . $version);
    }

    /**
     * @return list<Baseline>
     */
    private function locateBaselines(MigrationCollectionLoader $loader): array
    {
        $version = static::getContainer()->getParameter('kernel.shopware_version');

        return (new BaselineLocator())->locate(
            array_keys($loader->collectAllForVersion($version)->getSourceDirectories()),
            max($loader->getLastSafeMajorVersion($version), BaselineLocator::FIRST_BASELINE_MAJOR)
        );
    }

    /**
     * The migrations of an installation that consists of the core only, as the loader of the kernel knows the
     * migrations of all bundles.
     */
    private function createCoreLoader(): MigrationCollectionLoader
    {
        $directory = \dirname((string) (new \ReflectionClass(Kernel::class))->getFileName()) . '/Migration';

        $sources = [new MigrationSource('core', [])];
        foreach (glob($directory . '/V6_*', \GLOB_ONLYDIR) ?: [] as $versionDirectory) {
            $major = basename($versionDirectory);
            $sources[] = new MigrationSource('core.' . $major, [$versionDirectory => 'Shopware\\Core\\Migration\\' . $major]);
        }

        $connection = static::getContainer()->get(Connection::class);
        $logger = new NullLogger();

        return new MigrationCollectionLoader($connection, new MigrationRuntime($connection, $logger), $logger, $sources);
    }

    /**
     * Creates an own database with the base schema, so the shared test database stays untouched.
     */
    private function createDatabase(string $suffix): Connection
    {
        $testConnection = static::getContainer()->get(Connection::class);
        $name = $testConnection->getDatabase() . $suffix;

        $testConnection->executeStatement('DROP DATABASE IF EXISTS `' . $name . '`');
        $testConnection->executeStatement('CREATE DATABASE `' . $name . '` DEFAULT CHARACTER SET utf8mb4 DEFAULT COLLATE utf8mb4_unicode_ci');

        $migrationConnection = MySQLFactory::createMigrationConnection($testConnection);
        $connection = new Connection(
            array_merge($migrationConnection->getParams(), ['dbname' => $name]),
            $migrationConnection->getDriver(),
            $migrationConnection->getConfiguration(),
        );
        $migrationConnection->close();
        $this->connections[] = $connection;

        static::assertTrue((new SetupDatabaseAdapter())->initializeShopwareDb($connection));

        return $connection;
    }

    /**
     * @param array<class-string<MigrationStep>, MigrationStep> $migrations
     */
    private function migrate(Connection $connection, array $migrations): void
    {
        foreach ($migrations as $class => $migration) {
            try {
                $migration->update($connection);
            } catch (\Throwable $e) {
                static::fail(\sprintf('%s::update() failed: %s', $class, $e->getMessage()));
            }
        }

        foreach ($migrations as $class => $migration) {
            try {
                $migration->updateDestructive($connection);
            } catch (\Throwable $e) {
                static::fail(\sprintf('%s::updateDestructive() failed: %s', $class, $e->getMessage()));
            }
        }
    }

    /**
     * @return array<string, string> the definitions of all tables
     */
    private function dumpSchema(Connection $connection): array
    {
        static::assertSame([], $connection->fetchFirstColumn('SELECT `TRIGGER_NAME` FROM information_schema.TRIGGERS WHERE `TRIGGER_SCHEMA` = DATABASE()'));

        $isMariaDb = str_contains((string) $connection->fetchOne('SELECT VERSION()'), 'MariaDB');

        $schema = [];
        foreach ($connection->fetchFirstColumn('SHOW TABLES') as $table) {
            $definition = $connection->fetchAssociative('SHOW CREATE TABLE `' . $table . '`');
            static::assertIsArray($definition);

            // the counter depends on the number of rows that were inserted and deleted on the way
            $definition = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $definition['Create Table']);

            $schema[$table] = $isMariaDb ? $this->normalizeMariaDbDefinition($definition) : $definition;
        }
        ksort($schema);

        return $schema;
    }

    /**
     * The schema of the baseline is dumped from MySQL, where the definitions have to be identical. MariaDB prints
     * a definition closer to how it was written, so the definitions of an imported and a migrated table are
     * equivalent, but not identical. The notations without a meaning are removed here.
     */
    private function normalizeMariaDbDefinition(string $definition): string
    {
        $lines = explode("\n", $definition);
        $options = array_pop($lines);
        $create = array_shift($lines);

        $columns = [];
        $keys = [];
        foreach ($lines as $line) {
            $line = rtrim(trim($line), ',');

            if (str_starts_with($line, '`')) {
                // the display width of an integer and the character set of a string literal do not change the column
                $line = (string) preg_replace('/\b((?:tiny|small|medium|big)?int)\(\d+\)/', '$1', $line);
                $columns[] = str_replace('_utf8mb4\'', '\'', $line);

                continue;
            }

            // "NO ACTION" is the default and the same as "RESTRICT"
            $line = (string) preg_replace('/ ON (?:DELETE|UPDATE) (?:NO ACTION|RESTRICT)/', '', $line);
            // Known deviation: Migration1604502151AddThemePreviewMediaConstraint names the index, not the foreign
            // key. MySQL generates the name of the foreign key, MariaDB uses the name of the index for it.
            $keys[] = str_replace('CONSTRAINT `fk.theme.preview_media_id` FOREIGN KEY', 'CONSTRAINT `theme_ibfk_1` FOREIGN KEY', $line);
        }

        // keys and constraints are printed in the order of their creation
        sort($keys);

        return implode("\n", [$create, ...$columns, ...$keys, $options]);
    }
}
