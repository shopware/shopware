<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1795500000RebuildProductDescriptionTeaser extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795500000;
    }

    public function update(Connection $connection): void
    {
        $this->registerIndexer($connection, 'product.description_teaser.indexer');
    }
}
