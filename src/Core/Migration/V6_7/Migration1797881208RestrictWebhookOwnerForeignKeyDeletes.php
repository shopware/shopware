<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Aligns the webhook owner foreign keys with the RestrictDelete flag defined on
 * UserDefinition::webhooks and IntegrationDefinition::webhooks.
 *
 * @internal
 */
#[Package('framework')]
class Migration1797881208RestrictWebhookOwnerForeignKeyDeletes extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797881208;
    }

    public function update(Connection $connection): void
    {
        // Two statements per FK: MariaDB keeps a stale foreign key entry when one statement drops and re-adds the same name.
        /** @phpstan-ignore shopware.dropStatement (FK is immediately re-added with ON DELETE RESTRICT) */
        $this->dropForeignKeyIfExists($connection, 'webhook', 'fk.webhook.owner_user_id');
        $connection->executeStatement(
            'ALTER TABLE `webhook`
                ADD CONSTRAINT `fk.webhook.owner_user_id` FOREIGN KEY (`owner_user_id`)
                    REFERENCES `user` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE'
        );

        /** @phpstan-ignore shopware.dropStatement (FK is immediately re-added with ON DELETE RESTRICT) */
        $this->dropForeignKeyIfExists($connection, 'webhook', 'fk.webhook.owner_integration_id');
        $connection->executeStatement(
            'ALTER TABLE `webhook`
                ADD CONSTRAINT `fk.webhook.owner_integration_id` FOREIGN KEY (`owner_integration_id`)
                    REFERENCES `integration` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE'
        );
    }
}
