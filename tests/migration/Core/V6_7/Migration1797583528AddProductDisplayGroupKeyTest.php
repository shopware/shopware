<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797583528AddProductDisplayGroupKey;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1797583528AddProductDisplayGroupKey::class)]
class Migration1797583528AddProductDisplayGroupKeyTest extends TestCase
{
    private Connection $connection;

    private string $id;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->id = Uuid::randomBytes();
        if (TableHelper::columnExists($this->connection, 'product', 'display_group_key')) {
            $this->connection->executeStatement('ALTER TABLE product DROP COLUMN display_group_key');
        }

        $this->connection->insert('product', [
            'id' => $this->id,
            'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'product_number' => Uuid::fromBytesToHex($this->id),
            'stock' => 1,
            'display_group' => 'legacy',
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->delete('product', ['id' => $this->id]);
        (new Migration1797583528AddProductDisplayGroupKey())->update($this->connection);
    }

    public function testExistingProductsGetAVirtualKeyWithoutAnIndex(): void
    {
        $migration = new Migration1797583528AddProductDisplayGroupKey();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $column = $this->connection->fetchAssociative('SHOW COLUMNS FROM product WHERE Field = \'display_group_key\'');
        static::assertIsArray($column);
        static::assertSame('binary(32)', $column['Type']);
        static::assertStringContainsString('VIRTUAL', $column['Extra']);
        static::assertSame('', $column['Key']);
        static::assertSame(hash('sha256', 'legacy', true), $this->connection->fetchOne('SELECT display_group_key FROM product WHERE id = ?', [$this->id]));
    }
}
