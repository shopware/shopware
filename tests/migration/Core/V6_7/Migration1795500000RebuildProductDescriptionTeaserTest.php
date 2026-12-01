<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\IndexerQueuer;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1795500000RebuildProductDescriptionTeaser;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1795500000RebuildProductDescriptionTeaser::class)]
class Migration1795500000RebuildProductDescriptionTeaserTest extends TestCase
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
        static::assertSame(1795500000, (new Migration1795500000RebuildProductDescriptionTeaser())->getCreationTimestamp());
    }

    public function testOnlyTheDescriptionTeaserIndexerIsRegistered(): void
    {
        $migration = new Migration1795500000RebuildProductDescriptionTeaser();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $indexers = (new IndexerQueuer($this->connection))->getIndexers();

        static::assertSame(['product.description_teaser.indexer' => []], $indexers);
    }
}
