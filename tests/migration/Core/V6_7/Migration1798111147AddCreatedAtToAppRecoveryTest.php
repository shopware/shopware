<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1798111147AddCreatedAtToAppRecovery;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1798111147AddCreatedAtToAppRecovery::class)]
class Migration1798111147AddCreatedAtToAppRecoveryTest extends TestCase
{
    use KernelTestBehaviour;

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798111147, (new Migration1798111147AddCreatedAtToAppRecovery())->getCreationTimestamp());
    }

    public function testMigration(): void
    {
        $connection = static::getContainer()->get(Connection::class);

        $connection->executeStatement('ALTER TABLE `app_recovery` DROP COLUMN `created_at`');

        $migration = new Migration1798111147AddCreatedAtToAppRecovery();
        $migration->update($connection);
        $migration->update($connection);

        static::assertTrue(TableHelper::columnExists($connection, 'app_recovery', 'created_at'));
    }
}
