<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('framework')]
class Migration1796991034AddNotificationCreatedAtIndex extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796991034;
    }

    public function update(Connection $connection): void
    {
        if (TableHelper::indexExists($connection, 'notification', 'idx.notification.created_at')) {
            return;
        }

        $connection->executeStatement('ALTER TABLE `notification` ADD INDEX `idx.notification.created_at` (`created_at`), ALGORITHM=INPLACE, LOCK=NONE');
    }
}
