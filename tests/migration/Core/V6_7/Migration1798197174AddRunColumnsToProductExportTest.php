<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1798197174AddRunColumnsToProductExport;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1798197174AddRunColumnsToProductExport::class)]
class Migration1798197174AddRunColumnsToProductExportTest extends TestCase
{
    private const COLUMNS = ['run_id', 'run_heartbeat_at'];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        foreach (self::COLUMNS as $column) {
            if (TableHelper::columnExists($this->connection, 'product_export', $column)) {
                $this->connection->executeStatement(\sprintf('ALTER TABLE `product_export` DROP COLUMN `%s`', $column));
            }
        }
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798197174, (new Migration1798197174AddRunColumnsToProductExport())->getCreationTimestamp());
    }

    public function testMigrationAddsTheRunColumnsIdempotently(): void
    {
        $migration = new Migration1798197174AddRunColumnsToProductExport();
        $migration->update($this->connection);
        $migration->update($this->connection);

        foreach (self::COLUMNS as $column) {
            static::assertTrue(TableHelper::columnExists($this->connection, 'product_export', $column));
        }
    }
}
