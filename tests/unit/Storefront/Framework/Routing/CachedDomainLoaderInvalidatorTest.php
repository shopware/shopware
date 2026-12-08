<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Routing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Adapter\Cache\SalesChannelMaintenanceCacheTag;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Storefront\Framework\Routing\CachedDomainLoader;
use Shopware\Storefront\Framework\Routing\CachedDomainLoaderInvalidator;
use Shopware\Storefront\Theme\Aggregate\ThemeSalesChannelDefinition;
use Shopware\Tests\Unit\Storefront\Theme\MockedCacheInvalidator;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CachedDomainLoaderInvalidator::class)]
class CachedDomainLoaderInvalidatorTest extends TestCase
{
    public function testGetSubscribedEvents(): void
    {
        static::assertSame(
            [EntityWrittenContainerEvent::class => [['invalidate', 2000]]],
            CachedDomainLoaderInvalidator::getSubscribedEvents()
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('maintenanceAccessChangeProvider')]
    public function testPurgesTheMaintenanceTagWhenMaintenanceAccessChanges(array $payload, string $operation): void
    {
        $mockedInvalidator = new MockedCacheInvalidator();

        (new CachedDomainLoaderInvalidator($mockedInvalidator))->invalidate($this->createSalesChannelEvent($payload, $operation));

        static::assertSame(
            [
                CachedDomainLoader::CACHE_KEY,
                CachedDomainLoader::DOMAIN_COLLECTION_CACHE_KEY,
                SalesChannelMaintenanceCacheTag::build('sales-channel-id'),
            ],
            $mockedInvalidator->getForceInvalidatedTags()
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function maintenanceAccessChangeProvider(): iterable
    {
        yield 'toggling the maintenance mode' => [['maintenance' => true], EntityWriteResult::OPERATION_UPDATE];
        yield 'changing the maintenance password' => [['maintenancePassword' => 'hash'], EntityWriteResult::OPERATION_UPDATE];
        yield 'rotating the password generation' => [['maintenancePasswordGeneration' => 'generation'], EntityWriteResult::OPERATION_UPDATE];
        yield 'deleting the sales channel' => [[], EntityWriteResult::OPERATION_DELETE];
    }

    public function testKeepsTheMaintenanceTagForUnrelatedSalesChannelChanges(): void
    {
        $mockedInvalidator = new MockedCacheInvalidator();

        (new CachedDomainLoaderInvalidator($mockedInvalidator))->invalidate(
            $this->createSalesChannelEvent(['name' => 'Renamed'], EntityWriteResult::OPERATION_UPDATE)
        );

        static::assertSame(
            [CachedDomainLoader::CACHE_KEY, CachedDomainLoader::DOMAIN_COLLECTION_CACHE_KEY],
            $mockedInvalidator->getForceInvalidatedTags()
        );
    }

    public function testInvalidateIsCalledForThemeSalesChannelWrittenEvent(): void
    {
        $context = Context::createDefaultContext();

        $event = new EntityWrittenContainerEvent(
            $context,
            new NestedEventCollection([new EntityWrittenEvent(ThemeSalesChannelDefinition::ENTITY_NAME, [], $context)]),
            []
        );

        $mockedInvalidator = new MockedCacheInvalidator();
        $invalidationSubscriber = new CachedDomainLoaderInvalidator($mockedInvalidator);

        $invalidationSubscriber->invalidate($event);

        static::assertSame(
            [CachedDomainLoader::CACHE_KEY, CachedDomainLoader::DOMAIN_COLLECTION_CACHE_KEY],
            $mockedInvalidator->getForceInvalidatedTags()
        );
    }

    public function testInvalidateIsNotCalledForNonSalesChannelWrites(): void
    {
        $context = Context::createDefaultContext();

        $event = new EntityWrittenContainerEvent(
            $context,
            new NestedEventCollection([new EntityWrittenEvent(ProductDefinition::ENTITY_NAME, [], $context)]),
            []
        );

        $mockedInvalidator = new MockedCacheInvalidator();
        $invalidationSubscriber = new CachedDomainLoaderInvalidator($mockedInvalidator);

        $invalidationSubscriber->invalidate($event);

        static::assertSame([], $mockedInvalidator->getForceInvalidatedTags());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createSalesChannelEvent(array $payload, string $operation): EntityWrittenContainerEvent
    {
        $context = Context::createDefaultContext();

        return new EntityWrittenContainerEvent(
            $context,
            new NestedEventCollection([
                new EntityWrittenEvent(
                    SalesChannelDefinition::ENTITY_NAME,
                    [new EntityWriteResult('sales-channel-id', $payload, SalesChannelDefinition::ENTITY_NAME, $operation)],
                    $context
                ),
            ]),
            []
        );
    }
}
