<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
class Migration1797322321ReindexCheapestPriceForCloseoutFilter extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797322321;
    }

    public function update(Connection $connection): void
    {
        $this->registerIndexer($connection, 'product.indexer', ['product.cheapest-price']);
    }
}
