<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_8;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1773329152AddAgenticAiSalesChannelType;

/**
 * Removes the Agentic Commerce sales channel type, which SwagAgenticCommerce provides from 6.8 on.
 * The type stays while sales channels use it or SwagAgenticCommerce relies on it.
 *
 * @internal
 */
#[Package('discovery')]
class Migration1796300484RemoveAgenticCommerceSalesChannelType extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796300484;
    }

    public function update(Connection $connection): void
    {
        $typeId = Uuid::fromHexToBytes(Migration1773329152AddAgenticAiSalesChannelType::SALES_CHANNEL_TYPE_ID);

        if ($this->isTypeInUse($connection, $typeId) || $this->hasExtensionMigrations($connection)) {
            return;
        }

        $connection->delete('sales_channel_type', ['id' => $typeId]);
    }

    /**
     * Sales channels of the type keep it, so their shops can still install SwagAgenticCommerce and continue with them.
     */
    private function isTypeInUse(Connection $connection, string $typeId): bool
    {
        return $connection->fetchOne(
            'SELECT 1 FROM `sales_channel` WHERE `type_id` = :typeId LIMIT 1',
            ['typeId' => $typeId],
        ) !== false;
    }

    /**
     * SwagAgenticCommerce adds the type only when it is missing, so once its migrations are recorded it relies on the existing row.
     * They stay recorded when the extension is uninstalled with its data kept.
     */
    private function hasExtensionMigrations(Connection $connection): bool
    {
        return $connection->fetchOne(
            'SELECT 1 FROM `migration` WHERE `class` LIKE :namespace LIMIT 1',
            ['namespace' => addcslashes('Swag\\AgenticCommerce\\', '\\_%') . '%'],
        ) !== false;
    }
}
