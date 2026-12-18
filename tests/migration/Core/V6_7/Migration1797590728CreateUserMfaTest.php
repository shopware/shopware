<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1797590728CreateUserMfa;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797590728CreateUserMfa::class)]
class Migration1797590728CreateUserMfaTest extends TestCase
{
    public function testMigrationIsRepeatable(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $migration = new Migration1797590728CreateUserMfa();
        static::assertSame(1797590728, $migration->getCreationTimestamp());

        $connection->executeStatement('DROP TABLE IF EXISTS user_mfa');
        $migration->update($connection);
        $migration->update($connection);

        static::assertSame(
            ['user_id', 'active', 'last_step', 'reset_hash', 'reset_until', 'setup_hash', 'setup_until'],
            $connection->fetchFirstColumn('SHOW COLUMNS FROM user_mfa')
        );
    }
}
