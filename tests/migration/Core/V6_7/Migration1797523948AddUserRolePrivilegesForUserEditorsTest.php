<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797523948AddUserRolePrivilegesForUserEditors;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797523948AddUserRolePrivilegesForUserEditors::class)]
class Migration1797523948AddUserRolePrivilegesForUserEditorsTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    private Migration1797523948AddUserRolePrivilegesForUserEditors $migration;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1797523948AddUserRolePrivilegesForUserEditors();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797523948, $this->migration->getCreationTimestamp());
    }

    public function testAddsTheUserRolePrivilegesToUserEditorRolesOnce(): void
    {
        $roleId = $this->createRole(['users_and_permissions.editor', 'user:update']);

        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        static::assertSame(
            ['users_and_permissions.editor', 'user:update', 'acl_user_role:create', 'acl_user_role:delete'],
            $this->fetchPrivileges($roleId)
        );
    }

    public function testKeepsRolesWithoutTheUserEditorPermission(): void
    {
        $roleId = $this->createRole(['users_and_permissions.viewer', 'user:read']);

        $this->migration->update($this->connection);

        static::assertSame(['users_and_permissions.viewer', 'user:read'], $this->fetchPrivileges($roleId));
    }

    /**
     * @param list<string> $privileges
     */
    private function createRole(array $privileges): string
    {
        $roleId = Uuid::randomBytes();

        $this->connection->insert('acl_role', [
            'id' => $roleId,
            'name' => 'role-' . Uuid::fromBytesToHex($roleId),
            'privileges' => json_encode($privileges, \JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $roleId;
    }

    /**
     * @return list<string>
     */
    private function fetchPrivileges(string $roleId): array
    {
        $privileges = $this->connection->fetchOne('SELECT `privileges` FROM `acl_role` WHERE `id` = :id', ['id' => $roleId]);

        return array_values(json_decode((string) $privileges, true, 512, \JSON_THROW_ON_ERROR));
    }
}
