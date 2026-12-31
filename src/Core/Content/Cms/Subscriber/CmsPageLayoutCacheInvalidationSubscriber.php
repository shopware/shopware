<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Subscriber;

use Shopware\Core\Content\Cms\CmsPageEvents;
use Shopware\Core\Content\Cms\SalesChannel\SalesChannelCmsPageLoader;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * @internal
 */
#[Package('discovery')]
class CmsPageLayoutCacheInvalidationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly TagAwareCacheInterface $cache,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CmsPageEvents::PAGE_WRITTEN_EVENT => 'invalidate',
            CmsPageEvents::PAGE_DELETED_EVENT => 'invalidate',
        ];
    }

    public function invalidate(EntityWrittenEvent $event): void
    {
        if ($event->getContext()->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }

        $ids = array_values(array_filter($event->getIds(), \is_string(...)));
        if ($ids === []) {
            return;
        }

        $this->cache->invalidateTags(array_map(SalesChannelCmsPageLoader::buildCacheTag(...), $ids));
    }
}
