<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Content\Product\Events\ProductBackInStockEvent;
use Shopware\Core\Content\Product\Events\ProductIndexerEvent;
use Shopware\Core\Content\Product\Events\ProductNoLongerAvailableEvent;
use Shopware\Core\Content\Product\Events\ProductStockAlteredEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Package('inventory')]
class CheapestPriceAvailabilitySubscriber implements EventSubscriberInterface, ResetInterface
{
    /**
     * @var array<string, true>
     */
    private array $flippedProductIds = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityIndexerRegistry $indexerRegistry,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductNoLongerAvailableEvent::class => 'onAvailabilityFlipped',
            ProductBackInStockEvent::class => 'onAvailabilityFlipped',
            ProductStockAlteredEvent::class => 'scheduleCheapestPriceUpdate',
            ProductIndexerEvent::class => 'forgetIndexedProducts',
        ];
    }

    public function onAvailabilityFlipped(ProductNoLongerAvailableEvent|ProductBackInStockEvent $event): void
    {
        foreach ($event->getIds() as $id) {
            $this->flippedProductIds[strtolower($id)] = true;
        }
    }

    public function scheduleCheapestPriceUpdate(ProductStockAlteredEvent $event): void
    {
        $flippedIds = [];
        foreach ($event->getIds() as $id) {
            $id = strtolower($id);

            if (isset($this->flippedProductIds[$id])) {
                $flippedIds[] = $id;
                unset($this->flippedProductIds[$id]);
            }
        }

        $context = $event->getContext();

        if ($flippedIds === []
            || $context->getVersionId() !== Defaults::LIVE_VERSION
            || $context->hasState(EntityIndexerRegistry::DISABLE_INDEXING)
        ) {
            return;
        }

        $indexer = $this->indexerRegistry->getIndexer('product.indexer');

        if ($indexer === null) {
            return;
        }

        $flippedIds = \array_values(\array_unique($flippedIds));
        $parentIds = $this->mapToParentIds($flippedIds);

        if ($parentIds === []) {
            return;
        }

        $message = new ProductIndexingMessage(\array_values(\array_unique([...$parentIds, ...$flippedIds])));
        $message->setIndexer($indexer->getName());
        EntityIndexerRegistry::addOnlyAllowedIndexers($message, $indexer->getOptions(), $context);
        $message->addSkip(
            ProductIndexer::STATES_UPDATER,
            'product.seo-url',
            ...\array_diff($indexer->getOptions(), [ProductIndexer::CHEAPEST_PRICE_UPDATER])
        );
        EntityIndexerRegistry::addSkips($message, $context);

        if (!$message->allow(ProductIndexer::CHEAPEST_PRICE_UPDATER)) {
            return;
        }

        $this->messageBus->dispatch($message);
    }

    public function forgetIndexedProducts(ProductIndexerEvent $event): void
    {
        foreach ($event->getIds() as $id) {
            unset($this->flippedProductIds[strtolower($id)]);
        }
    }

    public function reset(): void
    {
        $this->flippedProductIds = [];
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function mapToParentIds(array $ids): array
    {
        /** @var list<string> $parentIds */
        $parentIds = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(COALESCE(`parent_id`, `id`)))
             FROM product
             WHERE `id` IN (:ids)
             AND `version_id` = :version',
            [
                'ids' => Uuid::fromHexToBytesList($ids),
                'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ],
            ['ids' => ArrayParameterType::BINARY]
        );

        return $parentIds;
    }
}
