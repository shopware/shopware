<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_6;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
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
     * The column is unused now that recoveries are stored as a verifier. Defaulting it to an empty string
     * lets writers omit it until it is dropped with the user_recovery entity in a later major.
     */
    private function freeLegacyHashColumn(Connection $connection): void
    {
        if (!$this->columnExists($connection, 'user_recovery', 'hash')) {
            return;
        }

        $this->executeDdlStatement($connection, 'ALTER TABLE `user_recovery` MODIFY COLUMN `hash` VARCHAR(255) NOT NULL DEFAULT \'\'');
    }
}
