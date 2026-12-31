<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsPageDefinition;
use Shopware\Core\Content\Cms\CmsPageEvents;
use Shopware\Core\Content\Cms\SalesChannel\SalesChannelCmsPageLoader;
use Shopware\Core\Content\Cms\Subscriber\CmsPageLayoutCacheInvalidationSubscriber;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsPageLayoutCacheInvalidationSubscriber::class)]
class CmsPageLayoutCacheInvalidationSubscriberTest extends TestCase
{
    public function testGetSubscribedEvents(): void
    {
        static::assertSame([
            CmsPageEvents::PAGE_WRITTEN_EVENT => 'invalidate',
            CmsPageEvents::PAGE_DELETED_EVENT => 'invalidate',
        ], CmsPageLayoutCacheInvalidationSubscriber::getSubscribedEvents());
    }

    public function testInvalidateLiveVersionInvalidatesPageLayoutTags(): void
    {
        $id1 = Uuid::randomHex();
        $id2 = Uuid::randomHex();

        $cache = $this->createMock(TagAwareCacheInterface::class);
        $cache->expects($this->once())
            ->method('invalidateTags')
            ->with([
                SalesChannelCmsPageLoader::buildCacheTag($id1),
                SalesChannelCmsPageLoader::buildCacheTag($id2),
            ]);

        $subscriber = new CmsPageLayoutCacheInvalidationSubscriber($cache);
        $subscriber->invalidate(new EntityWrittenEvent(
            CmsPageDefinition::ENTITY_NAME,
            [
                new EntityWriteResult($id1, [], CmsPageDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE),
                new EntityWriteResult($id2, [], CmsPageDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_DELETE),
            ],
            Context::createDefaultContext(),
        ));
    }

    public function testInvalidateSkipsNonLiveVersion(): void
    {
        $cache = $this->createMock(TagAwareCacheInterface::class);
        $cache->expects($this->never())->method('invalidateTags');

        $subscriber = new CmsPageLayoutCacheInvalidationSubscriber($cache);
        $subscriber->invalidate(new EntityWrittenEvent(
            CmsPageDefinition::ENTITY_NAME,
            [
                new EntityWriteResult(Uuid::randomHex(), [], CmsPageDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE),
            ],
            Context::createDefaultContext()->createWithVersionId(Uuid::randomHex()),
        ));
    }

    public function testInvalidateSkipsEmptyIds(): void
    {
        $cache = $this->createMock(TagAwareCacheInterface::class);
        $cache->expects($this->never())->method('invalidateTags');

        $subscriber = new CmsPageLayoutCacheInvalidationSubscriber($cache);
        $subscriber->invalidate(new EntityWrittenEvent(
            CmsPageDefinition::ENTITY_NAME,
            [],
            Context::createDefaultContext(),
        ));
    }
}
