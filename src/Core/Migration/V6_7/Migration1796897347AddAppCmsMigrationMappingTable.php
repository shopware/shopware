<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('discovery')]
class Migration1796897347AddAppCmsMigrationMappingTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796897347;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `app_cms_migration_mapping` (
                `id` BINARY(16) NOT NULL,
                `app_id` BINARY(16) NOT NULL,
                `kind` VARCHAR(16) NOT NULL,
                `type` VARCHAR(255) NOT NULL,
                `mapping` JSON NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.app_cms_migration_mapping.app_kind_type` (`app_id`, `kind`, `type`),
                CONSTRAINT `json.app_cms_migration_mapping.mapping` CHECK (JSON_VALID(`mapping`)),
                CONSTRAINT `fk.app_cms_migration_mapping.app_id`
                    FOREIGN KEY (`app_id`) REFERENCES `app` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }
}
