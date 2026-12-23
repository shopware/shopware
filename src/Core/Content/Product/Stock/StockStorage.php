<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Stock;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\Events\ProductBackInStockEvent;
use Shopware\Core\Content\Product\Events\ProductNoLongerAvailableEvent;
use Shopware\Core\Content\Product\Events\ProductStockAlteredEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('inventory')]
class StockStorage extends AbstractStockStorage
{
    /**
     * @internal
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EventDispatcherInterface $dispatcher
    ) {
    }

    public function getDecorated(): AbstractStockStorage
    {
        throw new DecorationPatternException(self::class);
    }

    public function load(StockLoadRequest $stockRequest, SalesChannelContext $context): StockDataCollection
    {
        return new StockDataCollection([]);
    }

    /**
     * @param list<StockAlteration> $changes
     */
    public function alter(array $changes, Context $context): void
    {
        if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }

        if ($changes === []) {
            return;
        }

        $sql = <<<'SQL'
            UPDATE product
            SET stock = stock + :quantity, sales = sales - :quantity, available_stock = stock, updated_at = NOW()
            WHERE id = :id AND version_id = :version
        SQL;

        $query = new RetryableQuery(
            $this->connection,
            $this->connection->prepare($sql)
        );

        foreach ($changes as $alteration) {
            $query->execute([
                'quantity' => $alteration->quantityDelta(),
                'id' => Uuid::fromHexToBytes($alteration->productId),
                'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ]);
        }

        $this->updateAvailableFlag(array_column($changes, 'productId'), $context);

        $this->dispatcher->dispatch(new ProductStockAlteredEvent(array_column($changes, 'productId'), $context));
    }

    /**
     * Lock all ordered products in primary key order. Only closeout products restrict the quantity.
     *
     * @param array<string, int> $quantities
     *
     * @return list<string>
     */
    public function lockForOrder(array $quantities, Context $context): array
    {
        if ($quantities === [] || $context->getVersionId() !== Defaults::LIVE_VERSION) {
            return [];
        }

        $version = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);

        // Read inherited closeout flags without including parent rows in the locking query block.
        $products = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT LOWER(HEX(product.id)) AS id, product.stock,
                    COALESCE(product.is_closeout, (
                        SELECT parent.is_closeout
                        FROM product parent
                        WHERE parent.id = product.parent_id AND parent.version_id = product.version_id
                    ), 0) AS is_closeout
                FROM product
                WHERE product.id IN (:ids) AND product.version_id = :version
                ORDER BY product.id
                FOR UPDATE
            SQL,
            ['ids' => Uuid::fromHexToBytesList(array_keys($quantities)), 'version' => $version],
            ['ids' => ArrayParameterType::BINARY]
        );

        $insufficient = [];
        foreach ($products as $product) {
            if ($product['is_closeout'] && (int) $product['stock'] < $quantities[$product['id']]) {
                $insufficient[] = $product['id'];
            }
        }

        return $insufficient;
    }

    /**
     * @param list<string> $productIds
     */
    public function index(array $productIds, Context $context): void
    {
        if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }

        $this->updateAvailableFlag($productIds, $context);
    }

    /**
     * @param list<string> $ids
     */
    private function updateAvailableFlag(array $ids, Context $context): void
    {
        $ids = array_filter(array_unique($ids));

        if ($ids === []) {
            return;
        }

        $bytes = Uuid::fromHexToBytesList($ids);

        $sql = '
            UPDATE product
            LEFT JOIN product parent
                ON parent.id = product.parent_id
                AND parent.version_id = product.version_id

            SET product.available = IFNULL((
                COALESCE(product.is_closeout, parent.is_closeout, 0) * product.stock
                >=
                COALESCE(product.is_closeout, parent.is_closeout, 0) * IFNULL(product.min_purchase, parent.min_purchase)
            ), 0),
                product.updated_at = NOW()
            WHERE product.id IN (:ids)
            AND product.version_id = :version
        ';

        $before = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), available FROM product WHERE id IN (:ids) AND product.version_id = :version',
            ['ids' => $bytes, 'version' => Uuid::fromHexToBytes($context->getVersionId())],
            ['ids' => ArrayParameterType::BINARY]
        );

        RetryableQuery::retryable($this->connection, function () use ($sql, $context, $bytes): void {
            $this->connection->executeStatement(
                $sql,
                ['ids' => $bytes, 'version' => Uuid::fromHexToBytes($context->getVersionId())],
                ['ids' => ArrayParameterType::BINARY]
            );
        });

        $after = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), available FROM product WHERE id IN (:ids) AND product.version_id = :version',
            ['ids' => $bytes, 'version' => Uuid::fromHexToBytes($context->getVersionId())],
            ['ids' => ArrayParameterType::BINARY]
        );

        $noLongerAvailable = [];
        $backInStock = [];
        foreach ($before as $id => $available) {
            if ((bool) $available === (bool) $after[$id]) {
                continue;
            }

            if ((bool) $available) {
                $noLongerAvailable[] = (string) $id;

                continue;
            }

            $backInStock[] = (string) $id;
        }

        if ($noLongerAvailable !== []) {
            $this->dispatcher->dispatch(new ProductNoLongerAvailableEvent($noLongerAvailable, $context));
        }

        if ($backInStock !== []) {
            $this->dispatcher->dispatch(new ProductBackInStockEvent($backInStock, $context));
        }
    }
}
