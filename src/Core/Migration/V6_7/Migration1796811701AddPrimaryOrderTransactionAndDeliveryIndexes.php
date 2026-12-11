<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1796811701AddPrimaryOrderTransactionAndDeliveryIndexes extends MigrationStep
{
    /**
     * @var array<string, array{string, string}>
     */
    private const INDEXES = [
        'idx.order.primary_order_transaction' => ['primary_order_transaction_id', 'primary_order_transaction_version_id'],
        'idx.order.primary_order_delivery' => ['primary_order_delivery_id', 'primary_order_delivery_version_id'],
    ];

    public function getCreationTimestamp(): int
    {
        return 1796811701;
    }

    public function update(Connection $connection): void
    {
        $leadingColumns = $this->getLeadingColumnsOfIndexes($connection);

        $additions = [];
        foreach (self::INDEXES as $name => $columns) {
            // Shops that already added such an index under another name keep theirs instead of getting a duplicate
            if (\in_array($columns, $leadingColumns, true)) {
                continue;
            }

            $additions[] = \sprintf('ADD INDEX `%s` (`%s`, `%s`)', $name, $columns[0], $columns[1]);
        }

        if ($additions === []) {
            return;
        }

        // One statement builds both indexes in a single pass over the table
        $this->executeDdlStatement(
            $connection,
            'ALTER TABLE `order` ' . implode(', ', $additions) . ', ALGORITHM=INPLACE, LOCK=NONE'
        );
    }

    /**
     * @return list<array{string, string}>
     */
    private function getLeadingColumnsOfIndexes(Connection $connection): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT `INDEX_NAME` AS `index_name`, `SEQ_IN_INDEX` AS `position`, `COLUMN_NAME` AS `column_name`
             FROM `information_schema`.`STATISTICS`
             WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table AND `SEQ_IN_INDEX` <= 2',
            ['table' => 'order']
        );

        $columnsByIndex = [];
        foreach ($rows as $row) {
            $columnsByIndex[(string) $row['index_name']][(int) $row['position']] = (string) $row['column_name'];
        }

        $leadingColumns = [];
        foreach ($columnsByIndex as $columns) {
            if (isset($columns[1], $columns[2])) {
                $leadingColumns[] = [$columns[1], $columns[2]];
            }
        }

        return $leadingColumns;
    }
}
