<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_6;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_6\Migration1797591075CreateUserMfa;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797591075CreateUserMfa::class)]
class Migration1797591075CreateUserMfaTest extends TestCase
{
    public function testMigrationIsRepeatable(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $migration = new Migration1797591075CreateUserMfa();
        static::assertSame(1797591075, $migration->getCreationTimestamp());

        $connection->executeStatement('DROP TABLE IF EXISTS user_mfa');
        $migration->update($connection);
        $migration->update($connection);

        static::assertSame(
            ['user_id', 'active', 'last_step', 'reset_hash', 'reset_until', 'setup_hash', 'setup_until', 'totp_secrets'],
            $connection->fetchFirstColumn('SHOW COLUMNS FROM user_mfa')
        );
    }
}
