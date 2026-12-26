<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Content\Product\Events\ProductIndexerEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\FetchModeHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiUpdateQueryQueue;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;

#[Package('framework')]
class CheapestPriceUpdater
{
    /**
     * @internal
     *
     * @param positive-int $indexingBatchSize
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly AbstractCheapestPriceQuantitySelector $quantitySelector,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly int $indexingBatchSize = ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE
    ) {
    }

    /**
     * @param array<string> $parentIds
     */
    public function update(array $parentIds, Context $context): void
    {
        $parentIds = array_unique(array_filter($parentIds));

        if ($parentIds === []) {
            return;
        }

        $all = $this->fetchPrices($parentIds, $context);

        $versionId = Uuid::fromHexToBytes($context->getVersionId());

        $storageCondition = 'cheapest_price_blob IS NOT NULL';
        // @deprecated tag:v6.9.0 - Only skip unchanged payloads when their legacy storage is already migrated.
        if (!Feature::has('v6.9.0.0') || !Feature::isActive('v6.9.0.0')) {
            $storageCondition .= Feature::isActive('v6.8.0.0')
                ? ' AND cheapest_price IS NULL'
                : ' AND CAST(cheapest_price AS BINARY) = cheapest_price_blob';
        }

        $updateQueue = new MultiUpdateQueryQueue($this->connection, 'product', chunkSize: $this->indexingBatchSize);

        // Pre-load the existing cheapest-price accessors of all variants for every parent in a single
        // query, keyed by parent id, instead of issuing one SELECT per parent inside the loop below.
        $existingAccessorsByParent = [];

        $variantStorage = ['cheapest_price_blob' => null];
        $variantStorageCondition = 'cheapest_price_blob IS NOT NULL';
        // @deprecated tag:v6.9.0 - Remove the legacy column cleanup after its removal.
        if (!Feature::has('v6.9.0.0') || !Feature::isActive('v6.9.0.0')) {
            $variantStorage['cheapest_price'] = null;
            $variantStorageCondition .= ' OR cheapest_price IS NOT NULL';
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(`parent_id`)) AS parentId, `id` AS id, `cheapest_price_accessor` AS accessor, (' . $variantStorageCondition . ') AS hasCheapestPrice
             FROM product
             WHERE `parent_id` IN (:ids) AND `version_id` = :version',
            ['ids' => Uuid::fromHexToBytesList(array_values($parentIds)), 'version' => $versionId],
            ['ids' => ArrayParameterType::BINARY]
        );

        foreach ($rows as $row) {
            $existingAccessorsByParent[$row['parentId']][$row['id']] = $row['accessor'];

            // a variant inherits the cheapest price of its parent, an own value is left over from a standalone product
            if ((bool) $row['hasCheapestPrice']) {
                $updateQueue->addUpdate($row['id'], $variantStorage);
            }
        }

        $updatedProductIds = [];

        $parentAccessors = $this->connection->fetchAllKeyValue(
            'SELECT id, cheapest_price_accessor FROM product WHERE id IN (:ids) AND version_id = :version',
            ['ids' => Uuid::fromHexToBytesList($parentIds), 'version' => $versionId],
            ['ids' => ArrayParameterType::BINARY]
        );

        $existingContainerHashes = $this->connection->fetchAllKeyValue(
            'SELECT id, SHA2(cheapest_price_blob, 256) FROM product WHERE id IN (:ids) AND version_id = :version AND ' . $storageCondition,
            ['ids' => Uuid::fromHexToBytesList($parentIds), 'version' => $versionId],
            ['ids' => ArrayParameterType::BINARY]
        );

