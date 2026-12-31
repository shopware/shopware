<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class Migration1792683630AddNotificationLifetimeConfig extends MigrationStep
{
    private const THIRTY_DAYS_IN_SECONDS = 30 * 24 * 60 * 60;

    public function getCreationTimestamp(): int
    {
        return 1792683630;
    }

    public function update(Connection $connection): void
    {
        $config = $connection->fetchOne(
            'SELECT 1 FROM `system_config` WHERE `configuration_key` = ? AND `sales_channel_id` IS NULL',
            ['core.notification.entryLifetimeSeconds']
        );

        if ($config !== false) {
            return;
        }

        $connection->insert('system_config', [
            'id' => Uuid::randomBytes(),
            'configuration_key' => 'core.notification.entryLifetimeSeconds',
            'configuration_value' => json_encode(['_value' => self::THIRTY_DAYS_IN_SECONDS]),
            'sales_channel_id' => null,
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }
}
