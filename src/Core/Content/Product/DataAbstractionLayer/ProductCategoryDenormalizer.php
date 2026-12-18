<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\FetchModeHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiUpdateQueryQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer\ProductCategoryDenormalizerTest
 */
#[Package('framework')]
class ProductCategoryDenormalizer
{
    /**
     * @internal
     *
     * @param positive-int $indexingBatchSize
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly int $indexingBatchSize = ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE
    ) {
    }

    /**
     * @param array<int, string> $ids
     */
    public function update(array $ids, Context $context): void
    {
        $ids = array_unique(\array_filter($ids));

        if ($ids === []) {
            return;
        }

        $categories = $this->fetchMapping($ids, $context);

        $versionId = Uuid::fromHexToBytes($context->getVersionId());

        $changes = $this->diff(
            $categories,
            array_map(static fn (array $mapping): ?string => $mapping['tree'] ?? null, $categories),
            $this->fetchStoredTrees(array_keys($categories), $versionId)
        );

        if ($changes === []) {
            return;
        }

        // One transaction: until the new rows are inserted, other connections would see these products without
        // categories, and e.g. ProductStreamUpdater::updateProducts() would drop them from category based streams
        RetryableTransaction::retryable($this->connection, function () use ($ids, $context, $changes, $versionId): void {
            $storedColumns = $this->lockProducts(array_keys($changes), $versionId);

            $this->write(
                $this->diff(
                    array_intersect_key($this->fetchMapping($ids, $context), $storedColumns),
                    $storedColumns,
                    $this->fetchStoredTrees(array_keys($storedColumns), $versionId)
                ),
                $versionId
            );
        });
    }

    /**
     * @param array<string, array<string, string|null>> $categories
     * @param array<string, string|null> $storedColumns
     * @param array<string, list<string>> $storedTrees
     *
     * @return array<string, array{tree: string|null, added: list<string>, deleted: list<string>}>
     */
    private function diff(array $categories, array $storedColumns, array $storedTrees): array
    {
        $changes = [];

        foreach ($categories as $productId => $mapping) {
            $productId = (string) $productId;
            $categoryIds = $this->mapCategories($mapping);
            $oldTrees = $storedTrees[$productId] ?? [];

            $toBeDeleted = array_values(array_diff($oldTrees, $categoryIds));
            $toBeAdded = array_values(array_diff($categoryIds, $oldTrees));

            // The rows and the denormalized column are written independently, so the column is also
            // compared: it has to be repaired when it drifted even though the rows are up to date.
            if ($toBeDeleted === [] && $toBeAdded === [] && $this->treeColumnMatches($storedColumns[$productId] ?? null, $categoryIds)) {
                continue;
            }

            $changes[$productId] = [
                'tree' => $categoryIds === [] ? null : json_encode($categoryIds, \JSON_THROW_ON_ERROR),
                'added' => $toBeAdded,
                'deleted' => $toBeDeleted,
            ];
        }

        return $changes;
    }

    /**
     * @param array<string, array{tree: string|null, added: list<string>, deleted: list<string>}> $changes
     */
    private function write(array $changes, string $versionId): void
    {
        $liveVersionId = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);

        $inserts = [];
        $updates = new MultiUpdateQueryQueue($this->connection, 'product', chunkSize: $this->indexingBatchSize);
        $productIdsByDeletedCategory = [];

        foreach ($changes as $productId => $change) {
            $productId = Uuid::fromHexToBytes((string) $productId);

            $updates->addUpdate($productId, ['category_tree' => $change['tree']]);

            foreach ($change['added'] as $id) {
                $inserts[] = [
                    'product_id' => $productId,
                    'product_version_id' => $versionId,
                    'category_id' => Uuid::fromHexToBytes($id),
                    'category_version_id' => $liveVersionId,
                ];
            }

            foreach ($change['deleted'] as $id) {
                $productIdsByDeletedCategory[$id][] = $productId;
            }
        }

        $this->deleteTree($productIdsByDeletedCategory, $versionId);

        $updates->execute(['version_id' => $versionId]);

