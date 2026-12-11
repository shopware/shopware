<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1742563555AddNotificationTable;
use Shopware\Core\Migration\V6_7\Migration1796991034AddNotificationCreatedAtIndex;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1796991034AddNotificationCreatedAtIndex::class)]
class Migration1796991034AddNotificationCreatedAtIndexTest extends TestCase
{
    use KernelTestBehaviour;

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796991034, (new Migration1796991034AddNotificationCreatedAtIndex())->getCreationTimestamp());
    }

    public function testUpdateAddsTheCreatedAtIndex(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        (new Migration1742563555AddNotificationTable())->update($connection);

        if (TableHelper::indexExists($connection, 'notification', 'idx.notification.created_at')) {
            $connection->executeStatement('DROP INDEX `idx.notification.created_at` ON `notification`');
        }

        $migration = new Migration1796991034AddNotificationCreatedAtIndex();
        $migration->update($connection);
        $migration->update($connection);

        $columns = $connection->fetchFirstColumn(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            ['notification', 'idx.notification.created_at'],
        );

        static::assertSame(['created_at'], $columns);
    }
}
