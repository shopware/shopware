<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_6;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_6\Migration1720094363AddStateForeignKeyToOrder;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Loader\InitialStateIdLoader;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1720094363AddStateForeignKeyToOrder::class)]
class Migration1720094363AddStateForeignKeyToOrderTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1720094363, (new Migration1720094363AddStateForeignKeyToOrder())->getCreationTimestamp());
    }

    public function testMigrate(): void
    {
        try {
            $this->rollback();

            $initialState = static::getContainer()->get(InitialStateIdLoader::class)->get('order.state');
            $otherState = static::getContainer()->get(StateMachineRegistry::class)
                ->getStateMachine(OrderStates::STATE_MACHINE, Context::createDefaultContext())
                ->getStates()?->filter(static function (StateMachineStateEntity $state) use ($initialState): bool {
                    return $state->getId() !== $initialState;
                })->first()?->getId() ?? Uuid::randomHex();
            $invalidState = Uuid::randomHex();

            $this->createOrder($initialState);
            $this->createOrder($otherState);
            $this->createOrder($invalidState);
            static::assertSame([
                strtoupper($initialState) => '1',
                strtoupper($otherState) => '1',
                strtoupper($invalidState) => '1',
            ], $this->getStateCount());

            $this->migrate();
            $this->migrate();

            static::assertTrue($this->hasForeignKey());

            static::assertSame([
                strtoupper($initialState) => '2',
                strtoupper($otherState) => '1',
            ], $this->getStateCount());
        } finally {
            $this->connection->executeStatement('DELETE FROM `order` WHERE 1');
        }
    }

    private function migrate(): void
    {
        (new Migration1720094363AddStateForeignKeyToOrder())->update($this->connection);
    }

    private function rollback(): void
    {
        if ($this->hasForeignKey()) {
            $this->connection->executeStatement('ALTER TABLE `order` DROP FOREIGN KEY `fk.order.state_id`');
        }
    }

    private function createOrder(string $orderStateId): string
    {
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO `order` SET
                id = :orderId,
                version_id = :defaultVersion,
                state_id = :orderState,
                order_number = '100000001',
                currency_id = :defaultCurrency,
                language_id = :defaultLanguage,
                sales_channel_id = :defaultSalesChannel,
                billing_address_id = :billingAddressId,
                billing_address_version_id = :defaultVersion,
                price = '{}',
                order_date_time = NOW(),
                shipping_costs = '{}',
                created_at = NOW();
    SQL, [
            'orderId' => Uuid::randomBytes(),
            'defaultVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'defaultCurrency' => Uuid::fromHexToBytes(Defaults::CURRENCY),
            'defaultLanguage' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
            'defaultSalesChannel' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL),
            'billingAddressId' => Uuid::randomBytes(),
            'orderState' => Uuid::fromHexToBytes($orderStateId),
        ]);

        return $orderStateId;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function getStateCount(): array
    {
        return $this->connection->fetchAllKeyValue(<<<'SQL'
            SELECT HEX(state_id), COUNT(*) as count FROM `order` GROUP BY state_id;
        SQL);
    }

    private function hasForeignKey(): bool
    {
        $foreignKey = TableHelper::getForeignKeyOfTable($this->connection, 'order', 'fk.order.state_id');

        return $foreignKey->referencedTableName === 'state_machine_state'
            && $foreignKey->referencingColumnNames[0] === 'state_id'
            && $foreignKey->referencedColumnNames[0] === 'id';
    }
}