        $this->insertTree($inserts);
    }

    /**
     * @param list<string> $productIds
     *
     * @return array<string, string|null>
     */
    private function lockProducts(array $productIds, string $versionId): array
    {
        $ids = Uuid::fromHexToBytesList($productIds);
        sort($ids);

        $columns = [];
        foreach (array_chunk($ids, $this->indexingBatchSize) as $chunk) {
            /** @var array<string, string|null> $locked */
            $locked = $this->connection->fetchAllKeyValue(
                'SELECT LOWER(HEX(id)), category_tree FROM product WHERE id IN (:ids) AND version_id = :version ORDER BY id FOR UPDATE',
                ['ids' => $chunk, 'version' => $versionId],
                ['ids' => ArrayParameterType::BINARY]
            );

            $columns += $locked;
        }

        return $columns;
    }

    /**
     * @param array<int|string> $productIds
     *
     * @return array<string, list<string>>
     */
    private function fetchStoredTrees(array $productIds, string $versionId): array
    {
        if ($productIds === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(product_id)), LOWER(HEX(category_id)) as category_id FROM product_category_tree WHERE product_id IN (:ids) AND product_version_id = :version AND category_version_id = :live',
            ['ids' => Uuid::fromHexToBytesList(array_map(strval(...), $productIds)), 'version' => $versionId, 'live' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['ids' => ArrayParameterType::BINARY]
        );

        /** @var array<string, list<string>> $trees */
        $trees = FetchModeHelper::group(
            $rows,
            static fn (array $row): string => (string) $row['category_id']
        );

        return $trees;
    }

    /**
     * The order of the stored ids is not significant, `category_tree` is only read with contains
     * checks, and the order the ids are collected in is not stable. Comparing the encoded strings
     * would therefore report a difference on every run and rewrite the column each time.
     *
     * @param array<int, string> $categoryIds
     */
    private function treeColumnMatches(?string $storedTree, array $categoryIds): bool
    {
        if ($categoryIds === []) {
            return $storedTree === null;
        }

        if ($storedTree === null) {
            return false;
        }

        $stored = json_decode($storedTree, true);

        if (!\is_array($stored)) {
            return false;
        }

        return array_diff($stored, $categoryIds) === [] && array_diff($categoryIds, $stored) === [];
    }

    /**
     * Categories removed from the same products, like the old ancestors of a moved category, share one statement per chunk.
     * The rows always reference the live category version, also in a non live version context.
     *
     * @param array<string, list<string>> $productIdsByDeletedCategory
     */
    private function deleteTree(array $productIdsByDeletedCategory, string $versionId): void
    {
        $groups = [];
        foreach ($productIdsByDeletedCategory as $categoryId => $productIds) {
            $key = implode('', $productIds);
            $groups[$key]['productIds'] = $productIds;
            $groups[$key]['categoryIds'][] = Uuid::fromHexToBytes($categoryId);
        }

        $liveVersionId = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);

        foreach ($groups as $group) {
            foreach (array_chunk($group['productIds'], 250) as $chunk) {
                $this->connection->executeStatement(
                    'DELETE FROM product_category_tree WHERE product_id IN (:ids) AND product_version_id = :version AND category_id IN (:categories) AND category_version_id = :live',
                    ['ids' => $chunk, 'version' => $versionId, 'categories' => $group['categoryIds'], 'live' => $liveVersionId],
                    ['ids' => ArrayParameterType::BINARY, 'categories' => ArrayParameterType::BINARY]
                );
            }
        }
    }

    /**
     * @param array<array<string, string>> $inserts
     */
    private function insertTree(array $inserts): void
    {
        if ($inserts === []) {
            return;
        }

        $queue = new MultiInsertQueryQueue($this->connection, ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE, true);
        foreach ($inserts as $insert) {
            $queue->addInsert('product_category_tree', $insert);
        }
        $queue->execute();
    }

    /**
     * @param array<int, string> $ids
     *
     * @return array<string, array<string, string|null>>
     */
    private function fetchMapping(array $ids, Context $context): array
    {
        $query = $this->connection->createQueryBuilder();
        $query->select(
            'LOWER(HEX(product.id)) as product_id',
            'GROUP_CONCAT(category.path SEPARATOR \'\') as paths',
            'GROUP_CONCAT(LOWER(HEX(category.id)) SEPARATOR \'|\') as ids',
            // carried along so the denormalized column can be repaired when it drifted from the rows
            'product.category_tree as tree',
        );
        $query->from('product');
        $query->leftJoin(
            'product',
            'product_category',
            'mapping',
            'mapping.product_id = product.categories AND mapping.product_version_id = product.version_id'
        );
        $query->leftJoin(
            'mapping',
            'category',
            'category',
            'mapping.category_id = category.id AND mapping.category_version_id = category.version_id AND mapping.category_version_id = :live'
        );

        $query->addGroupBy('product.id');

        // Performance optimization: Reduce the number of products to check by filtering for products via indexed columns
        $query->andWhere('product.id IN (:ids) OR product.parent_id IN (:ids)');

        // This where condition alone leads to a full table scan, which will be very slow on large datasets,
        // therefore we already filter for product.id and product.parent_id above (which is indexed and therefore much faster)
        // product.categories will only ever contain the product id (for non-variant products, or when categories are not inherited)
        // or the parent id (for variant products inheriting categories from their parent)
        $query->andWhere('product.categories IN (:ids)');

        $query->andWhere('product.version_id = :version');

        $query->setParameter('version', Uuid::fromHexToBytes($context->getVersionId()));
        $query->setParameter('live', Uuid::fromHexToBytes(Defaults::LIVE_VERSION));

        $bytes = array_map(static fn (string $id): string => Uuid::fromHexToBytes($id), $ids);

        $query->setParameter('ids', $bytes, ArrayParameterType::BINARY);

        $rows = $query->executeQuery()->fetchAllAssociative();

        /** @var array<string, array<string, string|null>> $unique */
        $unique = FetchModeHelper::groupUnique($rows);

        return $unique;
    }

    /**
     * @param array<string, string|null> $mapping
     *
     * @return array<int, string>
     */
    private function mapCategories(array $mapping): array
    {
        $categoryIds = array_filter(explode('|', (string) $mapping['ids']));
        $categoryIds = array_merge(
            explode('|', (string) $mapping['paths']),
            $categoryIds
        );

        $categoryIds = array_map('strtolower', $categoryIds);

        return array_keys(array_flip(array_filter($categoryIds)));
    }
}
