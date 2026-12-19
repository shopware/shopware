<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\UsageData\EntitySync;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransactionCapture\OrderTransactionCaptureStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransactionCaptureRefund\OrderTransactionCaptureRefundStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\System\StateMachine\Loader\InitialStateIdLoader;
use Shopware\Core\System\UsageData\EntitySync\IterateEntitiesQueryBuilder;
use Shopware\Core\System\UsageData\EntitySync\Operation;
use Shopware\Core\System\UsageData\Services\EntityDefinitionService;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('data-services')]
class IterateEntitiesQueryBuilderTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use OrderFixture;

    public function testEveryCollectedEntityThatBelongsToAnOrderLeavesOutTestOrders(): void
    {
        $queryBuilder = static::getContainer()->get(IterateEntitiesQueryBuilder::class);
        $now = new \DateTimeImmutable();
        $lastRun = $now->modify('-1 day');

        $leavingOutTestOrders = [];
        foreach (static::getContainer()->get(EntityDefinitionService::class)->getAllowedEntityDefinitions() as $definition) {
            $entityName = $definition->getEntityName();

            // the iteration logs a failing query and skips the entity, so every query has to run
            $queryBuilder->create($entityName, Operation::CREATE, $now, $lastRun)->executeQuery();
            $queryBuilder->create($entityName, Operation::UPDATE, $now, $lastRun)->executeQuery();

            $query = $queryBuilder->create($entityName, Operation::CREATE, $now, null);
            $query->executeQuery();

            if (str_contains($query->getSQL(), 'is_test')) {
                $leavingOutTestOrders[] = $entityName;
            }
        }

        sort($leavingOutTestOrders);

        static::assertSame([
            'document',
            'order',
            'order_address',
            'order_customer',
            'order_delivery',
            'order_delivery_position',
            'order_line_item',
            'order_line_item_download',
            'order_transaction',
            'order_transaction_capture',
            'order_transaction_capture_refund',
            'order_transaction_capture_refund_position',
            'sales_channel_tracking_order',
        ], $leavingOutTestOrders);
    }

    public function testRowsOfTestOrdersAreLeftOut(): void
    {
        $ids = new IdsCollection();
        $this->createOrder($ids, 'live', isTest: false);
        $this->createOrder($ids, 'test', isTest: true);

        $queryBuilder = new IterateEntitiesQueryBuilder(
            static::getContainer()->get(EntityDefinitionService::class),
            static::getContainer()->get(Connection::class),
            10000,
        );

        $collected = [];
        foreach (['order', 'order_line_item', 'order_delivery_position', 'order_transaction_capture_refund', 'order_transaction_capture_refund_position'] as $entityName) {
            $collected[$entityName] = array_column(
                $queryBuilder->create($entityName, Operation::CREATE, new \DateTimeImmutable(), null)->executeQuery()->fetchAllAssociative(),
                'id'
            );
        }

        foreach (['live' => true, 'test' => false] as $prefix => $isCollected) {
            static::assertSame($isCollected, \in_array($ids->get($prefix . '-order'), $collected['order'], true), $prefix . ' order');
            static::assertSame($isCollected, \in_array($ids->get($prefix . '-line-item'), $collected['order_line_item'], true), $prefix . ' line item');
            static::assertSame($isCollected, \in_array($ids->get($prefix . '-delivery-position'), $collected['order_delivery_position'], true), $prefix . ' delivery position');
            static::assertSame($isCollected, \in_array($ids->get($prefix . '-refund'), $collected['order_transaction_capture_refund'], true), $prefix . ' refund');
            static::assertSame($isCollected, \in_array($ids->get($prefix . '-refund-position'), $collected['order_transaction_capture_refund_position'], true), $prefix . ' refund position');
        }
    }

    private function createOrder(IdsCollection $ids, string $prefix, bool $isTest): void
    {
        $context = Context::createDefaultContext();
        $stateIds = static::getContainer()->get(InitialStateIdLoader::class);
        $amount = new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection());

        $order = $this->getOrderData($ids->get($prefix . '-order'), $context)[0];
        $order['isTest'] = $isTest;
        // the fixture uses a fixed deep link code, which has to be unique per order
        $order['deepLinkCode'] = Random::getAlphanumericString(32);
        $order['lineItems'][0]['id'] = $ids->get($prefix . '-line-item');
        $order['deliveries'][0]['positions'][0] = [
            ...$order['deliveries'][0]['positions'][0],
            'id' => $ids->get($prefix . '-delivery-position'),
            'orderLineItemId' => $ids->get($prefix . '-line-item'),
        ];
        $order['transactions'] = [[
            'paymentMethodId' => $order['paymentMethodId'],
            'amount' => $amount,
            'stateId' => $stateIds->get(OrderTransactionStates::STATE_MACHINE),
            'captures' => [[
                'stateId' => $stateIds->get(OrderTransactionCaptureStates::STATE_MACHINE),
                'amount' => $amount,
                'refunds' => [[
                    'id' => $ids->get($prefix . '-refund'),
                    'stateId' => $stateIds->get(OrderTransactionCaptureRefundStates::STATE_MACHINE),
                    'amount' => $amount,
                    'positions' => [[
                        'id' => $ids->get($prefix . '-refund-position'),
                        'orderLineItemId' => $ids->get($prefix . '-line-item'),
                        'amount' => $amount,
                        'quantity' => 1,
                    ]],
                ]],
            ]],
        ]];

        static::getContainer()->get('order.repository')->create([$order], $context);
    }
}
