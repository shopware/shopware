<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1798197174AddRunColumnsToProductExport extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798197174;
    }

    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'product_export', 'run_id', 'BINARY(16)');
        $this->addColumn($connection, 'product_export', 'run_heartbeat_at', 'DATETIME(3)');
    }
}
