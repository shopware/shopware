<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_6\Migration1765983627CreateDeletedAppsTable;
use Shopware\Core\Migration\V6_7\Migration1782518400AddUnconfirmedAppSecretsToApp;
use Shopware\Core\Migration\V6_7\Migration1786365555AddUnconfirmedSecretsToDeletedApps;
use Shopware\Core\Migration\V6_7\Migration1796047883CreateAppRecoveryTable;
use Shopware\Core\Migration\V6_7\Migration1798111147AddCreatedAtToAppRecovery;
use Shopware\Tests\Integration\Core\Framework\App\AppFixture;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1796047883CreateAppRecoveryTable::class)]
class Migration1796047883CreateAppRecoveryTableTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    private ?AppEntity $app = null;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->restoreOldStorage();
        $this->connection->executeStatement('DROP TABLE IF EXISTS app_recovery');
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            $this->connection->delete('app', ['id' => Uuid::fromHexToBytes($this->app->getId())]);
            $this->connection->delete('integration', ['id' => Uuid::fromHexToBytes($this->app->getIntegrationId())]);
            $this->connection->delete('acl_role', ['id' => Uuid::fromHexToBytes($this->app->getAclRoleId())]);
        }

        $this->restoreOldStorage();
        $this->connection->executeStatement('DELETE FROM deleted_apps');
        (new Migration1796047883CreateAppRecoveryTable())->update($this->connection);
        (new Migration1798111147AddCreatedAtToAppRecovery())->update($this->connection);
        $this->connection->executeStatement('DELETE FROM app_recovery');
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796047883, (new Migration1796047883CreateAppRecoveryTable())->getCreationTimestamp());
    }

    public function testMovesUnconfirmedAndDeletedAppSecrets(): void
    {
        $this->app = (new AppFixture(static::getContainer()->get('app.repository')))->createAppFromData();
        $this->connection->update(
            'app',
            ['unconfirmed_app_secrets' => json_encode(['pending-2', 'pending-1'], \JSON_THROW_ON_ERROR)],
            ['id' => Uuid::fromHexToBytes($this->app->getId())]
        );
        $this->connection->insert('deleted_apps', [
            'name' => 'deleted-app',
            'app_secret' => 'deleted-secret',
            'unconfirmed_app_secrets' => json_encode(['deleted-pending'], \JSON_THROW_ON_ERROR),
        ]);

        $migration = new Migration1796047883CreateAppRecoveryTable();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame([
            [$this->app->getName(), 'unconfirmed', 'pending-1'],
            [$this->app->getName(), 'unconfirmed', 'pending-2'],
            ['deleted-app', 'unconfirmed', 'deleted-pending'],
            ['deleted-app', 'deleted', 'deleted-secret'],
        ], $this->connection->fetchAllNumeric('SELECT app_name, type, secret FROM app_recovery ORDER BY id'));
    }

    public function testUpdateDestructiveDropsTheOldStorage(): void
    {
        $migration = new Migration1796047883CreateAppRecoveryTable();
        $migration->update($this->connection);
        $migration->updateDestructive($this->connection);

        static::assertFalse(TableHelper::columnExists($this->connection, 'app', 'unconfirmed_app_secrets'));
        static::assertFalse($this->connection->createSchemaManager()->tablesExist(['deleted_apps']));
    }

    private function restoreOldStorage(): void
    {
        (new Migration1765983627CreateDeletedAppsTable())->update($this->connection);
        (new Migration1782518400AddUnconfirmedAppSecretsToApp())->update($this->connection);
        (new Migration1786365555AddUnconfirmedSecretsToDeletedApps())->update($this->connection);
    }
}
