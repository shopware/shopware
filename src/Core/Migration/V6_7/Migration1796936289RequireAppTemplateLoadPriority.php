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
class Migration1796936289RequireAppTemplateLoadPriority extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796936289;
    }

    public function update(Connection $connection): void
    {
        $column = TableHelper::getColumnOfTable($connection, 'app', 'template_load_priority');
        if ($column->isNotNull && (string) $column->defaultValue === '0') {
            return;
        }

        $connection->executeStatement('UPDATE `app` SET `template_load_priority` = 0 WHERE `template_load_priority` IS NULL');
        $this->executeDdlStatement($connection, 'ALTER TABLE `app` MODIFY COLUMN `template_load_priority` INT NOT NULL DEFAULT 0');
    }
}
