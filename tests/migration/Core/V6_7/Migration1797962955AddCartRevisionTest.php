<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1797962955AddCartRevision;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1797962955AddCartRevision::class)]
class Migration1797962955AddCartRevisionTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        if (TableHelper::columnExists($this->connection, 'cart', 'revision')) {
            $this->connection->executeStatement('ALTER TABLE `cart` DROP COLUMN `revision`');
        }
    }

    protected function tearDown(): void
    {
        (new Migration1797962955AddCartRevision())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797962955, (new Migration1797962955AddCartRevision())->getCreationTimestamp());
    }

    public function testAddsRevisionColumnAndIsIdempotent(): void
    {
        static::assertFalse(TableHelper::columnExists($this->connection, 'cart', 'revision'));

        $migration = new Migration1797962955AddCartRevision();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertTrue(TableHelper::columnExists($this->connection, 'cart', 'revision'));
    }
}
