<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('fundamentals@discovery')]
class Migration1796311462SetLanguageActiveDefault extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796311462;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('ALTER TABLE `language` ALTER COLUMN `active` SET DEFAULT 1');
    }
}
