<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Baseline;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\AbstractBaselineSeeder;
use Shopware\Core\Framework\Migration\MigrationException;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Tests\Unit\Core\Framework\Migration\Baseline\_fixtures\DefaultDirectory\Seeder\TaxSeeder;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AbstractBaselineSeeder::class)]
class AbstractBaselineSeederTest extends TestCase
{
    use EnvTestBehaviour;

    private const DATA_DIRECTORY = __DIR__ . '/_fixtures/data';

    /**
     * @var list<array{string, array<mixed>}>
     */
    private array $statements = [];

    /**
     * @var list<string>
     */
    private array $queries = [];

    private Connection&Stub $connection;

    private TestSeeder $seeder;

    protected function setUp(): void
    {
        $this->connection = static::createStub(Connection::class);
        $this->connection->method('executeStatement')->willReturnCallback(function (string $sql, array $parameters = []): int {
            $this->statements[] = [$sql, $parameters];

            return 1;
        });
        $this->connection->method('fetchAllKeyValue')->willReturnCallback(function (string $sql): array {
            $this->queries[] = $sql;

            return str_contains($sql, '`language`')
                ? ['en-GB' => 'language-en', 'de-DE' => 'language-de']
                : ['DE' => 'id-of-DE', 'AT' => 'id-of-AT'];
        });

        $this->seeder = new TestSeeder(self::DATA_DIRECTORY);
    }

    public function testLoadReturnsTheContentOfADataFile(): void
    {
        static::assertSame(['EUR', 'USD', 'GBP'], array_keys($this->seeder->loadData('currency')));
    }

