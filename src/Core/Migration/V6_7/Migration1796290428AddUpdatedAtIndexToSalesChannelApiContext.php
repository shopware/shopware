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
class Migration1796290428AddUpdatedAtIndexToSalesChannelApiContext extends MigrationStep
{
    private const INDEX_NAME = 'idx.sales_channel_api_context.updated_at';

    public function getCreationTimestamp(): int
    {
        return 1796290428;
    }

    public function update(Connection $connection): void
    {
        if (TableHelper::indexExists($connection, 'sales_channel_api_context', self::INDEX_NAME)) {
            return;
        }

        // online build or failure: storefront requests write this table during the update
        $this->executeDdlStatement(
            $connection,
            'CREATE INDEX `' . self::INDEX_NAME . '` ON `sales_channel_api_context` (`updated_at`) ALGORITHM=INPLACE LOCK=NONE'
        );
    }
}
