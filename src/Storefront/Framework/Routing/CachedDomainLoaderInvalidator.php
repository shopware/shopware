<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Routing;

use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Cache\SalesChannelMaintenanceCacheTag;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Storefront\Theme\Aggregate\ThemeSalesChannelDefinition;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('discovery')]
class CachedDomainLoaderInvalidator implements EventSubscriberInterface
{
    private const MAINTENANCE_ACCESS_FIELDS = [
        'maintenance' => true,
        'maintenancePassword' => true,
        'maintenancePasswordGeneration' => true,
    ];

    /**
     * @internal
     */
    public function __construct(private readonly CacheInvalidator $logger)
    {
    }

    /**
     * @return array<string, string|array{0: string, 1: int}|list<array{0: string, 1?: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            EntityWrittenContainerEvent::class => [
                ['invalidate', 2000],
            ],
        ];
    }

    public function invalidate(EntityWrittenContainerEvent $event): void
    {
        $salesChannelEvent = $event->getEventByEntityName(SalesChannelDefinition::ENTITY_NAME);
        if (!$salesChannelEvent && !$event->getEventByEntityName(ThemeSalesChannelDefinition::ENTITY_NAME)) {
            return;
        }

        $tags = [
            CachedDomainLoader::CACHE_KEY,
            CachedDomainLoader::DOMAIN_COLLECTION_CACHE_KEY,
        ];

        foreach ($salesChannelEvent?->getWriteResults() ?? [] as $writeResult) {
            $salesChannelId = $writeResult->getPrimaryKey();

            if (\is_string($salesChannelId) && $this->changesMaintenanceAccess($writeResult)) {
                $tags[] = SalesChannelMaintenanceCacheTag::build($salesChannelId);
            }
        }

        $this->logger->invalidate($tags, true);
    }

    /**
     * Purging the maintenance tag drops every cached page of the sales channel,
     * so it is only done when the maintenance mode or the access to it changed
     */
    private function changesMaintenanceAccess(EntityWriteResult $writeResult): bool
    {
        if ($writeResult->getOperation() === EntityWriteResult::OPERATION_DELETE) {
            return true;
        }

        return array_intersect_key($writeResult->getPayload(), self::MAINTENANCE_ACCESS_FIELDS) !== [];
    }
}
