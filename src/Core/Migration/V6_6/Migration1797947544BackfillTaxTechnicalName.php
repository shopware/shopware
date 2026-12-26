<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_6;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1797947544BackfillTaxTechnicalName extends MigrationStep
{
    private const TECHNICAL_NAMES = [
        'Standard rate' => 'standard_rate',
        'Reduced rate' => 'reduced_rate',
        'Reduced rate 2' => 'reduced_rate_2',
    ];

    public function getCreationTimestamp(): int
    {
        return 1797947544;
    }

    public function update(Connection $connection): void
    {
        foreach (self::TECHNICAL_NAMES as $name => $technicalName) {
            $assigned = $connection->fetchOne(
                'SELECT 1 FROM `tax` WHERE `technical_name` = :technicalName',
                ['technicalName' => $technicalName]
            );

            if ($assigned !== false) {
                continue;
            }

            $id = $connection->fetchOne(
                'SELECT `id` FROM `tax` WHERE `name` = :name ORDER BY `created_at` ASC, `id` ASC LIMIT 1',
                ['name' => $name]
            );

            if ($id === false) {
                continue;
            }

            $connection->executeStatement(
                'UPDATE `tax` SET `technical_name` = :technicalName WHERE `id` = :id AND `technical_name` IS NULL',
                ['technicalName' => $technicalName, 'id' => $id]
            );
        }
    }
}
