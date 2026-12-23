<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1798034787AddOrphanedAtToSeoUrl;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1798034787AddOrphanedAtToSeoUrl::class)]
class Migration1798034787AddOrphanedAtToSeoUrlTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798034787, (new Migration1798034787AddOrphanedAtToSeoUrl())->getCreationTimestamp());
    }

    public function testMigrationAddsOrphanedAtColumnIdempotently(): void
    {
        $this->dropOrphanedAtColumn();

        static::assertFalse(TableHelper::columnExists($this->connection, 'seo_url', 'orphaned_at'));

        $migration = new Migration1798034787AddOrphanedAtToSeoUrl();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $column = $this->connection->fetchAssociative(
            'SHOW COLUMNS FROM `seo_url` WHERE `Field` = :field',
            ['field' => 'orphaned_at']
        );
        static::assertIsArray($column);
        static::assertSame('YES', $column['Null']);
        static::assertNull($column['Default']);
    }

    private function dropOrphanedAtColumn(): void
    {
        try {
            $this->connection->executeStatement('ALTER TABLE `seo_url` DROP COLUMN `orphaned_at`;');
        } catch (\Throwable) {
        }
    }
}
