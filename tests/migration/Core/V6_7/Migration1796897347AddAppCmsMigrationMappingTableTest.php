<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1796897347AddAppCmsMigrationMappingTable;
use Shopware\Tests\Integration\Core\Framework\App\AppFixture;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(Migration1796897347AddAppCmsMigrationMappingTable::class)]
class Migration1796897347AddAppCmsMigrationMappingTableTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    private ?AppEntity $app = null;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DROP TABLE IF EXISTS `app_cms_migration_mapping`');
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            $this->connection->delete('app', ['id' => Uuid::fromHexToBytes($this->app->getId())]);
            $this->connection->delete('integration', ['id' => Uuid::fromHexToBytes($this->app->getIntegrationId())]);
            $this->connection->delete('acl_role', ['id' => Uuid::fromHexToBytes($this->app->getAclRoleId())]);
        }

        (new Migration1796897347AddAppCmsMigrationMappingTable())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796897347, (new Migration1796897347AddAppCmsMigrationMappingTable())->getCreationTimestamp());
    }

    public function testCreatesTheTable(): void
    {
        $migration = new Migration1796897347AddAppCmsMigrationMappingTable();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $columns = $this->connection->fetchFirstColumn('SHOW COLUMNS FROM `app_cms_migration_mapping`');
        static::assertEqualsCanonicalizing(['id', 'app_id', 'kind', 'type', 'mapping', 'created_at', 'updated_at'], $columns);
    }

    public function testAllowsOneMappingPerAppKindAndType(): void
    {
        (new Migration1796897347AddAppCmsMigrationMappingTable())->update($this->connection);
        $this->app = (new AppFixture(static::getContainer()->get('app.repository')))->createAppFromData();
        $this->insertMapping('image');
        $this->insertMapping('text');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertMapping('image');
    }

    public function testDeletesTheMappingsWithTheirApp(): void
    {
        (new Migration1796897347AddAppCmsMigrationMappingTable())->update($this->connection);
        $app = (new AppFixture(static::getContainer()->get('app.repository')))->createAppFromData();
        $this->app = $app;
        $this->insertMapping('image');

        $this->connection->delete('app', ['id' => Uuid::fromHexToBytes($app->getId())]);

        static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `app_cms_migration_mapping`'));
    }

    private function insertMapping(string $type): void
    {
        \assert($this->app !== null);

        $this->connection->insert('app_cms_migration_mapping', [
            'id' => Uuid::randomBytes(),
            'app_id' => Uuid::fromHexToBytes($this->app->getId()),
            'kind' => 'elements',
            'type' => $type,
            'mapping' => json_encode(['layout' => [['component' => 'AcmeApp:Image']]], \JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }
}
