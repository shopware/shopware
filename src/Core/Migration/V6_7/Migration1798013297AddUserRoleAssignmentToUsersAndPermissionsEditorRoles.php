<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('framework')]
class Migration1798013297AddUserRoleAssignmentToUsersAndPermissionsEditorRoles extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798013297;
    }

    public function update(Connection $connection): void
    {
        $this->addAdditionalPrivileges($connection, [
            'users_and_permissions.editor' => [
                'acl_user_role:create',
                'acl_user_role:delete',
            ],
        ]);
    }
}
