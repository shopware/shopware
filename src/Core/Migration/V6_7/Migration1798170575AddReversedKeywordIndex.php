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
class Migration1798170575AddReversedKeywordIndex extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798170575;
    }

    public function update(Connection $connection): void
    {
        if (TableHelper::indexExists($connection, 'product_keyword_dictionary', 'idx.product_keyword_dictionary.language_id_reversed')) {
            return;
        }

        $this->executeDdlStatement(
            $connection,
            'ALTER TABLE `product_keyword_dictionary` ADD INDEX `idx.product_keyword_dictionary.language_id_reversed` (`language_id`, `reversed`), ALGORITHM=INPLACE, LOCK=NONE'
        );
    }
}
