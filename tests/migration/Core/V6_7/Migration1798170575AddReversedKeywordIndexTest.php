<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1798170575AddReversedKeywordIndex;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1798170575AddReversedKeywordIndex::class)]
class Migration1798170575AddReversedKeywordIndexTest extends TestCase
{
    private const TABLE = 'product_keyword_dictionary';

    private const INDEX = 'idx.product_keyword_dictionary.language_id_reversed';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        if (TableHelper::indexExists($this->connection, self::TABLE, self::INDEX)) {
            $this->connection->executeStatement('DROP INDEX `' . self::INDEX . '` ON `' . self::TABLE . '`');
        }
    }

    protected function tearDown(): void
    {
        (new Migration1798170575AddReversedKeywordIndex())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798170575, (new Migration1798170575AddReversedKeywordIndex())->getCreationTimestamp());
    }

    public function testCreatesTheIndexIdempotently(): void
    {
        $migration = new Migration1798170575AddReversedKeywordIndex();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(
            ['language_id', 'reversed'],
            $this->connection->fetchFirstColumn(
                'SELECT COLUMN_NAME FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index
                 ORDER BY SEQ_IN_INDEX',
                ['table' => self::TABLE, 'index' => self::INDEX]
            )
        );
    }
}
