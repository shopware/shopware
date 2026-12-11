<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_9;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\Database\MySQLFactory;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationRuntime;
use Shopware\Core\Framework\Migration\MigrationSource;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_9\Migration1796036542RemoveLegacyCheapestPrice;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1796036542RemoveLegacyCheapestPrice::class)]
class Migration1796036542RemoveLegacyCheapestPriceTest extends TestCase
{
    private Connection $connection;

    private string $databaseName;

    private MigrationRuntime $runtime;

    private MigrationSource $source;

    protected function setUp(): void
    {
        $original = MySQLFactory::createMigrationConnection(KernelLifecycleManager::getConnection());
        $this->databaseName = 'cheapest_price_' . Uuid::randomHex();
        $original->executeStatement('CREATE DATABASE `' . $this->databaseName . '`');
        $this->connection = new Connection(
            array_merge($original->getParams(), ['dbname' => $this->databaseName]),
            $original->getDriver(),
            $original->getConfiguration(),
        );
        $originalDatabase = $original->getDatabase();
        static::assertIsString($originalDatabase);
        foreach (['product', 'migration'] as $table) {
            $this->connection->executeStatement('CREATE TABLE `' . $table . '` LIKE ' . $original->getDatabasePlatform()->quoteSingleIdentifier($originalDatabase) . '.`' . $table . '`');
        }
        $original->close();
        $this->runtime = new MigrationRuntime($this->connection, new NullLogger());
        $this->source = new MigrationSource('cheapest-price', [__DIR__ => 'Shopware\\Core\\Migration\\V6_9']);
        $this->connection->insert('migration', [
            'class' => Migration1796036542RemoveLegacyCheapestPrice::class,
            'creation_timestamp' => 1796036542,
        ]);
        if (!TableHelper::columnExists($this->connection, 'product', 'cheapest_price')) {
            $this->connection->executeStatement('ALTER TABLE product ADD COLUMN cheapest_price LONGTEXT NULL');
        }
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP DATABASE `' . $this->databaseName . '`');
        $this->connection->close();
    }

    public function testCopiesRemainingLegacyBytesForEveryVersionAndPreservesMigratedBlobs(): void
    {
        $id = Uuid::randomBytes();
        $legacy = serialize(['text' => "NUL\0 quotes'\" slash\\\r\n\x1a ü", 'custom' => true]);
        $draft = serialize(['draft' => 'different serialized data']);
        $accessor = '{"keep":"existing accessor"}';
        foreach ([[$id, $legacy, null], [$id, $draft, 'stale'], [Uuid::randomBytes(), null, 'already migrated'], [Uuid::randomBytes(), null, null]] as [$productId, $price, $blob]) {
            $this->connection->insert('product', [
                'id' => $productId,
                'version_id' => Uuid::randomBytes(),
                'product_number' => Uuid::randomHex(),
                'stock' => 0,
                'created_at' => '2026-11-30 00:00:00.000',
                'cheapest_price' => $price,
                'cheapest_price_blob' => $blob,
                'cheapest_price_accessor' => $accessor,
            ]);
        }

        $storedAccessor = $this->connection->fetchOne('SELECT cheapest_price_accessor FROM product LIMIT 1');
        $migration = new Migration1796036542RemoveLegacyCheapestPrice();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertTrue(TableHelper::columnExists($this->connection, 'product', 'cheapest_price'));
        $rows = $this->connection->fetchAllAssociative('SELECT cheapest_price, cheapest_price_blob, cheapest_price_accessor FROM product ORDER BY auto_increment');
        static::assertSame([$legacy, $draft, 'already migrated', null], array_column($rows, 'cheapest_price_blob'));
        foreach ($rows as $row) {
            static::assertNull($row['cheapest_price']);
            static::assertSame($storedAccessor, $row['cheapest_price_accessor']);
        }
    }

