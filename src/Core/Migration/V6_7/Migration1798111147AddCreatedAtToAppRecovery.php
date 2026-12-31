<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
class Migration1798111147AddCreatedAtToAppRecovery extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798111147;
    }

    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'app_recovery', 'created_at', 'DATETIME(3)');
    }
}
