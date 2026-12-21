<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1797583528AddProductDisplayGroupKey extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797583528;
    }

    public function update(Connection $connection): void
    {
        if ($this->columnExists($connection, 'product', 'display_group_key')) {
            return;
        }

        // Older installations can still have shorter group identifiers. Avoid zero-padding those into a SHA-256 key.
        $this->executeDdlStatement($connection, '
            ALTER TABLE product ADD COLUMN display_group_key BINARY(32)
                GENERATED ALWAYS AS (UNHEX(IF(CHAR_LENGTH(display_group) = 64, display_group, SHA2(display_group, 256)))) VIRTUAL,
                ALGORITHM=INSTANT
        ');
    }
}
