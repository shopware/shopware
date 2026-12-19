<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Elasticsearch\Framework\SystemUpdateListener;

/**
 * @internal
 */
#[Package('framework')]
class Migration1797584710ScheduleProductDisplayGroupKeyReindex extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797584710;
    }

    public function update(Connection $connection): void
    {
        if ($this->isInstallation()) {
            return;
        }

        // Preserve other pending rebuilds, including the wildcard for a full reindex.
        $connection->executeStatement(
            <<<'SQL'
            INSERT INTO app_config (`key`, `value`)
            VALUES (?, JSON_ARRAY('product'))
            ON DUPLICATE KEY UPDATE `value` = CASE
                WHEN NOT JSON_VALID(`value`) THEN `value`
                WHEN JSON_TYPE(`value`) <> 'ARRAY' THEN `value`
                WHEN JSON_CONTAINS(`value`, '"*"') OR JSON_CONTAINS(`value`, '"product"') THEN `value`
                ELSE JSON_ARRAY_APPEND(`value`, '$', 'product')
            END
            SQL,
            [SystemUpdateListener::CONFIG_KEY]
        );
    }
}
