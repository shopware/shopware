<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_8;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationException;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_8\Migration1797590747RemoveLegacyTotpSecrets;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797590747RemoveLegacyTotpSecrets::class)]
class Migration1797590747RemoveLegacyTotpSecretsTest extends TestCase
{
    private Connection $connection;

    private Migration1797590747RemoveLegacyTotpSecrets $migration;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1797590747RemoveLegacyTotpSecrets();
        $this->connection->executeStatement('ALTER TABLE user_mfa ADD COLUMN totp_secrets BLOB DEFAULT NULL');
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        if (TableHelper::columnExists($this->connection, 'user_mfa', 'totp_secrets')) {
            $this->connection->executeStatement('ALTER TABLE user_mfa DROP COLUMN totp_secrets');
        }
    }

    public function testDestructiveMigrationRemovesOnlyTheLegacyColumnAndIsRepeatable(): void
    {
        static::assertSame(1797590747, $this->migration->getCreationTimestamp());
        $this->migration->update($this->connection);
        static::assertTrue(TableHelper::columnExists($this->connection, 'user_mfa', 'totp_secrets'));

        $this->migration->updateDestructive($this->connection);
        $this->migration->updateDestructive($this->connection);

        static::assertFalse(TableHelper::columnExists($this->connection, 'user_mfa', 'totp_secrets'));
        static::assertTrue(TableHelper::columnExists($this->connection, 'user_mfa', 'last_step'));
    }

    public function testDestructiveMigrationRefusesToDiscardUnmigratedSecrets(): void
    {
        $this->connection->beginTransaction();
        $owner = TestUser::createNewTestUser($this->connection)->getUserId();
        $this->connection->insert('user_mfa', [
            'user_id' => Uuid::fromHexToBytes($owner),
            'totp_secrets' => random_bytes(64),
        ]);

        $this->expectException(MigrationException::class);
        $this->migration->updateDestructive($this->connection);
    }
}
