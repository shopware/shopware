<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1796806423RequireShippingMethodTaxType extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796806423;
    }

    public function update(Connection $connection): void
    {
        if (TableHelper::getColumnOfTable($connection, 'shipping_method', 'tax_type')->isNotNull) {
            return;
        }

        $connection->executeStatement('UPDATE `shipping_method` SET `tax_type` = \'auto\' WHERE `tax_type` IS NULL');
        $this->executeDdlStatement($connection, 'ALTER TABLE `shipping_method` MODIFY COLUMN `tax_type` VARCHAR(50) NOT NULL DEFAULT \'auto\'');
    }
}
