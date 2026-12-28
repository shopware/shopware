<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1788531955MakeProductGuaranteeConfirmedInheritable extends MigrationStep
{
    private const UPDATE_LIMIT = 1000;

    public function getCreationTimestamp(): int
    {
        return 1788531955;
    }

    public function update(Connection $connection): void
    {
        if (!TableHelper::columnExists($connection, 'product', 'guarantee_confirmed')) {
            return;
        }

        $column = TableHelper::getColumnOfTable($connection, 'product', 'guarantee_confirmed');

        if ($column->isNotNull) {
            $this->executeDdlStatement(
                $connection,
                'ALTER TABLE `product` MODIFY COLUMN `guarantee_confirmed` TINYINT(1) NULL DEFAULT NULL'
            );
        } elseif ($column->defaultValue !== null) {
            // MODIFY COLUMN copies the table on MySQL when a JSON_VALID check sits on a text column, as in a schema that came from MariaDB.
            $this->executeDdlStatement(
                $connection,
                'ALTER TABLE `product` ALTER COLUMN `guarantee_confirmed` SET DEFAULT NULL'
            );
        }

        $lastId = '';

        do {
            $ids = $connection->fetchFirstColumn(
                'SELECT `id` FROM `product`
                 WHERE `id` > :lastId AND `parent_id` IS NOT NULL AND `guarantee_confirmed` = 0
                 ORDER BY `id`
                 LIMIT :limit',
                ['lastId' => $lastId, 'limit' => self::UPDATE_LIMIT],
                ['lastId' => ParameterType::BINARY, 'limit' => ParameterType::INTEGER]
            );

            if ($ids === []) {
                break;
            }

            $connection->executeStatement(
                'UPDATE `product`
                 SET `guarantee_confirmed` = NULL
                 WHERE `id` IN (:ids) AND `parent_id` IS NOT NULL AND `guarantee_confirmed` = 0',
                ['ids' => $ids],
                ['ids' => ArrayParameterType::BINARY]
            );

            $lastId = end($ids);
        } while (\count($ids) === self::UPDATE_LIMIT);

        $this->registerIndexer($connection, 'product.indexer');
    }
}
