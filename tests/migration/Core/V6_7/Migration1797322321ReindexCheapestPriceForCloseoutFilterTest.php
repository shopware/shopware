<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\IndexerQueuer;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1797322321ReindexCheapestPriceForCloseoutFilter;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797322321ReindexCheapestPriceForCloseoutFilter::class)]
class Migration1797322321ReindexCheapestPriceForCloseoutFilterTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = KernelLifecycleManager::getConnection();
        $this->connection->beginTransaction();
        $this->connection->delete('system_config', ['configuration_key' => IndexerQueuer::INDEXER_KEY]);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        parent::tearDown();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797322321, (new Migration1797322321ReindexCheapestPriceForCloseoutFilter())->getCreationTimestamp());
    }

    public function testCheapestPriceIndexingIsRegistered(): void
    {
        $migration = new Migration1797322321ReindexCheapestPriceForCloseoutFilter();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $indexers = (new IndexerQueuer($this->connection))->getIndexers();

        static::assertSame(['product.indexer' => [ProductIndexer::CHEAPEST_PRICE_UPDATER]], $indexers);
    }
}
