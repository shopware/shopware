<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_8;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationException;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('framework')]
class Migration1797590747RemoveLegacyTotpSecrets extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797590747;
    }

    public function update(Connection $connection): void
    {
    }

    public function updateDestructive(Connection $connection): void
    {
        if (!TableHelper::columnExists($connection, 'user_mfa', 'totp_secrets')) {
            return;
        }

        if ($connection->fetchOne('SELECT 1 FROM user_mfa WHERE totp_secrets IS NOT NULL LIMIT 1')) {
            throw MigrationException::migrationError('Complete the 6.6 TOTP migration before removing user_mfa.totp_secrets.');
        }

        $this->dropColumnIfExists($connection, 'user_mfa', 'totp_secrets');
    }
}
