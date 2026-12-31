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
class Migration1798621453AddTypoTolerantKeywords extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798621453;
    }

    public function update(Connection $connection): void
    {
        if (!TableHelper::columnExists($connection, 'product_keyword_dictionary', 'typo_tolerant')) {
            $this->executeDdlStatement(
                $connection,
                'ALTER TABLE `product_keyword_dictionary`
                 ADD COLUMN `typo_tolerant` TINYINT(1) GENERATED ALWAYS AS (`keyword` NOT REGEXP \'^[^ ]*[0-9][^ ]*$\') VIRTUAL'
            );
        }

        if (!TableHelper::indexExists($connection, 'product_keyword_dictionary', 'idx.product_keyword_dictionary.typo_tolerant_keyword')) {
            $this->executeDdlStatement(
                $connection,
                'ALTER TABLE `product_keyword_dictionary`
                 ADD INDEX `idx.product_keyword_dictionary.typo_tolerant_keyword` (`language_id`, `typo_tolerant`, `keyword`),
                 ADD INDEX `idx.product_keyword_dictionary.typo_tolerant_reversed` (`language_id`, `typo_tolerant`, `reversed`),
                 ALGORITHM=INPLACE, LOCK=NONE'
            );
        }
    }
}
