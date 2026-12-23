<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('discovery')]
class Migration1797412845AddMediaMimeTypeIndex extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797412845;
    }

    public function update(Connection $connection): void
    {
        if (TableHelper::indexExists($connection, 'media', 'idx.media.mime_type')) {
            return;
        }

        $this->executeDdlStatement(
            $connection,
            'ALTER TABLE `media` ADD INDEX `idx.media.mime_type` (`mime_type`), ALGORITHM=INPLACE, LOCK=NONE'
        );
    }
}
