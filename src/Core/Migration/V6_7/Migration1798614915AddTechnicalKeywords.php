<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1798614915AddTechnicalKeywords extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798614915;
    }

    public function update(Connection $connection): void
    {
        if (!TableHelper::columnExists($connection, 'product_keyword_dictionary', 'is_technical')) {
            $this->executeDdlStatement(
                $connection,
                'ALTER TABLE `product_keyword_dictionary`
                 ADD COLUMN `is_technical` TINYINT(1) GENERATED ALWAYS AS (`keyword` REGEXP \'^[^ ]*[0-9][^ ]*$\') VIRTUAL'
            );
        }

        if (!TableHelper::indexExists($connection, 'product_keyword_dictionary', 'idx.product_keyword_dictionary.technical_keyword')) {
            $this->executeDdlStatement(
                $connection,
                'ALTER TABLE `product_keyword_dictionary`
                 ADD INDEX `idx.product_keyword_dictionary.technical_keyword` (`language_id`, `is_technical`, `keyword`),
                 ADD INDEX `idx.product_keyword_dictionary.technical_reversed` (`language_id`, `is_technical`, `reversed`),
                 ALGORITHM=INPLACE, LOCK=NONE'
            );
        }
    }
}
