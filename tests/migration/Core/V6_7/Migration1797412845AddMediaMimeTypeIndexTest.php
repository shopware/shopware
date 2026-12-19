<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1797412845AddMediaMimeTypeIndex;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(Migration1797412845AddMediaMimeTypeIndex::class)]
class Migration1797412845AddMediaMimeTypeIndexTest extends TestCase
{
    private const INDEX = 'idx.media.mime_type';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        if (TableHelper::indexExists($this->connection, 'media', self::INDEX)) {
            $this->connection->executeStatement('DROP INDEX `' . self::INDEX . '` ON `media`');
        }
    }

    protected function tearDown(): void
    {
        (new Migration1797412845AddMediaMimeTypeIndex())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797412845, (new Migration1797412845AddMediaMimeTypeIndex())->getCreationTimestamp());
    }

    public function testCreatesTheIndexIdempotently(): void
    {
        $migration = new Migration1797412845AddMediaMimeTypeIndex();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(
            ['mime_type'],
            $this->connection->fetchFirstColumn(
                'SELECT COLUMN_NAME FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index
                 ORDER BY SEQ_IN_INDEX',
                ['table' => 'media', 'index' => self::INDEX]
            )
        );
    }
}
