<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Routing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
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

    public function testInvalidateIsCalledForSalesChannelWrittenEvent(): void
    {
        $context = Context::createDefaultContext();
        $event = new EntityWrittenContainerEvent(
            $context,
            new NestedEventCollection([
                new EntityWrittenEvent(
                    SalesChannelDefinition::ENTITY_NAME,
                    [new EntityWriteResult('sales-channel-id', [], SalesChannelDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE)],
                    $context
                ),
            ]),
            []
        );

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->once())->method('invalidate')->with(
            [
                CachedDomainLoader::CACHE_KEY,
                CachedDomainLoader::DOMAIN_COLLECTION_CACHE_KEY,
                SalesChannelMaintenanceCacheTag::build('sales-channel-id'),
            ],
            true,
        );

        (new CachedDomainLoaderInvalidator($cacheInvalidator))->invalidate($event);
    }

    public function testInvalidateIsCalledForThemeSalesChannelWrittenEvent(): void
    {
        $context = Context::createDefaultContext();

        $event = new EntityWrittenContainerEvent(
            $context,
            new NestedEventCollection([new EntityWrittenEvent(ThemeSalesChannelDefinition::ENTITY_NAME, [], $context)]),
            []
        );

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->once())->method('invalidate')->with(
            [CachedDomainLoader::CACHE_KEY, CachedDomainLoader::DOMAIN_COLLECTION_CACHE_KEY],
            true,
        );

        (new CachedDomainLoaderInvalidator($cacheInvalidator))->invalidate($event);
    }

    public function testInvalidateIsNotCalledForNonSalesChannelWrites(): void
    {
        $context = Context::createDefaultContext();

        $event = new EntityWrittenContainerEvent(
            $context,
            new NestedEventCollection([new EntityWrittenEvent(ProductDefinition::ENTITY_NAME, [], $context)]),
            []
        );

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->never())->method('invalidate');

        (new CachedDomainLoaderInvalidator($cacheInvalidator))->invalidate($event);
    }
}
