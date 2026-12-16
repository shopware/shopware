<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1796811701AddPrimaryOrderTransactionAndDeliveryIndexes;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1796811701AddPrimaryOrderTransactionAndDeliveryIndexes::class)]
class Migration1796811701AddPrimaryOrderTransactionAndDeliveryIndexesTest extends TestCase
{
    private const TRANSACTION_INDEX = 'idx.order.primary_order_transaction';

    private const DELIVERY_INDEX = 'idx.order.primary_order_delivery';

    private const CUSTOM_INDEX = 'idx.order.custom_primary_order_transaction';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->dropIndexes();
    }

    protected function tearDown(): void
    {
        $this->dropIndexes();
        (new Migration1796811701AddPrimaryOrderTransactionAndDeliveryIndexes())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796811701, (new Migration1796811701AddPrimaryOrderTransactionAndDeliveryIndexes())->getCreationTimestamp());
    }

    public function testCreatesBothIndexesIdempotently(): void
    {
        $migration = new Migration1796811701AddPrimaryOrderTransactionAndDeliveryIndexes();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(
            ['primary_order_transaction_id', 'primary_order_transaction_version_id'],
            $this->getIndexColumns(self::TRANSACTION_INDEX)
        );
        static::assertSame(
            ['primary_order_delivery_id', 'primary_order_delivery_version_id'],
            $this->getIndexColumns(self::DELIVERY_INDEX)
        );
    }

    public function testSkipsIndexWhenAnotherIndexStartsWithTheSameColumns(): void
    {
        $this->connection->executeStatement(
            'ALTER TABLE `order` ADD INDEX `' . self::CUSTOM_INDEX . '` (`primary_order_transaction_id`, `primary_order_transaction_version_id`, `version_id`)'
        );

        $migration = new Migration1796811701AddPrimaryOrderTransactionAndDeliveryIndexes();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertFalse(TableHelper::indexExists($this->connection, 'order', self::TRANSACTION_INDEX));
        static::assertSame(
            ['primary_order_delivery_id', 'primary_order_delivery_version_id'],
            $this->getIndexColumns(self::DELIVERY_INDEX)
        );
    }

    /**
     * @return list<string>
     */
    private function getIndexColumns(string $index): array
    {
        /** @var list<string> $columns */
        $columns = $this->connection->fetchFirstColumn(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index
             ORDER BY SEQ_IN_INDEX',
            ['table' => 'order', 'index' => $index]
        );

        return $columns;
    }

    private function dropIndexes(): void
    {
        foreach ([self::TRANSACTION_INDEX, self::DELIVERY_INDEX, self::CUSTOM_INDEX] as $index) {
            if (TableHelper::indexExists($this->connection, 'order', $index)) {
                $this->connection->executeStatement('DROP INDEX `' . $index . '` ON `order`');
            }
        }
    }
}
