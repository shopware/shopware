<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
class Migration1797590011ImportLegacyTotpSecrets extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797590011;
    }

    public function update(Connection $connection): void
    {
        // Fresh installs and shops without 6.6 credentials do not need a usable encryption key.
        if (!$connection->fetchOne('SELECT 1 FROM user_totp WHERE legacy_secret IS NOT NULL OR legacy_pending IS NOT NULL LIMIT 1')) {
            return;
        }

        $appSecret = (string) EnvironmentHelper::getVariable('APP_SECRET');
        $key = (string) EnvironmentHelper::getVariable('SHOPWARE_ENCRYPTION_KEY', $appSecret);
        $store = new SecretStore($connection, new SecretCipher($key));
        $importer = new TotpSecrets(
            $connection,
            static fn (): SecretStore => $store,
            $appSecret,
            (string) EnvironmentHelper::getVariable('SHOPWARE_PREVIOUS_ENCRYPTION_KEY')
        );

        $importer->importLegacySecrets();
    }
}
