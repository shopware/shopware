<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('after-sales')]
class Migration1795792085AddDocumentBaseConfigDisplayInCustomerAccount extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795792085;
    }

    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'document_base_config', 'display_in_customer_account', 'TINYINT(1)');

        $connection->executeStatement(<<<'SQL'
            UPDATE `document_base_config`
            SET `display_in_customer_account` = (JSON_EXTRACT(`config`, '$.displayInCustomerAccount') = TRUE)
            WHERE `config` IS NOT NULL
              AND JSON_TYPE(JSON_EXTRACT(`config`, '$.displayInCustomerAccount')) = 'BOOLEAN'
        SQL);
    }
}
