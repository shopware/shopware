<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\TestOrder;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\CountryAddToSalesChannelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\Test\Integration\Builder\Customer\CustomerBuilder;
use Shopware\Core\Test\Integration\Traits\Promotion\PromotionIntegrationTestBehaviour;
use Shopware\Core\Test\Integration\Traits\Promotion\PromotionTestFixtureBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * Compares the whole database, so that a new counter can't silently include test orders.
 *
 * @internal
 */
#[Package('checkout')]
class TestOrderLeavesNoTraceTest extends TestCase
{
    use BasicTestDataBehaviour;
    use CountryAddToSalesChannelTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use PromotionIntegrationTestBehaviour;
    use PromotionTestFixtureBehaviour;

    /**
     * The tables that get new rows and the columns that change with every order.
     */
    private const ALLOWED_CHANGES = [
        'customer.last_payment_method_id',
        'increment',
        'increment.count',
        'mail_template_type.template_data',
        'messenger_messages',
        'number_range_state',
        'number_range_state.last_value',
        'order',
        'order_address',
        'order_customer',
        'order_delivery',
        'order_delivery_position',
        'order_line_item',
        'order_transaction',
        'sales_channel_api_context',
        'state_machine_history',
    ];

    public function testATestOrderChangesNothingButItself(): void
    {
        $ids = new IdsCollection();
        $this->addCountriesToSalesChannel();
        static::getContainer()->get('customer.repository')->create([(new CustomerBuilder($ids, 'customer'))->build()], Context::createDefaultContext());
        $context = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [SalesChannelContextService::CUSTOMER_ID => $ids->get('customer')]
        );
        $context->addState(CheckoutTestMode::STATE);

        $this->createTestFixtureProduct($ids->get('product'), grossPrice: 119, taxRate: 19, container: static::getContainer(), context: $context);
        $this->createTestFixtureAbsolutePromotion($ids->get('shared-code'), code: 'SHARED', value: 10, container: static::getContainer());
        $this->createTestFixtureAbsolutePromotion($ids->get('individual-code'), code: 'unused', value: 10, container: static::getContainer());
        static::getContainer()->get('promotion.repository')->update([[
            'id' => $ids->get('individual-code'),
            'useIndividualCodes' => true,
            'individualCodes' => [['code' => 'INDIVIDUAL']],
        ]], Context::createDefaultContext());

        $indexers = static::getContainer()->get(EntityIndexerRegistry::class);
        $indexers->index(false);
        $before = $this->snapshot();

        $cartService = static::getContainer()->get(CartService::class);
        $cart = $cartService->getCart($context->getToken(), $context);
        $cart = $this->addProduct($ids->get('product'), 1, $cart, $cartService, $context);
        $cart = $this->addPromotionCode('SHARED', $cart, $cartService, $context);
        $cart = $this->addPromotionCode('INDIVIDUAL', $cart, $cartService, $context);
        static::assertCount(3, $cart->getLineItems(), 'The order needs the product and both promotions.');

        $orderId = $cartService->order($cart, $context, new RequestDataBag());
        $this->assertOnlyTheOrderChanged($before, 'place');

        $order = static::getContainer()->get('order.repository')->search(new Criteria([$orderId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(OrderEntity::class, $order);

        foreach ([
            ['order', $orderId, 'process'],
            ['order_transaction', (string) $order->getPrimaryOrderTransactionId(), 'paid'],
            ['order_delivery', (string) $order->getPrimaryOrderDeliveryId(), 'ship'],
            ['order', $orderId, 'complete'],
            ['order', $orderId, 'reopen'],
            ['order', $orderId, 'cancel'],
            ['order', $orderId, 'reopen'],
        ] as [$entity, $id, $action]) {
            static::getContainer()->get(StateMachineRegistry::class)
                ->transition(new Transition($entity, $id, $action, 'stateId'), Context::createDefaultContext());
            $this->assertOnlyTheOrderChanged($before, $action);

            $indexers->index(false);
            $this->assertOnlyTheOrderChanged($before, $action . ' and index');
        }

        static::getContainer()->get('order.repository')->delete([['id' => $orderId]], Context::createDefaultContext());
        $this->assertOnlyTheOrderChanged($before, 'delete');
    }

    /**
     * @param array<string, array<string, mixed>> $before
     */
    private function assertOnlyTheOrderChanged(array $before, string $step): void
    {
        $after = $this->snapshot();

        $changes = [];
        foreach (array_keys($before + $after) as $key) {
            $table = strstr($key, '|', true);

            if (!isset($before[$key], $after[$key])) {
                $changes[] = $table;

                continue;
            }

            foreach (array_keys(array_diff_assoc($after[$key], $before[$key])) as $column) {
                $changes[] = $table . '.' . $column;
            }
        }

        static::assertSame(
            [],
            array_values(array_diff(array_unique($changes), self::ALLOWED_CHANGES)),
            \sprintf('A test order changed this after "%s". Leave test orders out of it, or allow it if it counts no orders.', $step)
        );
    }

    /**
     * @return array<string, array<string, mixed>> all rows of the database by table and primary key
     */
    private function snapshot(): array
    {
        $connection = static::getContainer()->get(Connection::class);

        /** @var array<string, string> $primaryKeys */
        $primaryKeys = $connection->fetchAllKeyValue(
            'SELECT TABLE_NAME, GROUP_CONCAT(COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_KEY = "PRI" GROUP BY TABLE_NAME'
        );

        $snapshot = [];
        foreach ($primaryKeys as $table => $columns) {
            $columns = array_flip(explode(',', $columns));

            foreach ($connection->fetchAllAssociative(\sprintf('SELECT * FROM `%s`', $table)) as $row) {
                $key = $table . '|' . implode('|', array_intersect_key($row, $columns));
                unset($row['updated_at']);
                $snapshot[$key] = $row;
            }
        }

        return $snapshot;
    }
}
