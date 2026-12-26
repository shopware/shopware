<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_6;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1797947543AddTaxProvenanceColumns extends MigrationStep
{
    private const TECHNICAL_NAME_INDEX = 'uniq.tax.technical_name';

    public function getCreationTimestamp(): int
    {
        return 1797947543;
    }

    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'tax', 'technical_name', 'VARCHAR(255)');

        if (!TableHelper::indexExists($connection, 'tax', self::TECHNICAL_NAME_INDEX)) {
            $this->executeDdlStatement(
                $connection,
                'ALTER TABLE `tax` ADD CONSTRAINT `' . self::TECHNICAL_NAME_INDEX . '` UNIQUE (`technical_name`)'
            );
        }

        $this->addColumn($connection, 'tax_rule', 'shipped_tax_rate', 'DOUBLE(10,3)');
        $this->addColumn($connection, 'tax_rule', 'shipped_at', 'DATETIME(3)');
        $this->addColumn($connection, 'tax_rule', 'shipped_reviewed_at', 'DATETIME(3)');
    }
}
