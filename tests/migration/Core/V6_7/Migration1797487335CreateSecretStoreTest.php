<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1797487335CreateSecretStore;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797487335CreateSecretStore::class)]
class Migration1797487335CreateSecretStoreTest extends TestCase
{
    public function testMigrationIsRepeatable(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $migration = new Migration1797487335CreateSecretStore();
        static::assertSame(1797487335, $migration->getCreationTimestamp());

        $connection->executeStatement('DROP TABLE IF EXISTS secret_store');
        $migration->update($connection);
        $migration->update($connection);

        static::assertContains('ciphertext', $connection->fetchFirstColumn('SHOW COLUMNS FROM secret_store'));
    }
}
