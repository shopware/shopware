<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Elasticsearch\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Elasticsearch\Migration\V6_7\Migration1798649515AddAdminIndexTaskTotalCount;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1798649515AddAdminIndexTaskTotalCount::class)]
class Migration1798649515AddAdminIndexTaskTotalCountTest extends TestCase
{
    private Connection $connection;

    private string $taskId;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->taskId = Uuid::randomBytes();

        if (TableHelper::columnExists($this->connection, 'admin_elasticsearch_index_task', 'total_count')) {
            $this->connection->executeStatement('ALTER TABLE admin_elasticsearch_index_task DROP COLUMN total_count');
        }

        $this->connection->insert('admin_elasticsearch_index_task', [
            'id' => $this->taskId,
            '`entity`' => 'product',
            '`index`' => 'product_1',
            '`alias`' => 'product',
            'doc_count' => 25,
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->delete('admin_elasticsearch_index_task', ['id' => $this->taskId]);

        (new Migration1798649515AddAdminIndexTaskTotalCount())->update($this->connection);
    }

    public function testMigrationKeepsExistingTasksWithoutATotalCount(): void
    {
        $migration = new Migration1798649515AddAdminIndexTaskTotalCount();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $task = $this->connection->fetchAssociative('SELECT doc_count, total_count FROM admin_elasticsearch_index_task WHERE id = :id', ['id' => $this->taskId]);

        static::assertIsArray($task);
        static::assertSame(25, (int) $task['doc_count']);
        static::assertNull($task['total_count']);
    }
}
