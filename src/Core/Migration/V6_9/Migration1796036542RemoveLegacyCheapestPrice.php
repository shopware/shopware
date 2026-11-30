<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_9;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The normal 6.9 migration copies only prices not migrated by 6.8 indexing writes.
 * Each batch clears its legacy values atomically, preserving blob-only values on retry.
 * The destructive step completes any pending copy before dropping the source.
 * A completed normal migration is not repeated when destructive migrations run later.
 *
 * @internal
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
        if (!$connection->fetchOne('SHOW COLUMNS FROM product WHERE Field = \'cheapest_price\'')) {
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
        if (!$connection->fetchOne('SHOW COLUMNS FROM product WHERE Field = \'cheapest_price\'')) {
            return;
        }

        // Destructive migrations may run independently; only skip copying when the normal step was recorded complete.
        if (!$connection->fetchOne('SELECT `update` FROM migration WHERE class = :class', ['class' => self::class])) {
            $this->update($connection);
        }

        $this->dropColumnIfExists($connection, 'product', 'cheapest_price');
    }
}