        foreach ($all as $productId => $prices) {
            $container = new CheapestPriceContainer($prices);
            $serializedContainer = serialize($container);

            // The accessors below are still checked one by one, so a variant whose accessor got out
            // of sync is repaired even when the container itself did not change.
            if (($existingContainerHashes[Uuid::fromHexToBytes($productId)] ?? null) !== Hasher::hash($serializedContainer, 'sha256')) {
                $values = ['cheapest_price_blob' => $serializedContainer];
                // @deprecated tag:v6.9.0 - Remove the legacy column assignment after the remaining data is migrated.
                if (!Feature::has('v6.9.0.0') || !Feature::isActive('v6.9.0.0')) {
                    $values['cheapest_price'] = Feature::isActive('v6.8.0.0') ? null : $serializedContainer;
                }
                $updateQueue->addUpdate(Uuid::fromHexToBytes($productId), $values);
            }

            $variantIds = $container->getVariantIds();

            if (!$variantIds) {
                // without an active variant the parent has no price, an existing accessor is outdated
                if (($parentAccessors[Uuid::fromHexToBytes($productId)] ?? null) !== null) {
                    $updatedProductIds[] = $productId;
                    $updateQueue->addUpdate(Uuid::fromHexToBytes($productId), ['cheapest_price_accessor' => null]);
                }

                continue;
            }

            $existingAccessors = $existingAccessorsByParent[$productId] ?? [];

            $accessors = [];
            foreach ($variantIds as $variantId) {
                $accessors[$variantId] = $this->buildAccessor($container, $variantId);
            }

            // a product without variants is listed as its own variant and keeps its own prices
            $variantAccessors = array_diff_key($accessors, [$productId => true]);
            if ($variantAccessors !== []) {
                $accessors[$productId] = $this->buildParentAccessor($variantAccessors);
            }

            foreach ($accessors as $id => $accessor) {
                $id = (string) $id;
                $accessor = Json::encode($accessor);
                $binaryId = Uuid::fromHexToBytes($id);

                if (($existingAccessors[$binaryId] ?? null) === $accessor) {
                    continue;
                }

                if (($parentAccessors[$binaryId] ?? null) === $accessor) {
                    continue;
                }

                // products without variants are not reported, they are part of the event of the product indexer itself
                if ($id !== $productId || $variantAccessors !== []) {
                    $updatedProductIds[] = $id;
                }

                $updateQueue->addUpdate($binaryId, ['cheapest_price_accessor' => $accessor]);
            }
        }

        $updateQueue->execute(['version_id' => $versionId]);

