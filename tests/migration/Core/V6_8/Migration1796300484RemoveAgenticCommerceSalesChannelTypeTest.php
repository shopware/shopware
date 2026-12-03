<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_8;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1773329152AddAgenticAiSalesChannelType;
use Shopware\Core\Migration\V6_8\Migration1796300484RemoveAgenticCommerceSalesChannelType;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(Migration1796300484RemoveAgenticCommerceSalesChannelType::class)]
class Migration1796300484RemoveAgenticCommerceSalesChannelTypeTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private Connection $connection;

    private string $typeId;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->typeId = Uuid::fromHexToBytes(Migration1773329152AddAgenticAiSalesChannelType::SALES_CHANNEL_TYPE_ID);

        $this->connection->executeStatement('DELETE FROM `migration` WHERE `class` LIKE :namespace', ['namespace' => 'Swag\\\\AgenticCommerce\\\\%']);
        $this->connection->executeStatement('DELETE FROM `sales_channel` WHERE `type_id` = :typeId', ['typeId' => $this->typeId]);
        (new Migration1773329152AddAgenticAiSalesChannelType())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796300484, (new Migration1796300484RemoveAgenticCommerceSalesChannelType())->getCreationTimestamp());
    }

    public function testRemovesTheUnusedTypeWithItsTranslations(): void
    {
        $migration = new Migration1796300484RemoveAgenticCommerceSalesChannelType();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertFalse($this->typeExists());
        static::assertFalse($this->connection->fetchOne(
            'SELECT 1 FROM `sales_channel_type_translation` WHERE `sales_channel_type_id` = :typeId',
            ['typeId' => $this->typeId],
        ));
    }

    public function testKeepsTheTypeWhileASalesChannelUsesIt(): void
    {
        $this->connection->update(
            'sales_channel',
            ['type_id' => $this->typeId],
            ['id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)],
        );

        (new Migration1796300484RemoveAgenticCommerceSalesChannelType())->update($this->connection);

        static::assertTrue($this->typeExists());
    }

    public function testKeepsTheTypeOnceTheExtensionRanItsMigrations(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO `migration` (`class`, `creation_timestamp`, `update`) VALUES (:class, :timestamp, NOW(6))',
            ['class' => 'Swag\\AgenticCommerce\\Migration\\Migration1773329152AddAgenticCommerceSalesChannelType', 'timestamp' => 1773329152],
        );

        (new Migration1796300484RemoveAgenticCommerceSalesChannelType())->update($this->connection);

        static::assertTrue($this->typeExists());
    }

    private function typeExists(): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM `sales_channel_type` WHERE `id` = :typeId',
            ['typeId' => $this->typeId],
        ) !== false;
    }
}
