<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1796058199AddIsTestToOrder extends MigrationStep
{
    private const INDEX_NAME = 'idx.order.is_test';

    public function getCreationTimestamp(): int
    {
        return 1796058199;
    }

    public function update(Connection $connection): void
    {
        $this->addColumn(
            connection: $connection,
            table: 'order',
            column: 'is_test',
            type: 'TINYINT(1)',
            nullable: false,
            default: '0',
        );

        // Test orders are rare: the promotion recount and the usage data export, which leave them out,
        // find them through this index instead of reading every order.
        if (TableHelper::indexExists($connection, 'order', self::INDEX_NAME)) {
            return;
        }

        $this->executeDdlStatement($connection, 'CREATE INDEX `' . self::INDEX_NAME . '` ON `order` (`is_test`)');
    }
}