    public function testPreservesNewBlobWritesWhenDestructiveMigrationRunsLater(): void
    {
        $id = Uuid::randomBytes();
        $this->connection->insert('product', [
            'id' => $id,
            'version_id' => Uuid::randomBytes(),
            'product_number' => 'late-write',
            'stock' => 0,
            'created_at' => '2026-11-30 00:00:00.000',
            'cheapest_price' => serialize('initial'),
        ]);
        $migration = new Migration1796036542RemoveLegacyCheapestPrice();
        static::assertSame([$migration::class], iterator_to_array($this->runtime->migrate($this->source)));
        $latest = serialize("new 6.9 blob price\0");
        $this->connection->update('product', ['cheapest_price_blob' => $latest], ['id' => $id]);

        static::assertSame([$migration::class], iterator_to_array($this->runtime->migrateDestructive($this->source)));
        static::assertSame([], iterator_to_array($this->runtime->migrateDestructive($this->source)));
        $migration->updateDestructive($this->connection);
        $migration->update($this->connection);

        static::assertFalse(TableHelper::columnExists($this->connection, 'product', 'cheapest_price'));
        static::assertSame($latest, $this->connection->fetchOne('SELECT cheapest_price_blob FROM product'));
    }

    public function testCommitsBoundedBatchesAndRetainsSourceOnFailureBeforeRetry(): void
    {
        $this->connection->executeStatement('ALTER TABLE product MODIFY COLUMN cheapest_price_blob VARBINARY(32) NULL');
        $sharedId = Uuid::randomBytes();
        $small = serialize('x');
        $large = serialize(str_repeat('x', 64));
        for ($i = 1; $i <= 51; ++$i) {
            $this->connection->insert('product', [
                'id' => $i === 1 || $i === 51 ? $sharedId : Uuid::randomBytes(),
                'version_id' => Uuid::randomBytes(),
                'auto_increment' => $i,
                'product_number' => 'batch-' . $i,
                'stock' => 0,
                'created_at' => '2026-11-30 00:00:00.000',
                'cheapest_price' => $i <= 50 ? $small : $large,
            ]);
        }
        $migration = new Migration1796036542RemoveLegacyCheapestPrice();

        try {
            iterator_to_array($this->runtime->migrate($this->source));
            static::fail('The oversized blob must fail before the source column is dropped.');
        } catch (DriverException $exception) {
            static::assertSame('22001', $exception->getSQLState());
        }

        static::assertTrue(TableHelper::columnExists($this->connection, 'product', 'cheapest_price'));
        static::assertSame(50, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE cheapest_price_blob = :small', ['small' => $small]));
        static::assertSame(50, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE cheapest_price IS NULL'));
        static::assertNull($this->connection->fetchOne('SELECT cheapest_price_blob FROM product WHERE auto_increment = 51'));

        static::assertNull($this->connection->fetchOne('SELECT `update` FROM migration WHERE class = :class', ['class' => $migration::class]));
        static::assertSame([], $this->runtime->getExecutableDestructiveMigrations($this->source));
        static::assertSame([], iterator_to_array($this->runtime->migrateDestructive($this->source)));
        static::assertTrue(TableHelper::columnExists($this->connection, 'product', 'cheapest_price'));

        $latest = serialize('updated');
        $this->connection->update('product', ['cheapest_price_blob' => $latest], ['auto_increment' => 1]);
        $this->connection->executeStatement('ALTER TABLE product MODIFY COLUMN cheapest_price_blob LONGBLOB NULL');
        static::assertSame([$migration::class], iterator_to_array($this->runtime->migrate($this->source)));
        static::assertSame([$migration::class], iterator_to_array($this->runtime->migrateDestructive($this->source)));

        static::assertFalse(TableHelper::columnExists($this->connection, 'product', 'cheapest_price'));
        static::assertSame($large, $this->connection->fetchOne('SELECT cheapest_price_blob FROM product WHERE auto_increment = 51'));
        static::assertSame($latest, $this->connection->fetchOne('SELECT cheapest_price_blob FROM product WHERE auto_increment = 1'));
        static::assertSame(51, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE cheapest_price_blob IS NOT NULL'));
    }
}
