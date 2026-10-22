<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Migration\V6_7\Migration1792683630AddNotificationLifetimeConfig;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1792683630AddNotificationLifetimeConfig::class)]
class Migration1792683630AddNotificationLifetimeConfigTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->delete('system_config', ['configuration_key' => 'core.notification.entryLifetimeSeconds']);
    }

    protected function tearDown(): void
    {
        $this->connection->delete('system_config', ['configuration_key' => 'core.notification.entryLifetimeSeconds']);
        (new Migration1792683630AddNotificationLifetimeConfig())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1792683630, (new Migration1792683630AddNotificationLifetimeConfig())->getCreationTimestamp());
    }

    public function testUpdateAddsThirtyDaysAsDefault(): void
    {
        $migration = new Migration1792683630AddNotificationLifetimeConfig();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame([['_value' => 2592000]], $this->fetchValues());
    }

    public function testUpdateKeepsAnExistingValue(): void
    {
        $migration = new Migration1792683630AddNotificationLifetimeConfig();
        $migration->update($this->connection);

        $this->connection->update(
            'system_config',
            ['configuration_value' => '{"_value":-1}'],
            ['configuration_key' => 'core.notification.entryLifetimeSeconds']
        );

        $migration->update($this->connection);

        static::assertSame([['_value' => -1]], $this->fetchValues());
    }

    /**
     * @return list<mixed>
     */
    private function fetchValues(): array
    {
        $values = $this->connection->fetchFirstColumn(
            'SELECT `configuration_value` FROM `system_config` WHERE `configuration_key` = ?',
            ['core.notification.entryLifetimeSeconds']
        );

        return array_map(static fn (mixed $value): mixed => json_decode((string) $value, true), $values);
    }
}
