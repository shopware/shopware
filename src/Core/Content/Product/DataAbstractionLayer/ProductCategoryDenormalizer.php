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
    private const BATCH_SIZE = 500;

    /**
     * @internal
     */
    public function __construct(private readonly Connection $connection)
    {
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
        $liveVersionId = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);

        $inserts = [];
        $updates = new MultiUpdateQueryQueue($this->connection, 'product', chunkSize: self::BATCH_SIZE);
        $deletes = [];

        $oldTreesByProductId = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(product_id)), LOWER(HEX(category_id)) as category_id FROM product_category_tree WHERE product_id IN (:ids) AND product_version_id = :version',
            ['ids' => Uuid::fromHexToBytesList(array_keys($categories)), 'version' => $versionId],
            ['ids' => ArrayParameterType::BINARY]
        );

        $oldTreesByProductId = FetchModeHelper::group(
            $oldTreesByProductId,
            static fn (array $row): string => (string) $row['category_id']
        );

        foreach ($categories as $productId => $mapping) {
            $oldTrees = $oldTreesByProductId[$productId] ?? [];
            $productId = Uuid::fromHexToBytes($productId);
            $categoryIds = $this->mapCategories($mapping);

            $json = null;
            if ($categoryIds !== []) {
                $json = json_encode($categoryIds, \JSON_THROW_ON_ERROR);
            }

            $toBeDeleted = array_values(array_diff($oldTrees, $categoryIds));
            $toBeAdded = array_values(array_diff($categoryIds, $oldTrees));

            // The rows and the denormalized column are written independently, so the column is also
            // compared: it has to be repaired when it drifted even though the rows are up to date.
            if ($toBeDeleted === [] && $toBeAdded === [] && $this->treeColumnMatches($mapping['tree'] ?? null, $categoryIds)) {
                continue;
            }

            $updates->addUpdate($productId, ['category_tree' => $json]);

            foreach ($toBeAdded as $id) {
                $inserts[] = [
                    'product_id' => $productId,
                    'product_version_id' => $versionId,
                    'category_id' => Uuid::fromHexToBytes($id),
                    'category_version_id' => $liveVersionId,
                ];
            }

            foreach ($toBeDeleted as $id) {
                $deletes[] = ['product_id' => $productId, 'category_id' => Uuid::fromHexToBytes($id)];
            }
        }

        // One transaction: until the new rows are inserted, other connections would see these products without
        // categories, and e.g. ProductStreamUpdater::updateProducts() would drop them from category based streams
        RetryableTransaction::retryable($this->connection, function () use ($deletes, $versionId, $updates, $inserts): void {
            $this->deleteTree($deletes, $versionId);

            // Executing clears the queue; retain the original for retries of the outer transaction.
            (clone $updates)->execute(['version_id' => $versionId]);

            $this->insertTree($inserts);
        });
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
     * `category_version_id` is intentionally not constrained: the inserts always write the live
     * category version, so matching it against `$versionId` would never delete anything in a non
     * live version context.
     *
     * @param list<array{product_id: string, category_id: string}> $deletes
     */
    private function deleteTree(array $deletes, string $versionId): void
    {
        if ($deletes === []) {
            return;
        }

        foreach (array_chunk($deletes, 250) as $chunk) {
            // one placeholder pair per row to delete, so the whole chunk is a single statement
            $tuples = implode(', ', array_fill(0, \count($chunk), '(?, ?)'));

            $parameters = [$versionId];
            foreach ($chunk as $delete) {
                $parameters[] = $delete['product_id'];
                $parameters[] = $delete['category_id'];
            }

            $this->connection->executeStatement(
                'DELETE FROM product_category_tree
                    WHERE `product_version_id` = ?
                        AND (`product_id`, `category_id`) IN (' . $tuples . ')',
                $parameters
            );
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

        $queue = new MultiInsertQueryQueue($this->connection, self::BATCH_SIZE, true);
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

        $bytes = array_map(static fn (string $id) => Uuid::fromHexToBytes($id), $ids);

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
