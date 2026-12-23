<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1796223380ExpandProductSearchKeyword extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796223380;
    }

    public function update(Connection $connection): void
    {
        $length = $connection->fetchOne(
            'SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['product_search_keyword', 'keyword']
        );

        if ($length === false || (int) $length >= 500) {
            return;
        }

        $connection->executeStatement('ALTER TABLE `product_search_keyword` MODIFY COLUMN `keyword` VARCHAR(500) NOT NULL, ALGORITHM=INPLACE, LOCK=NONE');
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
