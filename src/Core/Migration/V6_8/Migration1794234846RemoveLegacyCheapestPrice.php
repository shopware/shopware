<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_8;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The normal migration copies legacy bytes without removing the source column.
 * The destructive step completes any pending copy before dropping the source.
 * It must not recopy legacy values after 6.8 writers have started updating only the blob.
 *
 * @internal
 */
#[Package('framework')]
class Migration1794234846RemoveLegacyCheapestPrice extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1794234846;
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
                'UPDATE product SET cheapest_price_blob = CAST(cheapest_price AS BINARY)
                 WHERE auto_increment IN (:ids)
                   AND NOT (cheapest_price_blob <=> CAST(cheapest_price AS BINARY))',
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

        if (!$connection->fetchOne('SELECT `update` FROM migration WHERE class = :class', ['class' => self::class])) {
            $this->update($connection);
        }

        $this->dropColumnIfExists($connection, 'product', 'cheapest_price');
    }
}
