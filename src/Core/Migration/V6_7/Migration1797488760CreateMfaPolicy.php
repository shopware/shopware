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
                PRIMARY KEY (scope_id),
                CONSTRAINT `fk.mfa_policy.role` FOREIGN KEY (role_id) REFERENCES acl_role (id) ON DELETE CASCADE
            )
            SQL);
        $this->addColumn($connection, 'refresh_token', 'login_method', 'VARCHAR(16)');
    }
}
