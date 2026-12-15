<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1796806423RequireShippingMethodTaxType;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1796806423RequireShippingMethodTaxType::class)]
class Migration1796806423RequireShippingMethodTaxTypeTest extends TestCase
{
    private Connection $connection;

    /**
     * @var array<string, string|null>
     */
    private array $methods;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->methods = [
            Uuid::randomHex() => null,
            Uuid::randomHex() => 'highest',
        ];

        $deliveryTimeId = $this->connection->fetchOne('SELECT `id` FROM `delivery_time` LIMIT 1');
        static::assertIsString($deliveryTimeId);

        $this->connection->executeStatement('ALTER TABLE `shipping_method` MODIFY COLUMN `tax_type` VARCHAR(50) NULL DEFAULT \'auto\'');

        foreach ($this->methods as $id => $taxType) {
            $this->connection->insert('shipping_method', [
                'id' => Uuid::fromHexToBytes($id),
                'technical_name' => $id,
                'delivery_time_id' => $deliveryTimeId,
                'tax_type' => $taxType,
                'created_at' => '2026-01-01 00:00:00.000',
            ]);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys($this->methods) as $id) {
            $this->connection->delete('shipping_method', ['id' => Uuid::fromHexToBytes($id)]);
        }

        (new Migration1796806423RequireShippingMethodTaxType())->update($this->connection);
    }

    public function testBackfillsNullTaxTypesAndPreservesExistingValues(): void
    {
        $migration = new Migration1796806423RequireShippingMethodTaxType();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $column = TableHelper::getColumnOfTable($this->connection, 'shipping_method', 'tax_type');
        static::assertTrue($column->isNotNull);
        static::assertSame('auto', $column->defaultValue);

        $taxTypes = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(`id`)), `tax_type` FROM `shipping_method` WHERE `id` IN (:ids)',
            ['ids' => array_map(Uuid::fromHexToBytes(...), array_keys($this->methods))],
            ['ids' => ArrayParameterType::BINARY],
        );

        foreach ($this->methods as $id => $taxType) {
            static::assertSame($taxType ?? 'auto', $taxTypes[$id] ?? null);
        }
    }
}
