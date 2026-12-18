<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The landing pages that the Layout overview of the Experience Studio created with a page. The delete of the page
 * deletes such a landing page without the privilege to delete landing pages, and only such a landing page. Both foreign
 * keys cascade: the delete of the page or of the landing page removes the row.
 *
 * @internal
 */
#[Package('framework')]
class Migration1797575200ContentLayoutLandingPage extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797575200;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `content_layout_landing_page` (
                `content_layout_id` BINARY(16) NOT NULL,
                `landing_page_id` BINARY(16) NOT NULL,
                `landing_page_version_id` BINARY(16) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`content_layout_id`, `landing_page_id`, `landing_page_version_id`),
                CONSTRAINT `fk.content_layout_landing_page.content_layout_id` FOREIGN KEY (`content_layout_id`)
                    REFERENCES `content_layout` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.content_layout_landing_page.landing_page_id` FOREIGN KEY (`landing_page_id`, `landing_page_version_id`)
                    REFERENCES `landing_page` (`id`, `version_id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            SQL);
    }
}
