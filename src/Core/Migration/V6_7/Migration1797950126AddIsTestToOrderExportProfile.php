<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1797950126AddIsTestToOrderExportProfile extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797950126;
    }

    public function update(Connection $connection): void
    {
        // older migrations numbered the technical name if a copy of the profile already had it
        $profile = $connection->fetchAssociative(
            'SELECT `id`, `mapping` FROM `import_export_profile` WHERE `technical_name` REGEXP :technicalName AND `system_default` = 1',
            ['technicalName' => '^default_orders(_[0-9]+)?$']
        );

        if ($profile === false) {
            return;
        }

        $mapping = json_decode((string) $profile['mapping'], true);

        if (!\is_array($mapping) || \in_array('isTest', array_column($mapping, 'key'), true)) {
            return;
        }

        // the export sorts by position, and a missing one counts as 0
        $position = max([0, ...array_column($mapping, 'position')]) + 1;
        $mapping[] = ['key' => 'isTest', 'mappedKey' => 'is_test', 'position' => $position];

        $connection->update('import_export_profile', ['mapping' => json_encode($mapping, \JSON_THROW_ON_ERROR)], ['id' => $profile['id']]);
    }
}
