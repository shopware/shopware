<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Content\Product\Events\ProductBackInStockEvent;
use Shopware\Core\Content\Product\Events\ProductIndexerEvent;
use Shopware\Core\Content\Product\Events\ProductNoLongerAvailableEvent;
use Shopware\Core\Content\Product\Events\ProductStockAlteredEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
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
    private const SKIPPED_UPDATERS = [
        ProductIndexer::INHERITANCE_UPDATER,
        ProductIndexer::STOCK_UPDATER,
        ProductIndexer::VARIANT_LISTING_UPDATER,
        ProductIndexer::CHILD_COUNT_UPDATER,
        ProductIndexer::MANY_TO_MANY_ID_FIELD_UPDATER,
        ProductIndexer::CATEGORY_DENORMALIZER_UPDATER,
        ProductIndexer::RATING_AVERAGE_UPDATER,
        ProductIndexer::STREAM_UPDATER,
        ProductIndexer::SEARCH_KEYWORD_UPDATER,
        ProductIndexer::STATES_UPDATER,
        'product.seo-url',
    ];

    /**
     * @var array<string, true>
     */
    private array $flippedProductIds = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityIndexerRegistry $indexerRegistry,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductNoLongerAvailableEvent::class => 'onAvailabilityFlipped',
            ProductBackInStockEvent::class => 'onAvailabilityFlipped',
            ProductStockAlteredEvent::class => 'scheduleCheapestPriceUpdate',
            ProductIndexerEvent::class => 'onProductsIndexed',
        ];
    }

    public function onAvailabilityFlipped(ProductNoLongerAvailableEvent|ProductBackInStockEvent $event): void
    {
        if ($this->skipsCheapestPriceUpdater($event->getContext())) {
            $this->dispatchCheapestPriceUpdate($event->getIds(), $event->getContext());

            return;
        }

        foreach ($event->getIds() as $id) {
            $this->flippedProductIds[strtolower($id)] = true;
        }
    }

    public function scheduleCheapestPriceUpdate(ProductStockAlteredEvent $event): void
    {
        $this->dispatchCheapestPriceUpdate($this->takeFlippedIds($event->getIds()), $event->getContext());
    }

    public function onProductsIndexed(ProductIndexerEvent $event): void
    {
        $flippedIds = $this->takeFlippedIds($event->getIds());

        if (\in_array(ProductIndexer::CHEAPEST_PRICE_UPDATER, $event->getSkip(), true)) {
            $this->dispatchCheapestPriceUpdate($flippedIds, $event->getContext());
        }
    }

    public function reset(): void
    {
        $this->flippedProductIds = [];
    }

    private function skipsCheapestPriceUpdater(Context $context): bool
    {
        $message = new ProductIndexingMessage([]);
        EntityIndexerRegistry::addOnlyAllowedIndexers($message, [ProductIndexer::CHEAPEST_PRICE_UPDATER], $context);
        EntityIndexerRegistry::addSkips($message, $context);

        return !$message->allow(ProductIndexer::CHEAPEST_PRICE_UPDATER);
    }

    /**
     * @param array<string> $ids
     *
     * @return list<string>
     */
    private function takeFlippedIds(array $ids): array
    {
        $flippedIds = [];
        foreach ($ids as $id) {
            $id = strtolower($id);

            if (isset($this->flippedProductIds[$id])) {
                $flippedIds[] = $id;
                unset($this->flippedProductIds[$id]);
            }
        }

        return $flippedIds;
    }

    /**
     * @param list<string> $productIds
     */
    private function dispatchCheapestPriceUpdate(array $productIds, Context $context): void
    {
        if ($productIds === [] || $context->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }

        $indexer = $this->indexerRegistry->getIndexer('product.indexer');

        if ($indexer === null) {
            return;
        }

        try {
            $parentIds = $this->fetchParentIdsOfPricedVariants($productIds);

            if ($parentIds === []) {
                return;
            }

            $message = new ProductIndexingMessage(\array_values(\array_unique([...\array_values($parentIds), ...\array_keys($parentIds)])));
            $message->setIndexer($indexer->getName());
            $message->addSkip(
                ...self::SKIPPED_UPDATERS,
                ...\array_diff($indexer->getOptions(), [ProductIndexer::CHEAPEST_PRICE_UPDATER])
            );

            $this->messageBus->dispatch($message);
        } catch (\Throwable $exception) {
            $this->logger->error(
                'The cheapest price update after an availability change could not be scheduled.',
                ['productIds' => $productIds, 'exception' => $exception]
            );
        }
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string> Map of variant_id => parent_id
     */
    private function fetchParentIdsOfPricedVariants(array $ids): array
    {
        /** @var array<string, string> $parentIds */
        $parentIds = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(`id`)), LOWER(HEX(`parent_id`))
             FROM product
             WHERE `id` IN (:ids)
             AND `version_id` = :version
             AND `parent_id` IS NOT NULL
             AND `cheapest_price_accessor` IS NOT NULL',
            [
                'ids' => Uuid::fromHexToBytesList($ids),
                'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ],
            ['ids' => ArrayParameterType::BINARY]
        );

        return $parentIds;
    }
}
