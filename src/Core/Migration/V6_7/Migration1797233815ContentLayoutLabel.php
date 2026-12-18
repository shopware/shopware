<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The labels of the Layout overview of the Experience Studio and the layouts that have them. The unique index makes a
 * label name unique in the binary collation of its column, so "Sale", "sale" and "Säle" are three labels. Both foreign
 * keys of the mapping cascade: the delete of a label or of a layout removes the label from the layout.
 *
 * @internal
 */
#[Package('framework')]
class Migration1797233815ContentLayoutLabel extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797233815;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `content_layout_label` (
                `id` BINARY(16) NOT NULL,
                `name` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
                `color` VARCHAR(32) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE INDEX `uniq.content_layout_label.name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            SQL);

        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `content_layout_label_mapping` (
                `content_layout_id` BINARY(16) NOT NULL,
                `content_layout_label_id` BINARY(16) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`content_layout_id`, `content_layout_label_id`),
                CONSTRAINT `fk.content_layout_label_mapping.content_layout_id` FOREIGN KEY (`content_layout_id`)
                    REFERENCES `content_layout` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.content_layout_label_mapping.content_layout_label_id` FOREIGN KEY (`content_layout_label_id`)
                    REFERENCES `content_layout_label` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            SQL);
    }
}
