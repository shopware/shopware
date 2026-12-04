<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1796290428AddUpdatedAtIndexToSalesChannelApiContext;
use Shopware\Tests\Migration\NonStandardFkGuardMigrationTestCase;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1796290428AddUpdatedAtIndexToSalesChannelApiContext::class)]
class Migration1796290428AddUpdatedAtIndexToSalesChannelApiContextTest extends NonStandardFkGuardMigrationTestCase
{
    private const INDEX_NAME = 'idx.sales_channel_api_context.updated_at';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796290428, (new Migration1796290428AddUpdatedAtIndexToSalesChannelApiContext())->getCreationTimestamp());
    }

    public function testMigrationCreatesExpectedIndexAndIsIdempotent(): void
    {
        $this->rollback();

        $migration = new Migration1796290428AddUpdatedAtIndexToSalesChannelApiContext();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $columns = $this->connection->fetchFirstColumn(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index
             ORDER BY SEQ_IN_INDEX',
            ['table' => 'sales_channel_api_context', 'index' => self::INDEX_NAME]
        );

        static::assertSame(['updated_at'], $columns);
    }

    public function testIndexCreationSurvivesNonStandardForeignKeyGuard(): void
    {
        $this->assertIndexCreationSurvivesNonStandardForeignKeyGuard(new Migration1796290428AddUpdatedAtIndexToSalesChannelApiContext(), 'sales_channel_api_context');
    }

    private function rollback(): void
    {
        if (TableHelper::indexExists($this->connection, 'sales_channel_api_context', self::INDEX_NAME)) {
            $this->connection->executeStatement('DROP INDEX `' . self::INDEX_NAME . '` ON `sales_channel_api_context`');
        }
    }
}
