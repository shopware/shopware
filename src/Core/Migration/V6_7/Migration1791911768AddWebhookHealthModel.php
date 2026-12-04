<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\AddColumnTrait;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('framework')]
class Migration1791911768AddWebhookHealthModel extends MigrationStep
{
    use AddColumnTrait;

    private const DELIVERY_STATUS_INDEX = 'idx.webhook_delivery.status_webhook';

    public function getCreationTimestamp(): int
    {
        return 1791911768;
    }

    public function update(Connection $connection): void
    {
        $this->createWebhookHealthTable($connection);
        $this->addColumn($connection, 'webhook_health', 'trial_delivery_id', 'BIGINT UNSIGNED');
        $this->addColumn($connection, 'webhook_health', 'suspension_started_at', 'DATETIME(3)');

        $this->addColumn($connection, 'webhook_event_log', 'failure_reason', 'VARCHAR(32)');

        if (!TableHelper::indexExists($connection, 'webhook_delivery', self::DELIVERY_STATUS_INDEX)) {
            $this->executeDdlStatement(
                $connection,
                'CREATE INDEX `' . self::DELIVERY_STATUS_INDEX . '` ON `webhook_delivery` (`delivery_status`, `webhook_id`)'
            );
        }
    }

    private function createWebhookHealthTable(Connection $connection): void
    {
        if (TableHelper::tableExists($connection, 'webhook_health')) {
            return;
        }

        $connection->executeStatement('
            CREATE TABLE `webhook_health` (
                `webhook_id`                     BINARY(16) NOT NULL,
                `endpoint_state`                 VARCHAR(20) NOT NULL DEFAULT \'healthy\',
                `consecutive_transient_failures` INT UNSIGNED NOT NULL DEFAULT 0,
                `consecutive_non_transient_failures` INT UNSIGNED NOT NULL DEFAULT 0,
                `degraded_cycle_count`           INT UNSIGNED NOT NULL DEFAULT 0,
                `cooldown_until`                 DATETIME(3) NULL,
                `suspended_since`                DATETIME(3) NULL,
                `disabled_since`                 DATETIME(3) NULL,
                `disabled_origin`                VARCHAR(16) NULL,
                `trial_delivery_id`              BIGINT UNSIGNED NULL,
                `suspension_started_at`          DATETIME(3) NULL,
                `created_at`                     DATETIME(3) NOT NULL,
                `updated_at`                     DATETIME(3) NULL,
                PRIMARY KEY (`webhook_id`),
                KEY `idx.webhook_health.probe_due` (`endpoint_state`, `cooldown_until`),
                CONSTRAINT `fk.webhook_health.webhook_id`
                    FOREIGN KEY (`webhook_id`) REFERENCES `webhook` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }
}
