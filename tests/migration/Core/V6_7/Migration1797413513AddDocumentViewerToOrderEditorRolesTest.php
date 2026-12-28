<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797413513AddDocumentViewerToOrderEditorRoles;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1797413513AddDocumentViewerToOrderEditorRoles::class)]
class Migration1797413513AddDocumentViewerToOrderEditorRolesTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    private Migration1797413513AddDocumentViewerToOrderEditorRoles $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1797413513AddDocumentViewerToOrderEditorRoles();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797413513, $this->migration->getCreationTimestamp());
    }

    public function testAddsDocumentViewerToOrderEditorRoles(): void
    {
        $roleId = $this->createRole(['order.viewer', 'order.editor', 'order:read', 'order:update']);

        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        static::assertSame([
            'order.viewer',
            'order.editor',
            'order:read',
            'order:update',
            'document.viewer',
            'document_base_config:read',
            'document_base_config_sales_channel:read',
        ], $this->fetchPrivileges($roleId));
    }

    public function testKeepsRolesThatAlreadyHaveDocumentViewer(): void
    {
        $storedPrivileges = [
            'order.viewer',
            'order.editor',
            'document.viewer',
            'document_base_config:read',
            'document_base_config_sales_channel:read',
        ];
        $roleId = $this->createRole($storedPrivileges);

        $this->migration->update($this->connection);

        static::assertSame($storedPrivileges, $this->fetchPrivileges($roleId));
    }

    public function testRolesWithoutOrderEditorAreNotUpdated(): void
    {
        $roleId = $this->createRole(['order.viewer', 'order:read']);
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
            'name' => 'test order editor acl migration',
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