        if ($updatedProductIds !== []) {
            $this->dispatcher->dispatch(new ProductIndexerEvent($updatedProductIds, $context, ['product.seo-url', ProductIndexer::INHERITANCE_UPDATER]));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAccessor(CheapestPriceContainer $container, string $variantId): array
    {
        $rules = $container->getRuleIds();
        $rules[] = 'default';

        $variantPrices = $container->getPricesForVariant($variantId);
        $formattedPrices = [];
        foreach ($rules as $ruleId) {
            $cheapest = $this->getCheapest($ruleId, $variantPrices, $container->getDefault());

            if ($cheapest === null) {
                continue;
            }
            $mapped = [];
            foreach ($cheapest['price'] as $price) {
                $mapped['currency' . $price['currencyId']] = $this->mapPrice($price);
            }

            $formattedPrices['rule' . $ruleId] = $mapped;
        }

        return $formattedPrices;
    }

    /**
     * A parent is filtered by the price of its cheapest variant, chosen per rule by the gross price in the default currency.
     * Several active rules, prices per currency and variants limited to single sales channels are therefore only approximated.
     *
     * @param non-empty-array<string, array<string, mixed>> $variantAccessors
     *
     * @return array<string, mixed>
     */
    private function buildParentAccessor(array $variantAccessors): array
    {
        $currencyKey = 'currency' . Defaults::CURRENCY;

        $cheapest = [];
        foreach (array_keys(array_merge(...array_values($variantAccessors))) as $ruleKey) {
            foreach ($variantAccessors as $accessor) {
                // a variant without a price for the rule is sold for its default price
                $prices = $accessor[$ruleKey] ?? $accessor['ruledefault'] ?? null;
                if ($prices === null) {
                    continue;
                }

                $gross = $prices[$currencyKey]['gross'] ?? \INF;
                if (!isset($cheapest[$ruleKey]) || $gross < ($cheapest[$ruleKey][$currencyKey]['gross'] ?? \INF)) {
                    $cheapest[$ruleKey] = $prices;
                }
            }
        }

        return $cheapest;
    }

    /**
     * @param array<string, mixed> $prices
     * @param array<string, mixed>|null $default
     *
     * @return array<string, mixed>|null
     */
    private function getCheapest(?string $ruleId, array $prices, ?array $default): ?array
    {
        if ($ruleId !== null && isset($prices[$ruleId])) {
            return $prices[$ruleId];
        }

        if ($ruleId === 'default') {
            return $default;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $price
     *
     * @return array<string, mixed>
     */
    private function mapPrice(array $price): array
    {
        $array = ['gross' => $price['gross'], 'net' => $price['net']];

        if (isset($price['listPrice'])) {
            $array['listPrice'] = [
                'gross' => $price['listPrice']['gross'],
                'net' => $price['listPrice']['net'],
            ];
        }

        if (isset($price['percentage'])) {
            $array['percentage'] = [
                'gross' => $price['percentage']['gross'],
                'net' => $price['percentage']['net'],
            ];
        }

        return $array;
    }

    /**
     * @param array<string> $ids
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function fetchPrices(array $ids, Context $context): array
    {
        $query = $this->connection->createQueryBuilder();
        $query->select(
            'LOWER(HEX(IFNULL(product.parent_id, product.id))) as parent_id',
            'LOWER(HEX(product.id)) as variant_id',
            'LOWER(HEX(price.rule_id)) as rule_id',
            'LOWER(HEX(IFNULL(product.unit_id, parent.unit_id))) as unit_id',
            'IFNULL(product.purchase_unit, parent.purchase_unit) as purchase_unit',
            'IFNULL(product.reference_unit, parent.reference_unit) as reference_unit',
            'IFNULL(product.min_purchase, parent.min_purchase) as min_purchase',
            'price.price',
        );

        $query->from('product', 'product');
        $query->innerJoin('product', 'product_price', 'price', 'price.product_id = product.prices AND product.version_id = price.product_version_id');
        $query->leftJoin('product', 'product', 'parent', 'parent.id = product.parent_id');

        $query->andWhere('product.id IN (:ids) OR product.parent_id IN (:ids)');
        $query->andWhere('product.version_id = :version');
        $query->andWhere('IFNULL(product.active, parent.active) = 1');
        $query->andWhere('(product.child_count = 0 OR product.parent_id IS NOT NULL)');

        $this->quantitySelector->add($query);

        $idsBytes = Uuid::fromHexToBytesList($ids);
        $versionBytes = Uuid::fromHexToBytes($context->getVersionId());

        $query->setParameter('ids', $idsBytes, ArrayParameterType::BINARY);
        $query->setParameter('version', $versionBytes);

        $data = $query->executeQuery()->fetchAllAssociative();

        $query = $this->connection->createQueryBuilder();
        $query->select(
            'LOWER(HEX(IFNULL(product.parent_id, product.id))) as parent_id',
            'LOWER(HEX(product.id)) as variant_id',
            'NULL as rule_id',
            '0 AS is_ranged',
            'product.price as price',
            'IFNULL(product.min_purchase, parent.min_purchase) as min_purchase',
            'LOWER(HEX(IFNULL(product.unit_id, parent.unit_id))) as unit_id',
            'IFNULL(product.purchase_unit, parent.purchase_unit) as purchase_unit',
            'IFNULL(product.reference_unit, parent.reference_unit) as reference_unit',
            'product.child_count as child_count',
        );

        $query->from('product', 'product');
        $query->leftJoin('product', 'product', 'parent', 'product.parent_id = parent.id');
        $query->andWhere('product.id IN (:ids) OR product.parent_id IN (:ids)');
        $query->andWhere('product.version_id = :version');
        $query->andWhere('IFNULL(product.active, parent.active) = 1 OR product.child_count > 0'); // always load parent products
        $query->setParameter('ids', $idsBytes, ArrayParameterType::BINARY);
        $query->setParameter('version', $versionBytes);

        $defaults = $query->executeQuery()->fetchAllAssociative();

        // Collect all unique product IDs from both queries
        $productIds = [];
        $rows = [...$data, ...$defaults];
        foreach ($rows as $row) {
            $productIds[$row['variant_id']] = true;
        }

        // Fetch visibility once for all products
        $visibilityMap = $this->fetchVisibilityMap(array_keys($productIds), $context);

        $grouped = [];
        foreach ($data as $row) {
            $row['price'] = json_decode((string) $row['price'], true, 512, \JSON_THROW_ON_ERROR);
            $grouped[(string) $row['parent_id']][(string) $row['variant_id']][(string) $row['rule_id']] = $row;
        }

        foreach ($defaults as $row) {
            if ($row['price'] === null) {
                $grouped[(string) $row['parent_id']][(string) $row['variant_id']]['default'] = null;

                continue;
            }

            $row['price'] = json_decode((string) $row['price'], true, 512, \JSON_THROW_ON_ERROR);
            $row['price'] = $this->normalizePrices($row['price']);

            if ($row['child_count'] > 0) {
                $grouped[(string) $row['parent_id']]['default'] = $row;

                continue;
            }

            $grouped[(string) $row['parent_id']][(string) $row['variant_id']]['default'] = $row;
        }

        foreach ($grouped as $parentId => $variants) {
            $grouped[$parentId]['sales_channel_ids'] = $this->buildSalesChannelIds($parentId, array_keys($variants), $visibilityMap);
        }

        return $grouped;
    }

    /**
     * @param array<int|string> $variantIds
     * @param array<string, array<string>> $visibilityMap
     *
     * @return array{parent: list<string>, variants: array<string, list<string>>}
     */
    private function buildSalesChannelIds(string $parentId, array $variantIds, array $visibilityMap): array
    {
        $parentSalesChannelIds = array_values($visibilityMap[$parentId] ?? []);
        $sortedParentSalesChannelIds = $parentSalesChannelIds;
        sort($sortedParentSalesChannelIds);

        $variants = [];
        foreach ($variantIds as $variantId) {
            $variantId = (string) $variantId;

            if ($variantId === $parentId || $variantId === 'default' || !isset($visibilityMap[$variantId])) {
                continue;
            }

            $variantSalesChannelIds = array_values($visibilityMap[$variantId]);
            $sortedVariantSalesChannelIds = $variantSalesChannelIds;
            sort($sortedVariantSalesChannelIds);

            if ($sortedVariantSalesChannelIds !== $sortedParentSalesChannelIds) {
                $variants[$variantId] = $variantSalesChannelIds;
            }
        }

        return ['parent' => $parentSalesChannelIds, 'variants' => $variants];
    }

    /**
     * @param array<string> $productIds
     *
     * @return array<string, array<string>> Map of product_id => [sales_channel_ids]
     */
    private function fetchVisibilityMap(array $productIds, Context $context): array
    {
        if ($productIds === []) {
            return [];
        }

        $results = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(product_id)) as product_id, LOWER(HEX(sales_channel_id)) as sales_channel_id
             FROM product_visibility
             WHERE product_id IN (:ids)
             AND product_version_id = :version',
            [
                'ids' => Uuid::fromHexToBytesList($productIds),
                'version' => Uuid::fromHexToBytes($context->getVersionId()),
            ],
            [
                'ids' => ArrayParameterType::BINARY,
            ]
        );

        return FetchModeHelper::group($results, static fn ($row): string => (string) $row['sales_channel_id']);
    }

    /**
     * @param array<string, mixed> $prices
     *
     * @return array<string, mixed>
     */
    private function normalizePrices(array $prices): array
    {
        foreach ($prices as &$price) {
            $price['net'] = (float) $price['net'];
            $price['gross'] = (float) $price['gross'];
        }

        return $prices;
    }
}
