<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1796058199AddIsTestToOrder;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1796058199AddIsTestToOrder::class)]
class Migration1796058199AddIsTestToOrderTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796058199, (new Migration1796058199AddIsTestToOrder())->getCreationTimestamp());
    }

    public function testMigrationAddsNotNullColumnDefaultingToLiveAndIsIdempotent(): void
    {
        if (TableHelper::columnExists($this->connection, 'order', 'is_test')) {
            // drops the index on the column too
            $this->connection->executeStatement('ALTER TABLE `order` DROP COLUMN `is_test`');
        }

        $migration = new Migration1796058199AddIsTestToOrder();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $column = $this->connection->fetchAssociative(
            'SELECT IS_NULLABLE, COLUMN_DEFAULT, DATA_TYPE
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'order\' AND COLUMN_NAME = \'is_test\''
        );

        static::assertIsArray($column);
        static::assertSame('NO', $column['IS_NULLABLE']);
        static::assertSame('0', (string) $column['COLUMN_DEFAULT']);
        static::assertSame('tinyint', $column['DATA_TYPE']);
        static::assertTrue(TableHelper::indexExists($this->connection, 'order', 'idx.order.is_test'));
        static::assertTrue(TableHelper::indexSpansColumns($this->connection, 'order', 'idx.order.is_test', ['is_test']));
    }

    public function testMigrationAddsTheIndexToAnExistingColumn(): void
    {
        $migration = new Migration1796058199AddIsTestToOrder();
        $migration->update($this->connection);

        if (TableHelper::indexExists($this->connection, 'order', 'idx.order.is_test')) {
            $this->connection->executeStatement('DROP INDEX `idx.order.is_test` ON `order`');
        }

        $migration->update($this->connection);

        static::assertTrue(TableHelper::indexExists($this->connection, 'order', 'idx.order.is_test'));
    }
}
