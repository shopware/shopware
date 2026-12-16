<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The saved views of the Layout overview of the Experience Studio. A view belongs to the user who created it: only
 * that user can change or delete it, so it is deleted with the user instead of staying behind without an owner.
 *
 * @internal
 */
#[Package('framework')]
class Migration1797233820ContentLayoutOverviewView extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797233820;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `content_layout_overview_view` (
                `id` BINARY(16) NOT NULL,
                `name` VARCHAR(255) NOT NULL,
                `shared` TINYINT(1) NOT NULL DEFAULT 0,
                `state` JSON NOT NULL,
                `created_by_id` BINARY(16) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                KEY `idx.content_layout_overview_view.created_by_id` (`created_by_id`),
                CONSTRAINT `json.content_layout_overview_view.state` CHECK (JSON_VALID(`state`)),
                CONSTRAINT `fk.content_layout_overview_view.created_by_id` FOREIGN KEY (`created_by_id`)
                    REFERENCES `user` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            SQL);
    }
}
