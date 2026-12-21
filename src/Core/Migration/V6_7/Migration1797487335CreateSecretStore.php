<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
class Migration1797487335CreateSecretStore extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797487335;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS secret_store (
                purpose VARBINARY(128) NOT NULL,
                owner_id VARBINARY(128) NOT NULL,
                key_id BINARY(32) NOT NULL,
                ciphertext MEDIUMBLOB NOT NULL,
                PRIMARY KEY (purpose, owner_id),
                KEY `idx.secret_store.key_id` (key_id)
            )
            SQL);
    }
}
