<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1796936289RequireAppTemplateLoadPriority;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1796936289RequireAppTemplateLoadPriority::class)]
class Migration1796936289RequireAppTemplateLoadPriorityTest extends TestCase
{
    private Connection $connection;

    private string $integrationId;

    private string $roleId;

    private string $appWithoutPriorityId;

    private string $appWithPriorityId;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->integrationId = Uuid::randomBytes();
        $this->roleId = Uuid::randomBytes();
        $this->appWithoutPriorityId = Uuid::randomBytes();
        $this->appWithPriorityId = Uuid::randomBytes();

        $this->connection->executeStatement('ALTER TABLE `app` MODIFY COLUMN `template_load_priority` INT NULL DEFAULT 0');
        $this->connection->insert('integration', [
            'id' => $this->integrationId,
            'label' => 'App priority migration test',
            'access_key' => 'SWIA' . Uuid::randomHex(),
            'secret_access_key' => 'secret',
            'created_at' => '2020-01-01 00:00:00',
        ]);
        $this->connection->insert('acl_role', [
            'id' => $this->roleId,
            'name' => 'App priority migration test',
            'privileges' => '[]',
            'created_at' => '2020-01-01 00:00:00',
        ]);

        $app = [
            'path' => 'custom/apps',
            'version' => '1.0.0',
            'integration_id' => $this->integrationId,
            'acl_role_id' => $this->roleId,
            'created_at' => '2020-01-01 00:00:00',
        ];
        $this->connection->insert('app', $app + [
            'id' => $this->appWithoutPriorityId,
            'name' => 'AppWithoutPriority',
            'template_load_priority' => null,
        ]);
        $this->connection->insert('app', $app + [
            'id' => $this->appWithPriorityId,
            'name' => 'AppWithPriority',
            'template_load_priority' => -5,
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->delete('app', ['id' => $this->appWithoutPriorityId]);
        $this->connection->delete('app', ['id' => $this->appWithPriorityId]);
        $this->connection->delete('integration', ['id' => $this->integrationId]);
        $this->connection->delete('acl_role', ['id' => $this->roleId]);

        (new Migration1796936289RequireAppTemplateLoadPriority())->update($this->connection);
    }

    public function testMigrationBackfillsOnlyMissingPrioritiesAndRequiresAnInteger(): void
    {
        $migration = new Migration1796936289RequireAppTemplateLoadPriority();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $priorities = $this->connection->fetchAllKeyValue(
            'SELECT `id`, `template_load_priority` FROM `app` WHERE `id` IN (:withoutPriority, :withPriority)',
            ['withoutPriority' => $this->appWithoutPriorityId, 'withPriority' => $this->appWithPriorityId],
        );
        static::assertSame('0', (string) $priorities[$this->appWithoutPriorityId]);
        static::assertSame('-5', (string) $priorities[$this->appWithPriorityId]);

        $column = TableHelper::getColumnOfTable($this->connection, 'app', 'template_load_priority');
        static::assertTrue($column->isNotNull);
        static::assertSame('0', (string) $column->defaultValue);
    }
}