    #[DataProvider('invalidDataFileProvider')]
    public function testLoadThrowsForMissingOrInvalidDataFile(string $name): void
    {
        $this->expectExceptionObject(MigrationException::invalidBaselineFile(
            self::DATA_DIRECTORY . '/' . $name . '.php',
            'Expected the file to return an array.'
        ));

        $this->seeder->loadData($name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDataFileProvider(): iterable
    {
        yield 'file does not exist' => ['missing'];
        yield 'file returns no array' => ['invalid'];
    }

    public function testDataIsLoadedFromTheDataDirectoryOfTheBaselineByDefault(): void
    {
        (new TaxSeeder())->seed($this->connection);

        static::assertCount(1, $this->statements);
        static::assertSame('INSERT INTO `tax` (`id`, `name`, `tax_rate`, `created_at`) VALUES (?, ?, ?, ?)', $this->statements[0][0]);
        static::assertSame(['Standard rate', 19.0], \array_slice($this->statements[0][1], 1, 2));
    }

    public function testReadFile(): void
    {
        static::assertSame("<p>{{ content }}</p>\n", $this->seeder->readContent(self::DATA_DIRECTORY . '/content.html.twig'));
    }

    public function testReadFileThrowsForMissingFile(): void
    {
        $this->expectExceptionObject(MigrationException::baselineFileNotReadable(self::DATA_DIRECTORY . '/missing.html.twig'));

        $this->seeder->readContent(self::DATA_DIRECTORY . '/missing.html.twig');
    }

    public function testIdsAreRandom(): void
    {
        static::assertTrue(Uuid::isValid(Uuid::fromBytesToHex($this->seeder->createId())));
        static::assertNotSame($this->seeder->createId(), $this->seeder->createId());
        static::assertSame(Defaults::LIVE_VERSION, Uuid::fromBytesToHex($this->seeder->getLiveVersion()));
    }

    #[DataProvider('installationProvider')]
    public function testIsInstallation(string|bool|null $value, bool $expected): void
    {
        $this->setEnvVars([MigrationStep::INSTALL_ENVIRONMENT_VARIABLE => $value]);

        static::assertSame($expected, $this->seeder->createdByInstaller());
    }

    /**
     * @return iterable<string, array{string|bool|null, bool}>
     */
    public static function installationProvider(): iterable
    {
        yield 'installer' => ['1', true];
        yield 'explicitly no installer' => ['0', false];
        yield 'command line' => [null, false];
    }

    public function testInsertConvertsValuesAndSetsCreatedAt(): void
    {
        $this->seeder->insertRow($this->connection, 'tax', [
            'id' => 'id',
            'tax_rate' => 19.0,
            'active' => true,
            'position' => null,
            'custom_fields' => new \stdClass(),
            'payload' => ['rate' => 7.0, 'path' => 'a/b', 'name' => 'ä'],
        ]);

        static::assertCount(1, $this->statements);
        [$sql, $values] = $this->statements[0];

        static::assertSame('INSERT INTO `tax` (`id`, `tax_rate`, `active`, `position`, `custom_fields`, `payload`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?)', $sql);
        static::assertSame(['id', 19.0, 1, null, '{}', '{"rate":7.0,"path":"a/b","name":"ä"}'], \array_slice($values, 0, 6));
        static::assertIsString($values[6]);
        static::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/D', $values[6]);
    }

    public function testInsertMarksRowAsUpdated(): void
    {
        $this->seeder->insertRow($this->connection, 'tax', ['id' => 'id', 'updated_at' => true]);
        $this->seeder->insertRow($this->connection, 'tax', ['id' => 'id', 'updated_at' => null]);

        [$sql, $values] = $this->statements[0];
        static::assertSame('INSERT INTO `tax` (`id`, `updated_at`, `created_at`) VALUES (?, ?, ?)', $sql);
        static::assertIsString($values[1]);
        static::assertSame($values[2], $values[1], 'A row a migration has changed counts as updated when it was created');

        static::assertNull($this->statements[1][1][1]);
    }

    public function testInsertKeepsGivenCreatedAt(): void
    {
        $this->seeder->insertRow($this->connection, 'tax', ['id' => 'id', 'created_at' => '2020-01-01 00:00:00.000']);

        static::assertSame([['INSERT INTO `tax` (`id`, `created_at`) VALUES (?, ?)', ['id', '2020-01-01 00:00:00.000']]], $this->statements);
    }

    public function testInsertIntoTableWithoutCreatedAt(): void
    {
        $this->seeder->insertRow($this->connection, 'tax_rule_mapping', ['tax_id' => 'id'], false);

        static::assertSame([['INSERT INTO `tax_rule_mapping` (`tax_id`) VALUES (?)', ['id']]], $this->statements);
    }

    public function testInsertEntitiesCreatesIdsAndTranslations(): void
    {
        $ids = $this->seeder->insertAll($this->connection, 'currency', 'iso_code', $this->seeder->loadData('currency'), ['EUR' => 'fixed-id']);

        static::assertSame(['EUR', 'USD', 'GBP'], array_keys($ids));
        static::assertSame('fixed-id', $ids['EUR']);
        static::assertTrue(Uuid::isValid(Uuid::fromBytesToHex($ids['USD'])));
        static::assertNotSame($ids['USD'], $ids['GBP']);

        static::assertSame([
            'INSERT INTO `currency` (`id`, `iso_code`, `factor`, `created_at`) VALUES (?, ?, ?, ?)',
            'INSERT INTO `currency_translation` (`currency_id`, `language_id`, `name`, `created_at`) VALUES (?, ?, ?, ?)',
            'INSERT INTO `currency_translation` (`currency_id`, `language_id`, `name`, `created_at`) VALUES (?, ?, ?, ?)',
            'INSERT INTO `currency` (`id`, `iso_code`, `factor`, `created_at`) VALUES (?, ?, ?, ?)',
            'INSERT INTO `currency_translation` (`currency_id`, `language_id`, `name`, `created_at`) VALUES (?, ?, ?, ?)',
            'INSERT INTO `currency` (`id`, `iso_code`, `factor`, `created_at`) VALUES (?, ?, ?, ?)',
        ], array_column($this->statements, 0));

        static::assertSame(['fixed-id', 'EUR', 1], \array_slice($this->statements[0][1], 0, 3));
        static::assertSame(['fixed-id', 'language-en', 'Euro'], \array_slice($this->statements[1][1], 0, 3));
        static::assertSame(['fixed-id', 'language-de', 'Euro (de)'], \array_slice($this->statements[2][1], 0, 3));
        static::assertSame([$ids['USD'], 'language-en', 'US-Dollar'], \array_slice($this->statements[4][1], 0, 3));

        static::assertCount(1, $this->queries, 'The languages are only fetched once');
    }

    public function testFetchIds(): void
    {
        static::assertSame(
            ['DE' => 'id-of-DE', 'AT' => 'id-of-AT'],
            $this->seeder->fetchAllIds($this->connection, 'country', 'iso')
        );
        static::assertSame(['SELECT `iso`, `id` FROM `country`'], $this->queries);
    }

    public function testResolveReferences(): void
    {
        $empty = new \stdClass();

        $resolved = $this->seeder->resolveDocument($this->connection, [
            'countryId' => '@country:DE',
            'ids' => ['@id:1', '@id:2', '@id:1'],
            'text' => '{"countryIds":["{@country:DE}","{@country:AT}"],"id":"{@id:2}"}',
            'plain' => 'mail@example.com',
            'number' => 5,
            'empty' => $empty,
        ]);

        static::assertIsArray($resolved);
        static::assertSame('id-of-DE', $resolved['countryId']);
        static::assertSame('mail@example.com', $resolved['plain']);
        static::assertSame(5, $resolved['number']);
        static::assertSame($empty, $resolved['empty']);

        static::assertIsArray($resolved['ids']);
        [$first, $second, $third] = $resolved['ids'];
        static::assertIsString($first);
        static::assertIsString($second);
        static::assertTrue(Uuid::isValid($first));
        static::assertTrue(Uuid::isValid($second));
        static::assertNotSame($first, $second);
        static::assertSame($first, $third, 'The same reference stands for the same new id');
        static::assertSame('{"countryIds":["id-of-DE","id-of-AT"],"id":"' . $second . '"}', $resolved['text']);

        static::assertSame(['SELECT `iso`, `id` FROM `country`'], $this->queries, 'The referenced entities are only fetched once');
    }

    public function testNewIdsAreNotSharedBetweenDocuments(): void
    {
        static::assertNotSame(
            $this->seeder->resolveDocument($this->connection, '@id:1'),
            $this->seeder->resolveDocument($this->connection, '@id:1')
        );
    }

    public function testUnknownReferenceThrows(): void
    {
        $this->expectExceptionObject(MigrationException::logicError('The baseline data references the unknown country "XX".'));

        $this->seeder->resolveDocument($this->connection, ['@country:XX']);
    }

    public function testUnknownReferencedEntityThrows(): void
    {
        $this->expectExceptionObject(MigrationException::logicError('The baseline data references the unknown entity "unknown".'));

        $this->seeder->resolveDocument($this->connection, '@unknown:key');
    }
}

/**
 * Makes the helpers of the base class callable for the test
 *
 * @internal
 */
class TestSeeder extends AbstractBaselineSeeder
{
    public function __construct(private readonly string $dataDirectory)
    {
    }

    public function seed(Connection $connection): void
    {
    }

    /**
     * @return array<array-key, mixed>
     */
    public function loadData(string $name): array
    {
        return $this->load($name);
    }

    public function readContent(string $path): string
    {
        return $this->readFile($path);
    }

    public function createdByInstaller(): bool
    {
        return $this->isInstallation();
    }

    public function createId(): string
    {
        return $this->id();
    }

    public function getLiveVersion(): string
    {
        return $this->liveVersion();
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertRow(Connection $connection, string $table, array $row, bool $withCreatedAt = true): void
    {
        $this->insert($connection, $table, $row, $withCreatedAt);
    }

    /**
     * @param array<array-key, mixed> $entities
     * @param array<string, string> $fixedIds
     *
     * @return array<array-key, string>
     */
    public function insertAll(Connection $connection, string $table, string $keyColumn, array $entities, array $fixedIds = []): array
    {
        return $this->insertEntities($connection, $table, $keyColumn, $entities, $fixedIds);
    }

    public function resolveDocument(Connection $connection, mixed $document): mixed
    {
        return $this->resolveReferences($connection, $document);
    }

    /**
     * @return array<string, string>
     */
    public function fetchAllIds(Connection $connection, string $table, string $keyColumn): array
    {
        return $this->fetchIds($connection, $table, $keyColumn);
    }

    protected function getDataDirectory(): string
    {
        return $this->dataDirectory;
    }

    protected function getReferenceQueries(): array
    {
        return ['country' => 'SELECT `iso`, `id` FROM `country`'];
    }
}
