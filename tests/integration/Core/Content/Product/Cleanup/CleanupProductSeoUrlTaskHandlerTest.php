<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\Cleanup;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Cleanup\CleanupProductSeoUrlTaskHandler;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('inventory')]
class CleanupProductSeoUrlTaskHandlerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private CleanupProductSeoUrlTaskHandler $handler;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->handler = static::getContainer()->get(CleanupProductSeoUrlTaskHandler::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM seo_url');
    }

    public function testRemovesOnlySeoUrlsOfDeletedProducts(): void
    {
        $ids = new IdsCollection();
        $product = (new ProductBuilder($ids, 'existing'))->price(100)->build();
        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());
        $this->connection->executeStatement('DELETE FROM seo_url');

        $this->createSeoUrl('existing', $ids->get('existing'), 'frontend.detail.page');
        $this->createSeoUrl('existing-hidden', $ids->get('existing'), 'frontend.detail.page', isCanonical: false, isDeleted: true);
        $this->createSeoUrl('deleted', $ids->get('deleted'), 'frontend.detail.page');
        $this->createSeoUrl('deleted-redirect', $ids->get('deleted'), 'frontend.detail.page', isCanonical: false, isDeleted: true);
        $this->createSeoUrl('deleted-headless', $ids->get('deleted'), 'store-api.product.detail');
        $this->createSeoUrl('category', $ids->get('category'), 'frontend.navigation.page');
        $this->setOrphanedAt('-31 days');

        $this->handler->run();

        static::assertSame(['category', 'existing', 'existing-hidden'], $this->fetchSeoPaths());
    }

    public function testRemovesMoreSeoUrlsThanOneBatch(): void
    {
        for ($i = 0; $i < 1001; ++$i) {
            $this->createSeoUrl('deleted-' . $i, Uuid::randomHex(), 'frontend.detail.page');
        }
        $this->setOrphanedAt('-31 days');

        $this->handler->run();

        static::assertSame([], $this->fetchSeoPaths());
    }

    public function testKeepsSeoUrlsDuringGracePeriod(): void
    {
        $this->createSeoUrl('deleted', Uuid::randomHex(), 'frontend.detail.page', isDeleted: true);

        $this->handler->run();

        static::assertSame(['deleted'], $this->fetchSeoPaths());
        static::assertNotNull($this->fetchOrphanedAt('deleted'));

        $this->setOrphanedAt('-29 days');
        $orphanedAt = $this->fetchOrphanedAt('deleted');

        $this->handler->run();

        static::assertSame(['deleted'], $this->fetchSeoPaths());
        static::assertSame($orphanedAt, $this->fetchOrphanedAt('deleted'));
    }

    public function testGracePeriodStartsAgainWhenProductIsRecreated(): void
    {
        $ids = new IdsCollection();
        $this->createSeoUrl('recreated', $ids->get('recreated'), 'frontend.detail.page', isDeleted: true);
        $this->setOrphanedAt('-31 days');

        $product = (new ProductBuilder($ids, 'recreated'))->price(100)->build();
        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $this->handler->run();

        static::assertSame(['recreated'], $this->fetchSeoPaths());
        static::assertNull($this->fetchOrphanedAt('recreated'));
    }

    private function setOrphanedAt(string $modifier): void
    {
        $this->connection->executeStatement('UPDATE seo_url SET orphaned_at = :orphanedAt', [
            'orphanedAt' => (new \DateTimeImmutable($modifier))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function fetchOrphanedAt(string $path): mixed
    {
        return $this->connection->fetchOne('SELECT orphaned_at FROM seo_url WHERE seo_path_info = :path', ['path' => $path]);
    }

    private function createSeoUrl(string $path, string $foreignKey, string $routeName, bool $isCanonical = true, bool $isDeleted = false): void
    {
        $this->connection->insert('seo_url', [
            'id' => Uuid::randomBytes(),
            'language_id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
            'foreign_key' => Uuid::fromHexToBytes($foreignKey),
            'route_name' => $routeName,
            'path_info' => '/' . $path,
            'seo_path_info' => $path,
            'is_canonical' => $isCanonical ? 1 : null,
            'is_deleted' => (int) $isDeleted,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    /**
     * @return list<mixed>
     */
    private function fetchSeoPaths(): array
    {
        return $this->connection->fetchFirstColumn('SELECT seo_path_info FROM seo_url ORDER BY seo_path_info');
    }
}
