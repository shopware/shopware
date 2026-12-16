<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class Migration1795503003AddUserRecoveryTokenVerifier extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795503003;
    }

    public function update(Connection $connection): void
    {
        $added = $this->addColumn($connection, 'user_recovery', 'token_verifier', 'BINARY(32)');

        if (!$this->indexExists($connection, 'user_recovery', 'idx.user_recovery.token_verifier')) {
            $this->executeDdlStatement($connection, 'ALTER TABLE `user_recovery` ADD INDEX `idx.user_recovery.token_verifier` (`token_verifier`)');
        }

        if ($added) {
            // Existing rows hold a plaintext token no verifier can be derived from. Only on the upgrade
            // itself, so re-running the migration cannot drop live recoveries.
            $connection->executeStatement('DELETE FROM `user_recovery`');
        }

        $this->freeLegacyHashColumn($connection);
    }

    /**
     * The column is unused since 6.7. Defaulting it to an empty string lets writers omit it until
     * it is dropped in `updateDestructive()` of the 6.8 retirement migration.
     */
    private function freeLegacyHashColumn(Connection $connection): void
    {
        if (!TableHelper::columnExists($connection, 'user_recovery', 'hash')) {
            return;
        }

        $this->executeDdlStatement($connection, 'ALTER TABLE `user_recovery` MODIFY COLUMN `hash` VARCHAR(255) NOT NULL DEFAULT \'\'');
    }
}
