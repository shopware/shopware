<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797243146ExperienceStudioDeleterPrivileges;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(Migration1797243146ExperienceStudioDeleterPrivileges::class)]
class Migration1797243146ExperienceStudioDeleterPrivilegesTest extends TestCase
{
    use MigrationTestTrait;

    private const ADDED_PRIVILEGES = [
        'product_content_layout:delete',
        'category_content_layout:delete',
        'landing_page_content_layout:delete',
    ];

    private Connection $connection;

    private Migration1797243146ExperienceStudioDeleterPrivileges $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1797243146ExperienceStudioDeleterPrivileges();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797243146, $this->migration->getCreationTimestamp());
    }

    public function testAddsTheDeletePrivilegesToTheDeleterRoleIdempotently(): void
    {
        $roleId = $this->createRole(['experience_studio.deleter', 'content_layout:delete', 'custom:read']);

        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        $privileges = $this->fetchPrivileges($roleId);

        static::assertContains('experience_studio.deleter', $privileges);
        static::assertContains('custom:read', $privileges);
        foreach (self::ADDED_PRIVILEGES as $privilege) {
            static::assertCount(1, array_keys($privileges, $privilege, true), $privilege);
        }
    }

    public function testOtherRolesAreNotUpdated(): void
    {
        $roleId = $this->createRole(['experience_studio.viewer', 'experience_studio.editor']);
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
            'name' => 'test experience studio deleter acl migration',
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
        $privileges = $this->connection->fetchOne(
            'SELECT `privileges` FROM `acl_role` WHERE id = :id',
            ['id' => $roleId]
        );
        static::assertIsString($privileges);

        $decoded = json_decode($privileges, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($decoded);
        static::assertTrue(array_is_list($decoded));

        /** @var list<string> $decoded */
        return $decoded;
    }
}
