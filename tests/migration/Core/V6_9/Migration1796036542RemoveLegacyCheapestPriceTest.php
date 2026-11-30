<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_9;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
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

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->connection->executeStatement('CREATE TEMPORARY TABLE product_migration_test LIKE product');
        $this->connection->executeStatement('ALTER TABLE product_migration_test RENAME TO product');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE migration_copy_test LIKE migration');
        $this->connection->executeStatement('ALTER TABLE migration_copy_test RENAME TO migration');
        $this->connection->insert('migration', [
            'class' => Migration1796036542RemoveLegacyCheapestPrice::class,
            'creation_timestamp' => 1796036542,
        ]);
        if (!$this->connection->fetchOne('SHOW COLUMNS FROM product WHERE Field = \'cheapest_price\'')) {
            $this->connection->executeStatement('ALTER TABLE product ADD COLUMN cheapest_price LONGTEXT NULL');
        }
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TEMPORARY TABLE product');
        $this->connection->executeStatement('DROP TEMPORARY TABLE migration');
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

        static::assertSame('cheapest_price', $this->connection->fetchOne('SHOW COLUMNS FROM product WHERE Field = \'cheapest_price\''));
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
        $migration->update($this->connection);
        // MigrationRuntime records completion only after update() returns successfully.
        $this->connection->update('migration', ['`update`' => '2026-11-30 00:00:00.000'], ['class' => $migration::class]);
        $latest = serialize("new 6.9 blob price\0");
        $this->connection->update('product', ['cheapest_price_blob' => $latest], ['id' => $id]);

        $migration->updateDestructive($this->connection);
        $migration->updateDestructive($this->connection);
        $migration->update($this->connection);

        static::assertFalse($this->connection->fetchOne('SHOW COLUMNS FROM product WHERE Field = \'cheapest_price\''));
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
            $migration->update($this->connection);
            static::fail('The oversized blob must fail before the source column is dropped.');
        } catch (DriverException $exception) {
            static::assertSame('22001', $exception->getSQLState());
        }

        static::assertSame('cheapest_price', $this->connection->fetchOne('SHOW COLUMNS FROM product WHERE Field = \'cheapest_price\''));
        static::assertSame(50, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE cheapest_price_blob = :small', ['small' => $small]));
        static::assertSame(50, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE cheapest_price IS NULL'));
        static::assertNull($this->connection->fetchOne('SELECT cheapest_price_blob FROM product WHERE auto_increment = 51'));

        try {
            $migration->updateDestructive($this->connection);
            static::fail('The destructive step must complete the pending copy before dropping the source.');
        } catch (DriverException $exception) {
            static::assertSame('22001', $exception->getSQLState());
        }
        static::assertSame('cheapest_price', $this->connection->fetchOne('SHOW COLUMNS FROM product WHERE Field = \'cheapest_price\''));

        $latest = serialize('updated');
        $this->connection->update('product', ['cheapest_price_blob' => $latest], ['auto_increment' => 1]);
        $this->connection->executeStatement('ALTER TABLE product MODIFY COLUMN cheapest_price_blob LONGBLOB NULL');
        $migration->updateDestructive($this->connection);

        static::assertFalse($this->connection->fetchOne('SHOW COLUMNS FROM product WHERE Field = \'cheapest_price\''));
        static::assertSame($large, $this->connection->fetchOne('SELECT cheapest_price_blob FROM product WHERE auto_increment = 51'));
        static::assertSame($latest, $this->connection->fetchOne('SELECT cheapest_price_blob FROM product WHERE auto_increment = 1'));
        static::assertSame(51, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE cheapest_price_blob IS NOT NULL'));
    }
}
