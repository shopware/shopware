<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_9;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The normal 6.9 migration copies only prices not migrated by 6.8 indexing writes.
 * Each batch clears its legacy values atomically, preserving blob-only values on retry.
 * The migration runtime requires the normal copy to succeed before scheduling destructive removal.
 *
 * @internal
 *
 * @no-indexer-required: the value moves unchanged from cheapest_price to cheapest_price_blob, and CheapestPriceReadProjection reads COALESCE(cheapest_price, cheapest_price_blob), so 'product.indexer' would compute the same output.
 */
#[Package('framework')]
class Migration1796036542RemoveLegacyCheapestPrice extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796036542;
    }

    public function update(Connection $connection): void
    {
        if (!$this->columnExists($connection, 'product', 'cheapest_price')) {
            return;
        }

        $offset = 0;
        while ($ids = $connection->fetchFirstColumn(
            'SELECT auto_increment FROM product WHERE auto_increment > :offset ORDER BY auto_increment LIMIT 50',
            ['offset' => $offset]
        )) {
            $connection->executeStatement(
                'UPDATE product SET cheapest_price_blob = CAST(cheapest_price AS BINARY), cheapest_price = NULL
                 WHERE auto_increment IN (:ids)
                   AND cheapest_price IS NOT NULL',
                ['ids' => $ids],
                ['ids' => ArrayParameterType::INTEGER]
            );
            $offset = (int) $ids[\array_key_last($ids)];
        }
    }

    public function updateDestructive(Connection $connection): void
    {
        if (!$this->columnExists($connection, 'product', 'cheapest_price')) {
            return;
        }

        $this->dropColumnIfExists($connection, 'product', 'cheapest_price');
    }
}
