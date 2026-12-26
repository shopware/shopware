<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Adds a revision to `cart`, incremented on every update, so `CartPersister::save()`
 * can use compare-and-swap updates and avoid overwriting concurrent mutations.
 *
 * @internal
 */
#[Package('checkout')]
class Migration1797962955AddCartRevision extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797962955;
    }

    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'cart', 'revision', 'BIGINT UNSIGNED', false, '0');
    }
}
