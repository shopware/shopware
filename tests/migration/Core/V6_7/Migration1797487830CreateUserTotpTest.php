<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1797487830CreateUserTotp;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797487830CreateUserTotp::class)]
class Migration1797487830CreateUserTotpTest extends TestCase
{
    public function testMigrationIsRepeatable(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $migration = new Migration1797487830CreateUserTotp();
        static::assertSame(1797487830, $migration->getCreationTimestamp());

        $connection->executeStatement('DROP TABLE IF EXISTS user_totp');
        $migration->update($connection);
        $migration->update($connection);

        static::assertContains('legacy_secret', $connection->fetchFirstColumn('SHOW COLUMNS FROM user_totp'));
    }
}
