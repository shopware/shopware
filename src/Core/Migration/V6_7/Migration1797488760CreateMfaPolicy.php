<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
class Migration1797488760CreateMfaPolicy extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797488760;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS mfa_policy (
                scope_id VARBINARY(32) NOT NULL,
                role_id BINARY(16) DEFAULT NULL,
                max_age_minutes INT UNSIGNED NOT NULL,
                PRIMARY KEY (scope_id),
                CONSTRAINT `fk.mfa_policy.role` FOREIGN KEY (role_id) REFERENCES acl_role (id) ON DELETE CASCADE
            )
            SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS mfa_proof (
                token_hash BINARY(32) NOT NULL,
                user_id BINARY(16) NOT NULL,
                verified_at BIGINT UNSIGNED NOT NULL,
                expires_at BIGINT UNSIGNED NOT NULL,
                device TINYINT(1) NOT NULL,
                PRIMARY KEY (token_hash),
                KEY `idx.mfa_proof.expires_at` (expires_at),
                CONSTRAINT `fk.mfa_proof.user` FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE
            )
            SQL);
    }
}
