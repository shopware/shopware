<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1797488760CreateMfaPolicy;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797488760CreateMfaPolicy::class)]
class Migration1797488760CreateMfaPolicyTest extends TestCase
{
    public function testMigrationIsRepeatable(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $migration = new Migration1797488760CreateMfaPolicy();
        static::assertSame(1797488760, $migration->getCreationTimestamp());

        $connection->executeStatement('DROP TABLE IF EXISTS mfa_policy');
        $connection->executeStatement('DROP TABLE IF EXISTS mfa_proof');
        $migration->update($connection);
        $migration->update($connection);

        static::assertContains('max_age_minutes', $connection->fetchFirstColumn('SHOW COLUMNS FROM mfa_policy'));
        static::assertContains('verified_at', $connection->fetchFirstColumn('SHOW COLUMNS FROM mfa_proof'));
    }
}
