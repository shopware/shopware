<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
class Migration1796047883CreateAppRecoveryTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796047883;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `app_recovery` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `app_name` VARCHAR(255) NOT NULL,
                `type` VARCHAR(32) NOT NULL,
                `secret` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
                `expires_at` DATETIME(3) NULL,
                `payload` JSON NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.app_recovery.type_app_name_secret` (`type`, `app_name`, `secret`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');

        if ($connection->fetchOne('SELECT 1 FROM app_recovery LIMIT 1') !== false) {
            return;
        }

        foreach ($this->unconfirmedSecretsByApp($connection) as $appName => $secrets) {
            foreach (array_reverse($secrets) as $secret) {
                $connection->insert('app_recovery', ['app_name' => $appName, 'type' => 'unconfirmed', 'secret' => $secret]);
            }
        }

        foreach ($connection->fetchAllKeyValue('SELECT name, app_secret FROM deleted_apps') as $appName => $secret) {
            $connection->insert('app_recovery', ['app_name' => $appName, 'type' => 'deleted', 'secret' => $secret]);
        }
    }

    public function updateDestructive(Connection $connection): void
    {
        $this->dropColumnIfExists($connection, 'app', 'unconfirmed_app_secrets');
        $this->dropTableIfExists($connection, 'deleted_apps');
    }

    /**
     * @return array<string, list<string>>
     */
    private function unconfirmedSecretsByApp(Connection $connection): array
    {
        $rows = [
            ...$connection->fetchAllNumeric('SELECT name, unconfirmed_app_secrets FROM app WHERE unconfirmed_app_secrets IS NOT NULL'),
            ...$connection->fetchAllNumeric('SELECT name, unconfirmed_app_secrets FROM deleted_apps WHERE unconfirmed_app_secrets IS NOT NULL'),
        ];

        $secretsByApp = [];
        foreach ($rows as [$appName, $secrets]) {
            /** @var list<string> $secrets */
            $secrets = json_decode((string) $secrets, true, 512, \JSON_THROW_ON_ERROR);
            $secretsByApp[(string) $appName] = array_values(array_unique([...$secretsByApp[(string) $appName] ?? [], ...$secrets]));
        }

        return $secretsByApp;
    }
}
