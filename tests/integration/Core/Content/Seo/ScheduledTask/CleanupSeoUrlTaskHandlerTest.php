<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Seo\ScheduledTask;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Seo\ScheduledTask\CleanupSeoUrlTaskHandler;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteConfig;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteInterface;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteRegistry;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('inventory')]
class CleanupSeoUrlTaskHandlerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private CleanupSeoUrlTaskHandler $handler;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->handler = static::getContainer()->get(CleanupSeoUrlTaskHandler::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM seo_url');
    }

    public function testRemovesOnlySeoUrlsOfDeletedEntities(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $product = (new ProductBuilder($ids, 'product'))->price(100)->build();
        static::getContainer()->get('product.repository')->create([$product], $context);
        static::getContainer()->get('category.repository')->create([['id' => $ids->get('category'), 'name' => 'category']], $context);
        static::getContainer()->get('landing_page.repository')->create([[
            'id' => $ids->get('landing-page'),
            'name' => 'landing-page',
            'url' => 'landing-page',
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
        ]], $context);
        $this->connection->executeStatement('DELETE FROM seo_url');

        $entityRoutes = [
            'product' => ['frontend.detail.page', 'store-api.product.detail'],
            'category' => ['frontend.navigation.page', 'store-api.category.detail'],
            'landing-page' => ['frontend.landing.page', 'store-api.landing-page.detail'],
        ];

        $existing = [];
        foreach ($entityRoutes as $entity => $routeNames) {
            foreach ($routeNames as $routeName) {
                $this->createSeoUrl('deleted-' . $routeName, $ids->get('deleted-' . $entity), $routeName);
                $this->createSeoUrl('deleted-redirect-' . $routeName, $ids->get('deleted-' . $entity), $routeName, isCanonical: false, isDeleted: true);
                $this->createSeoUrl('existing-' . $routeName, $ids->get($entity), $routeName);
                $this->createSeoUrl('existing-hidden-' . $routeName, $ids->get($entity), $routeName, isCanonical: false, isDeleted: true);
                $existing[] = 'existing-' . $routeName;
                $existing[] = 'existing-hidden-' . $routeName;
            }
        }
        $this->setOrphanedAt('-31 days');

        $this->handler->run();

        static::assertEqualsCanonicalizing($existing, $this->fetchSeoPaths());
    }

    public function testRemovesSeoUrlsOfDeletedExtensionEntities(): void
    {
        $manufacturerId = Uuid::randomHex();
        static::getContainer()->get('product_manufacturer.repository')->create([['id' => $manufacturerId, 'name' => 'existing']], Context::createDefaultContext());

        $route = static::createStub(SeoUrlRouteInterface::class);
        $route->method('getConfig')->willReturn(new SeoUrlRouteConfig(
            static::getContainer()->get(ProductManufacturerDefinition::class),
            'extension.manufacturer.page',
            '{{ manufacturer.name }}'
        ));
        $this->createSeoUrl('existing', $manufacturerId, 'extension.manufacturer.page');
        $this->createSeoUrl('deleted', Uuid::randomHex(), 'extension.manufacturer.page');
        $this->setOrphanedAt('-31 days');

        (new CleanupSeoUrlTaskHandler(
            static::getContainer()->get('scheduled_task.repository'),
            new NullLogger(),
            $this->connection,
            new SeoUrlRouteRegistry([$route]),
            [],
            new NativeClock()
        ))->run();

        static::assertSame(['existing'], $this->fetchSeoPaths());
    }

    public function testKeepsSeoUrlsOfRoutesWithoutEntity(): void
    {
        $this->createSeoUrl('imprint', Uuid::fromStringToHex('storefront.app.TestApp.imprint'), 'storefront.app.TestApp.imprint');

        $this->handler->run();

        static::assertSame(['imprint'], $this->fetchSeoPaths());
        static::assertNull($this->fetchOrphanedAt('imprint'));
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
