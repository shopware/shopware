<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('discovery')]
class Migration1797926796ExperienceStudioProductVisibilityPrivilege extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797926796;
    }

    public function update(Connection $connection): void
    {
        // The preview of a product template starts with a product of the selected sales channel.
        $this->addAdditionalPrivileges($connection, [
            'experience_studio.viewer' => [
                'product_visibility:read',
            ],
        ]);
    }
}
