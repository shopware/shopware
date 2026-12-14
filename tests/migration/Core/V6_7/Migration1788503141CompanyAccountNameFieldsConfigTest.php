<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CompanyAccountNameFields;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1788503141CompanyAccountNameFieldsConfig;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1788503141CompanyAccountNameFieldsConfig::class)]
class Migration1788503141CompanyAccountNameFieldsConfigTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        $this->connection->delete('system_config', ['configuration_key' => CompanyAccountNameFields::CONFIG_REQUIRED]);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1788503141, (new Migration1788503141CompanyAccountNameFieldsConfig())->getCreationTimestamp());
    }

    public function testMigrationWritesTheDefaultOnce(): void
    {
        $migration = new Migration1788503141CompanyAccountNameFieldsConfig();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $values = $this->values();
        static::assertCount(1, $values);
        static::assertSame(['_value' => true], reset($values));
    }

    public function testMigrationKeepsAnExistingChoice(): void
    {
        $migration = new Migration1788503141CompanyAccountNameFieldsConfig();
        $migration->update($this->connection);

        $id = array_key_first($this->values());
        static::assertIsString($id);

        $this->connection->update(
            'system_config',
            ['configuration_value' => '{"_value": false}'],
            ['id' => Uuid::fromHexToBytes($id)]
        );

        $migration->update($this->connection);

        $values = $this->values();
        static::assertCount(1, $values);
        static::assertSame(['_value' => false], reset($values));
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        return array_map(
            static fn (string $json): mixed => json_decode($json, true, 512, \JSON_THROW_ON_ERROR),
            $this->connection->fetchAllKeyValue(
                'SELECT LOWER(HEX(`id`)), `configuration_value` FROM `system_config` WHERE `configuration_key` = ?',
                [CompanyAccountNameFields::CONFIG_REQUIRED],
            )
        );
    }
}
