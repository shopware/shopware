<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\IndexerQueuer;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1795500000RebuildProductDescriptionTeaser;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1795500000RebuildProductDescriptionTeaser::class)]
class Migration1795500000RebuildProductDescriptionTeaserTest extends TestCase
{
    use MigrationTestTrait;

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1795500000, (new Migration1795500000RebuildProductDescriptionTeaser())->getCreationTimestamp());
    }

    public function testUpdateQueuesIndexer(): void
    {
        $connection = KernelLifecycleManager::getConnection();

        (new Migration1795500000RebuildProductDescriptionTeaser())->update($connection);

        $queued = $connection->fetchOne(
            'SELECT `configuration_value` FROM `system_config` WHERE `configuration_key` = :key',
            ['key' => IndexerQueuer::INDEXER_KEY]
        );

        static::assertIsString($queued);
        static::assertArrayHasKey('product.description_teaser.indexer', json_decode($queued, true, 512, \JSON_THROW_ON_ERROR)['_value']);
    }
}
