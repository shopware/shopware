<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Recovery tokens created before this release are stored in plaintext and can no longer be redeemed,
 * because lookups now expect the keyed digest. The tokens expire after two hours anyway, so the rows
 * are dropped instead of migrated; a reset in progress at deploy time has to be requested again.
 *
 * @internal
 */
#[Package('checkout')]
class Migration1794399513InvalidatePlaintextRecoveryTokens extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1794399513;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('DELETE FROM `user_recovery`');
        $connection->executeStatement('DELETE FROM `customer_recovery`');
    }
}
