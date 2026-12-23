<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1798013297AddUserRoleAssignmentToUsersAndPermissionsEditorRoles;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1798013297AddUserRoleAssignmentToUsersAndPermissionsEditorRoles::class)]
class Migration1798013297AddUserRoleAssignmentToUsersAndPermissionsEditorRolesTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    private Migration1798013297AddUserRoleAssignmentToUsersAndPermissionsEditorRoles $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1798013297AddUserRoleAssignmentToUsersAndPermissionsEditorRoles();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798013297, $this->migration->getCreationTimestamp());
    }

    public function testAddsTheRoleAssignmentToUsersAndPermissionsEditorRoles(): void
    {
        $roleId = $this->createRole(['users_and_permissions.viewer', 'users_and_permissions.editor', 'user:read', 'user:update']);

        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        static::assertSame([
            'users_and_permissions.viewer',
            'users_and_permissions.editor',
            'user:read',
            'user:update',
            'acl_user_role:create',
            'acl_user_role:delete',
        ], $this->fetchPrivileges($roleId));
    }

    public function testKeepsRolesThatAlreadyHaveTheRoleAssignment(): void
    {
        $storedPrivileges = [
            'users_and_permissions.editor',
            'acl_user_role:delete',
            'acl_user_role:create',
        ];
        $roleId = $this->createRole($storedPrivileges);

        $this->migration->update($this->connection);

        static::assertSame($storedPrivileges, $this->fetchPrivileges($roleId));
    }

    public function testRolesWithoutUsersAndPermissionsEditorAreNotUpdated(): void
    {
        $roleId = $this->createRole(['users_and_permissions.viewer', 'user:read']);
        $before = $this->connection->fetchAssociative('SELECT * FROM `acl_role` WHERE id = :id', ['id' => $roleId]);

        $this->migration->update($this->connection);

        $after = $this->connection->fetchAssociative('SELECT * FROM `acl_role` WHERE id = :id', ['id' => $roleId]);

        static::assertSame($before, $after);
    }

    /**
     * @param list<string> $privileges
     */
    private function createRole(array $privileges): string
    {
        $roleId = Uuid::randomBytes();

        $this->connection->insert('acl_role', [
            'id' => $roleId,
            'name' => 'test users and permissions editor acl migration',
            'privileges' => \json_encode($privileges, \JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $roleId;
    }

    /**
     * @return list<string>
     */
    private function fetchPrivileges(string $roleId): array
    {
        $privileges = $this->connection->fetchOne(
            'SELECT `privileges` FROM `acl_role` WHERE id = :id',
            ['id' => $roleId]
        );

        static::assertIsString($privileges);

        $decodedPrivileges = \json_decode($privileges, true, 512, \JSON_THROW_ON_ERROR);

        static::assertIsArray($decodedPrivileges);
        static::assertTrue(\array_is_list($decodedPrivileges));
        foreach ($decodedPrivileges as $decodedPrivilege) {
            static::assertIsString($decodedPrivilege);
        }

        /** @var list<string> $decodedPrivileges */
        return $decodedPrivileges;
    }
}
