<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1798034787AddOrphanedAtToSeoUrl extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798034787;
    }

    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'seo_url', 'orphaned_at', 'DATETIME(3)');
    }
}
