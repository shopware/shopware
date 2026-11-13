<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1794399513InvalidatePlaintextRecoveryTokens;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1794399513InvalidatePlaintextRecoveryTokens::class)]
class Migration1794399513InvalidatePlaintextRecoveryTokensTest extends TestCase
{
    use KernelTestBehaviour;
    use MigrationTestTrait;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1794399513, (new Migration1794399513InvalidatePlaintextRecoveryTokens())->getCreationTimestamp());
    }

    public function testDeletesAllRecoveryRowsOfUsersAndCustomers(): void
    {
        $this->createUserRecovery();
        $this->createCustomerRecovery();
        static::assertSame(1, $this->countRows('user_recovery'));
        static::assertSame(1, $this->countRows('customer_recovery'));

        $migration = new Migration1794399513InvalidatePlaintextRecoveryTokens();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(0, $this->countRows('user_recovery'));
        static::assertSame(0, $this->countRows('customer_recovery'));
    }

    private function createUserRecovery(): void
    {
        $userId = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM `user` LIMIT 1');
        static::assertIsString($userId);

        static::getContainer()->get('user_recovery.repository')->create([[
            'userId' => $userId,
            'hash' => Random::getAlphanumericString(32),
        ]], Context::createDefaultContext());
    }

    private function createCustomerRecovery(): void
    {
        $countryId = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM `country` LIMIT 1');
        static::assertIsString($countryId);

        $customerId = Uuid::randomHex();
        $addressId = Uuid::randomHex();

        static::getContainer()->get('customer.repository')->create([[
            'id' => $customerId,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'groupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
            'defaultShippingAddress' => [
                'id' => $addressId,
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Musterstraße 1',
                'city' => 'Schöppingen',
                'zipcode' => '12345',
                'countryId' => $countryId,
            ],
            'defaultBillingAddressId' => $addressId,
            'email' => Uuid::randomHex() . '@example.com',
            'password' => 'shopware1234',
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'customerNumber' => '12345',
        ]], Context::createDefaultContext());

        static::getContainer()->get('customer_recovery.repository')->create([[
            'customerId' => $customerId,
            'hash' => Random::getAlphanumericString(32),
        ]], Context::createDefaultContext());
    }

    private function countRows(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '`');
    }
}
