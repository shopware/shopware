<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_6;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
class Migration1797487830CreateUserTotp extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797487830;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS user_totp (
                user_id BINARY(16) NOT NULL,
                active TINYINT(1) NOT NULL DEFAULT 0,
                last_step BIGINT UNSIGNED DEFAULT NULL,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                retry_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                reset_hash BINARY(32) DEFAULT NULL,
                reset_until BIGINT UNSIGNED DEFAULT NULL,
                setup_hash BINARY(32) DEFAULT NULL,
                setup_until BIGINT UNSIGNED DEFAULT NULL,
                legacy_secret BLOB DEFAULT NULL,
                legacy_pending BLOB DEFAULT NULL,
                PRIMARY KEY (user_id),
                CONSTRAINT `fk.user_totp.user` FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE
            )
            SQL);
    }
}
