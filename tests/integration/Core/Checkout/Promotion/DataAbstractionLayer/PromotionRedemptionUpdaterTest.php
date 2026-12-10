<?php

declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Promotion\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemDefinition;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionIndividualCode\PromotionIndividualCodeCollection;
use Shopware\Core\Checkout\Promotion\DataAbstractionLayer\PromotionRedemptionUpdater;
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Checkout\Promotion\PromotionEntity;
use Shopware\Core\Checkout\Promotion\Subscriber\PromotionIndividualCodeRedeemer;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Integration\Traits\CustomerTestTrait;
use Shopware\Core\Test\Integration\Traits\Promotion\PromotionTestFixtureBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('checkout')]
class PromotionRedemptionUpdaterTest extends TestCase
{
    use CustomerTestTrait;
    use IntegrationTestBehaviour;
    use PromotionTestFixtureBehaviour;

    private IdsCollection $ids;

    private Connection $connection;

    private SalesChannelContext $salesChannelContext;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->salesChannelContext = $this->createSalesChannelContext();
    }

    public function testPromotionRedemptionUpdaterUpdateViaIndexer(): void
    {
        Feature::skipTestIfActive('PROMOTION_REDEMPTION_OPTIMIZATION', $this);

        $this->createPromotionsAndOrder();

        $updater = static::getContainer()->get(PromotionRedemptionUpdater::class);
        $updater->update(
            [
                $this->ids->get('voucherA'),
                $this->ids->get('voucherB'),
                $this->ids->get('voucherD'),
                Uuid::randomHex(), // Test an invalid promotionId
            ],
            Context::createDefaultContext()
        );

        $this->assertUpdatedCounts();
    }

    public function testPromotionRedemptionUpdaterUpdateViaEntityWrittenEvent(): void
    {
        Feature::skipTestIfActive('PROMOTION_REDEMPTION_OPTIMIZATION', $this);

        $this->createPromotionsAndOrder();

        $criteria = new Criteria([$this->ids->get('order')]);
        $criteria->addAssociation('lineItems');

        /** @var OrderEntity|null $order */
        $order = static::getContainer()
            ->get('order.repository')
            ->search($criteria, $this->salesChannelContext->getContext())->getEntities()
            ->first();

        static::assertNotNull($order);

        $dispatcher = static::getContainer()->get('event_dispatcher');

        $dispatcher->dispatch(new EntityWrittenEvent(CustomerDefinition::ENTITY_NAME, [new EntityWriteResult($this->ids->get('customer'), [], CustomerDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE)], $this->salesChannelContext->getContext()));
        $this->assertNonUpdatedCounts();

        $dispatcher->dispatch(new EntityWrittenEvent(OrderDefinition::ENTITY_NAME, [new EntityWriteResult($order->getId(), [], OrderDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE)], $this->salesChannelContext->getContext()));
        $this->assertUpdatedCounts();
    }

    #[DataProvider('individualCodeDataProvider')]
    public function testIndividualCodeGotCustomerAssignment(string $orderCode): void
    {
        $this->createPromotionsAndOrder($orderCode);

        $voucherD = $this->ids->get('voucherD');

        $connection = static::getContainer()->get(Connection::class);

        $criteria = new Criteria([$this->ids->create('order')]);
        $criteria->addAssociation('lineItems');

        /** @var OrderEntity|null $order */
        $order = static::getContainer()
            ->get('order.repository')
            ->search($criteria, Context::createDefaultContext())->getEntities()
            ->first();

        static::assertNotNull($order);

        $lineItems = $order->getLineItems();

        static::assertNotNull($lineItems);

        $lineItem1 = $lineItems->getAt(0);
        $lineItem2 = $lineItems->getAt(1);
        $lineItem3 = $lineItems->getAt(2);
        $lineItem4 = $lineItems->getAt(3);

        static::assertNotNull($lineItem1);
        static::assertNotNull($lineItem2);
        static::assertNotNull($lineItem3);
        static::assertNotNull($lineItem4);

        $event = new EntityWrittenEvent('order_line_item', [
            new EntityWriteResult($lineItem1->getId(), $lineItem1->jsonSerialize(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
            new EntityWriteResult($lineItem2->getId(), $lineItem2->jsonSerialize(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
            new EntityWriteResult($lineItem3->getId(), $lineItem3->jsonSerialize(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
            new EntityWriteResult($lineItem4->getId(), $lineItem4->jsonSerialize(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
        ], $this->salesChannelContext->getContext());

        $updater = static::getContainer()->get(PromotionIndividualCodeRedeemer::class);
        $updater->onOrderLineItemWritten($event);

        $promotionIndividualCode = $connection->fetchAllAssociative(
            'SELECT `id`, `payload` FROM `promotion_individual_code` WHERE `promotion_id` = :id',
            ['id' => Uuid::fromHexToBytes($voucherD)]
        );

        $customer = $connection->fetchAllAssociative(
            'SELECT `id`, `first_name`, `last_name` FROM customer WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($this->ids->get('customer'))]
        );

        $promotionIndividualCodePayload = $this->createIndividualCodePayload($order->getId(), $customer[0]);

        $expected_json = json_encode($promotionIndividualCodePayload, \JSON_THROW_ON_ERROR);
        static::assertIsString($expected_json);
        static::assertIsString($promotionIndividualCode[0]['payload']);

        static::assertCount(1, $promotionIndividualCode);
        static::assertJsonStringEqualsJsonString(
            $expected_json,
            $promotionIndividualCode[0]['payload']
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function individualCodeDataProvider(): iterable
    {
        yield 'stored casing' => ['test-FABPB-test'];
        yield 'different casing' => ['TEST-fabpb-TEST'];
    }

    public function testRemoveItemMultipleOrders(): void
    {
        Feature::skipTestIfActive('PROMOTION_REDEMPTION_OPTIMIZATION', $this);

        $this->createPromotionsAndOrder();
        $firstCustomer = $this->ids->get('customer');

        $this->ids->set('customer', $this->createCustomer('second@example.com'));

        $secondCustomer = $this->ids->get('customer');
        $secondOrderLineItemId = $this->createOrderWithPromotion($secondCustomer, $this->ids->get('voucherA'));

        $promotionRepository = static::getContainer()->get('promotion.repository');

        $promotionA = $promotionRepository->search(new Criteria([$this->ids->get('voucherA')]), Context::createDefaultContext())->getEntities()->first();

        static::assertInstanceOf(PromotionEntity::class, $promotionA);
        $customerCounts = Feature::silent('v6.8.0.0', static fn (): ?array => $promotionA->getOrdersPerCustomerCount());
        static::assertIsArray($customerCounts);
        static::assertArrayHasKey($firstCustomer, $customerCounts);
        static::assertArrayHasKey($secondCustomer, $customerCounts);
        static::assertSame(2, $promotionA->getOrderCount());
        static::assertSame(1, $customerCounts[$firstCustomer]);
        static::assertSame(1, $customerCounts[$secondCustomer]);

        static::getContainer()
            ->get('order_line_item.repository')
            ->delete([['id' => $this->ids->get('voucherA')]], Context::createDefaultContext());

        $promotionALater = $promotionRepository->search(new Criteria([$this->ids->get('voucherA')]), Context::createDefaultContext())->getEntities()->first();

        static::assertInstanceOf(PromotionEntity::class, $promotionALater);
        $customerCounts = Feature::silent('v6.8.0.0', static fn (): ?array => $promotionALater->getOrdersPerCustomerCount());
        static::assertIsArray($customerCounts);
        static::assertArrayNotHasKey($firstCustomer, $customerCounts);
        static::assertArrayHasKey($secondCustomer, $customerCounts);
        static::assertSame(1, $customerCounts[$secondCustomer]);
        static::assertSame(1, $promotionALater->getOrderCount());

        static::getContainer()
            ->get('order_line_item.repository')
            ->delete([['id' => $secondOrderLineItemId]], Context::createDefaultContext());

        $promotionAEvenLater = $promotionRepository->search(new Criteria([$this->ids->get('voucherA')]), Context::createDefaultContext())->getEntities()->first();

        static::assertInstanceOf(PromotionEntity::class, $promotionAEvenLater);
        static::assertSame(0, $promotionAEvenLater->getOrderCount());
        static::assertNull(Feature::silent('v6.8.0.0', static fn (): ?array => $promotionAEvenLater->getOrdersPerCustomerCount()));
    }

    public function testLineItemOfAnotherTypeCountsTowardsRedemptions(): void
    {
        $this->createPromotionsAndOrder();

        /** @var EntityRepository<PromotionCollection> $promotionRepository */
        $promotionRepository = static::getContainer()->get('promotion.repository');
        $promotionId = $this->ids->create('customLineItemPromotion');
        $this->createPromotion($promotionId, $promotionId, $promotionRepository, $this->salesChannelContext);

        $lineItemId = Uuid::randomHex();
        static::getContainer()->get('order_line_item.repository')->create([[
            'id' => $lineItemId,
            'orderId' => $this->ids->get('order'),
            'orderVersionId' => Defaults::LIVE_VERSION,
            'identifier' => $lineItemId,
            'type' => 'custom',
            'quantity' => 1,
            'position' => 1,
            'label' => 'label',
            'promotionId' => $promotionId,
            'price' => new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()),
        ]], Context::createDefaultContext());

        static::assertSame(1, $this->fetchPromotion($promotionId)->getOrderCount());

        static::getContainer()
            ->get('order_line_item.repository')
            ->delete([['id' => $lineItemId]], Context::createDefaultContext());

        static::assertSame(0, $this->fetchPromotion($promotionId)->getOrderCount());
    }

    public function testPlacingAnOrderOnlyUpdatesTheEntryOfItsCustomer(): void
    {
        Feature::skipTestIfActive('PROMOTION_REDEMPTION_OPTIMIZATION', $this);

        $this->createPromotionsAndOrder();
        $firstCustomer = $this->ids->get('customer');

        // not backed by any order, so only a recount of every customer would drop it
        $otherCustomer = Uuid::randomHex();
        $this->connection->executeStatement(
            'UPDATE promotion SET orders_per_customer_count = JSON_SET(orders_per_customer_count, :path, 5) WHERE id = :id',
            ['path' => '$."' . $otherCustomer . '"', 'id' => Uuid::fromHexToBytes($this->ids->get('voucherA'))]
        );

        $secondCustomer = $this->createCustomer('second@example.com');
        $this->createOrderWithPromotion($secondCustomer, $this->ids->get('voucherA'));

        $promotion = $this->fetchPromotion($this->ids->get('voucherA'));
        static::assertSame(2, $promotion->getOrderCount());

        $customerCounts = Feature::silent('v6.8.0.0', static fn (): ?array => $promotion->getOrdersPerCustomerCount());
        static::assertIsArray($customerCounts);
        static::assertCount(3, $customerCounts);
        static::assertSame(1, $customerCounts[$firstCustomer]);
        static::assertSame(1, $customerCounts[$secondCustomer]);
        static::assertSame(5, $customerCounts[$otherCustomer]);
    }

    public function testOrdersOfDeletedCustomersCountTowardsTheRedemptions(): void
    {
        $this->createPromotionsAndOrder();

        // what deleting the customer leaves behind
        $this->connection->executeStatement(
            'UPDATE order_customer SET customer_id = NULL WHERE order_id = :orderId',
            ['orderId' => Uuid::fromHexToBytes($this->ids->get('order'))]
        );

        $this->createOrderWithPromotion($this->createCustomer('second@example.com'), $this->ids->get('voucherA'));

        static::assertSame(2, $this->fetchPromotion($this->ids->get('voucherA'))->getOrderCount());

        static::getContainer()->get(PromotionRedemptionUpdater::class)
            ->update([$this->ids->get('voucherA')], Context::createDefaultContext());

        static::assertSame(2, $this->fetchPromotion($this->ids->get('voucherA'))->getOrderCount());
    }

    public function testTestOrdersDoNotCountTowardsTheRedemptions(): void
    {
        $this->createPromotionsAndOrder();
        $liveCustomer = $this->ids->get('customer');
        $voucherA = $this->ids->get('voucherA');

        $testCustomer = $this->createCustomer('test-order@example.com');
        $testOrderLineItemId = $this->createOrderWithPromotion($testCustomer, $voucherA, isTest: true);

        $this->assertRedemptions($voucherA, orderCount: 1, customerCounts: [$liveCustomer => 1]);

        // what the promotion indexer recounts
        static::getContainer()->get(PromotionRedemptionUpdater::class)->update([$voucherA], Context::createDefaultContext());

        $this->assertRedemptions($voucherA, orderCount: 1, customerCounts: [$liveCustomer => 1]);

        static::getContainer()
            ->get('order_line_item.repository')
            ->delete([['id' => $testOrderLineItemId]], Context::createDefaultContext());

        $this->assertRedemptions($voucherA, orderCount: 1, customerCounts: [$liveCustomer => 1]);
    }

    public function testAPromotionRedeemedOnlyByTestOrdersHasNoRedemptions(): void
    {
        /** @var EntityRepository<PromotionCollection> $promotionRepository */
        $promotionRepository = static::getContainer()->get('promotion.repository');

        $promotionId = $this->ids->create('test-order-promotion');
        $this->createPromotion($promotionId, $promotionId, $promotionRepository, $this->salesChannelContext);

        $this->createOrderWithPromotion($this->createCustomer('first-test-order@example.com'), $promotionId, isTest: true);
        $this->createOrderWithPromotion($this->createCustomer('second-test-order@example.com'), $promotionId, isTest: true);

        static::assertSame(0, $this->fetchPromotion($promotionId)->getOrderCount());

        // what the promotion indexer recounts
        static::getContainer()->get(PromotionRedemptionUpdater::class)->update([$promotionId], Context::createDefaultContext());

        static::assertSame(0, $this->fetchPromotion($promotionId)->getOrderCount());
    }

    /**
     * @param array<string, int> $customerCounts
     */
    private function assertRedemptions(string $promotionId, int $orderCount, array $customerCounts): void
    {
        $promotion = $this->fetchPromotion($promotionId);

        static::assertSame($orderCount, $promotion->getOrderCount());

        // @deprecated tag:v6.8.0 - remove the per-customer assertion together with orders_per_customer_count
        if (!Feature::isActive('PROMOTION_REDEMPTION_OPTIMIZATION')) {
            static::assertSame($customerCounts, Feature::silent('v6.8.0.0', static fn (): ?array => $promotion->getOrdersPerCustomerCount()));
        }
    }

    private function fetchPromotion(string $promotionId): PromotionEntity
    {
        /** @var EntityRepository<PromotionCollection> $promotionRepository */
        $promotionRepository = static::getContainer()->get('promotion.repository');

        $promotion = $promotionRepository
            ->search(new Criteria([$promotionId]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertInstanceOf(PromotionEntity::class, $promotion);

        return $promotion;
    }

    private function createPromotionsAndOrder(string $orderCode = 'test-FABPB-test'): void
    {
        /** @var EntityRepository<PromotionCollection> */
        $promotionRepository = static::getContainer()->get('promotion.repository');

        /** @var EntityRepository<PromotionIndividualCodeCollection> */
        $promotionIndividualCodeRepository = static::getContainer()->get('promotion_individual_code.repository');

        $voucherA = $this->ids->create('voucherA');
        $voucherB = $this->ids->create('voucherB');
        $voucherD = $this->ids->create('voucherD');

        $this->createPromotion($voucherA, $voucherA, $promotionRepository, $this->salesChannelContext);
        $this->createPromotion($voucherB, $voucherB, $promotionRepository, $this->salesChannelContext);
        $this->createPromotion($voucherD, null, $promotionRepository, $this->salesChannelContext);
        $this->createIndividualCode(
            $voucherD,
            'test-FABPB-test',
            $promotionIndividualCodeRepository,
            $this->salesChannelContext->getContext()
        );

        $this->ids->set('customer', $this->createCustomer('johndoe@example.com'));
        $this->createOrder($this->ids->get('customer'), $orderCode);

        $lineItems = $this->connection->fetchAllAssociative('SELECT id FROM order_line_item;');

        static::assertCount(4, $lineItems);
    }

    private function assertUpdatedCounts(): void
    {
        $promotions = $this->connection->fetchAllAssociative('SELECT * FROM promotion;');

        static::assertCount(3, $promotions);

        $actualVoucherA = Uuid::fromBytesToHex($promotions[0]['id']) === $this->ids->get('voucherA') ? $promotions[0] : $promotions[1];
        static::assertNotCount(0, $actualVoucherA);
        static::assertSame('1', $actualVoucherA['order_count']);
        $customerCount = json_decode((string) $actualVoucherA['orders_per_customer_count'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(1, $customerCount[$this->ids->get('customer')]);

        $actualVoucherD = Uuid::fromBytesToHex($promotions[0]['id']) === $this->ids->get('voucherD') ? $promotions[0] : $promotions[1];
        static::assertNotCount(0, $actualVoucherD);
        static::assertSame('1', $actualVoucherD['order_count']);
        $customerCount = json_decode((string) $actualVoucherD['orders_per_customer_count'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(1, $customerCount[$this->ids->get('customer')]);

        $actualVoucherB = Uuid::fromBytesToHex($promotions[0]['id']) === $this->ids->get('voucherB') ? $promotions[0] : $promotions[1];
        static::assertNotCount(0, $actualVoucherB);
        static::assertSame('1', $actualVoucherB['order_count']);
        $customerCount = json_decode((string) $actualVoucherB['orders_per_customer_count'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(1, $customerCount[$this->ids->get('customer')]);
    }

    private function assertNonUpdatedCounts(): void
    {
        $promotions = $this->connection->fetchAllAssociative('SELECT * FROM promotion;');

        static::assertCount(3, $promotions);

        $actualVoucherA = Uuid::fromBytesToHex($promotions[0]['id']) === $this->ids->get('voucherA') ? $promotions[0] : $promotions[1];
        static::assertNotCount(0, $actualVoucherA);
        static::assertSame('1', $actualVoucherA['order_count']);
        $customerCount = json_decode((string) $actualVoucherA['orders_per_customer_count'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(1, $customerCount[$this->ids->get('customer')]);

        $actualVoucherD = Uuid::fromBytesToHex($promotions[0]['id']) === $this->ids->get('voucherD') ? $promotions[0] : $promotions[1];
        static::assertNotCount(0, $actualVoucherD);
        static::assertSame('1', $actualVoucherD['order_count']);
        $customerCount = json_decode((string) $actualVoucherD['orders_per_customer_count'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(1, $customerCount[$this->ids->get('customer')]);

        $actualVoucherB = Uuid::fromBytesToHex($promotions[0]['id']) === $this->ids->get('voucherB') ? $promotions[0] : $promotions[1];
        static::assertNotCount(0, $actualVoucherB);
        // voucherB is used twice, it's mean group by works
        static::assertSame('1', $actualVoucherB['order_count']);
        $customerCount = json_decode((string) $actualVoucherB['orders_per_customer_count'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(1, $customerCount[$this->ids->get('customer')]);
    }

    /**
     * @param array<string, string> $customer
     *
     * @return array<string, string>
     */
    private function createIndividualCodePayload(string $orderId, array $customer): array
    {
        return [
            'orderId' => $orderId,
            'customerId' => Uuid::fromBytesToHex($customer['id']),
            'customerName' => $customer['first_name'] . ' ' . $customer['last_name'],
        ];
    }

    /**
     * @param array<mixed> $options
     */
    private function createSalesChannelContext(array $options = []): SalesChannelContext
    {
        $salesChannelContextFactory = static::getContainer()->get(SalesChannelContextFactory::class);

        $token = Uuid::randomHex();

        return $salesChannelContextFactory->create($token, TestDefaults::SALES_CHANNEL, $options);
    }

    private function createOrder(string $customerId, string $individualCode): void
    {
        static::getContainer()->get('order.repository')->create(
            [[
                'id' => $this->ids->create('order'),
                'itemRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.01, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
                'totalRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.01, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
                'orderDateTime' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'price' => new CartPrice(10, 10, 10, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_NET),
                'shippingCosts' => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()),
                'orderCustomer' => [
                    'customerId' => $customerId,
                    'email' => 'test@example.com',
                    'salutationId' => $this->fetchFirstIdFromTable('salutation'),
                    'firstName' => 'Max',
                    'lastName' => 'Mustermann',
                ],
                'stateId' => $this->fetchFirstIdFromTable('state_machine_state'),
                'paymentMethodId' => $this->fetchFirstIdFromTable('payment_method'),
                'currencyId' => Defaults::CURRENCY,
                'currencyFactor' => 1.0,
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
                'billingAddressId' => Uuid::randomHex(),
                'addresses' => [
                    [
                        'id' => Uuid::randomHex(),
                        'salutationId' => $this->fetchFirstIdFromTable('salutation'),
                        'firstName' => 'Max',
                        'lastName' => 'Mustermann',
                        'street' => 'Ebbinghoff 10',
                        'zipcode' => '48624',
                        'city' => 'Schöppingen',
                        'countryId' => $this->fetchFirstIdFromTable('country'),
                    ],
                ],
                'lineItems' => [
                    [
                        'id' => $this->ids->get('voucherA'),
                        'type' => LineItem::PROMOTION_LINE_ITEM_TYPE,
                        'code' => '',
                        'identifier' => $this->ids->get('voucherA'),
                        'quantity' => 1,
                        'payload' => [
                            'promotionId' => $this->ids->get('voucherA'),
                            'code' => '',
                            'promotionCodeType' => 'global',
                        ],
                        'promotionId' => $this->ids->get('voucherA'),
                        'label' => 'label',
                        'price' => new CalculatedPrice(200, 200, new CalculatedTaxCollection(), new TaxRuleCollection()),
                        'priceDefinition' => new QuantityPriceDefinition(200, new TaxRuleCollection(), 2),
                    ],
                    [
                        'id' => $this->ids->get('voucherD'),
                        'type' => LineItem::PROMOTION_LINE_ITEM_TYPE,
                        'code' => null,
                        'identifier' => $this->ids->get('voucherD'),
                        'quantity' => 1,
                        'payload' => [
                            'promotionId' => $this->ids->get('voucherD'),
                            'code' => $individualCode,
                            'promotionCodeType' => 'individual',
                        ],
                        'promotionId' => $this->ids->get('voucherD'),
                        'label' => 'label',
                        'price' => new CalculatedPrice(200, 200, new CalculatedTaxCollection(), new TaxRuleCollection()),
                        'priceDefinition' => new QuantityPriceDefinition(200, new TaxRuleCollection(), 2),
                    ],
                    [
                        'id' => $this->ids->get('voucherC'),
                        'type' => LineItem::PROMOTION_LINE_ITEM_TYPE,
                        'code' => $this->ids->get('voucherC'),
                        'identifier' => $this->ids->get('voucherC'),
                        'payload' => [
                            'promotionId' => $this->ids->get('voucherB'),
                            'code' => $this->ids->get('voucherC'),
                        ],
                        'promotionId' => $this->ids->get('voucherB'),
                        'quantity' => 1,
                        'label' => 'label',
                        'price' => new CalculatedPrice(200, 200, new CalculatedTaxCollection(), new TaxRuleCollection()),
                        'priceDefinition' => new QuantityPriceDefinition(200, new TaxRuleCollection(), 2),
                    ],
                    [
                        'id' => $this->ids->get('voucherB'),
                        'type' => LineItem::PROMOTION_LINE_ITEM_TYPE,
                        'code' => $this->ids->get('voucherB'),
                        'identifier' => $this->ids->get('voucherB'),
                        'payload' => [
                            'promotionId' => $this->ids->get('voucherB'),
                            'code' => $this->ids->get('voucherB'),
                        ],
                        'promotionId' => $this->ids->get('voucherB'),
                        'quantity' => 1,
                        'label' => 'label',
                        'price' => new CalculatedPrice(200, 200, new CalculatedTaxCollection(), new TaxRuleCollection()),
                        'priceDefinition' => new QuantityPriceDefinition(200, new TaxRuleCollection(), 2),
                    ],
                ],
                'deliveries' => [],
                'context' => '{}',
                'payload' => '{}',
            ]],
            Context::createDefaultContext()
        );
    }

    private function createOrderWithPromotion(string $customerId, string $promotionId, bool $isTest = false): string
    {
        $lineItemId = Uuid::randomHex();

        static::getContainer()->get('order.repository')->create(
            [[
                'id' => Uuid::randomHex(),
                'isTest' => $isTest,
                'itemRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.01, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
                'totalRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.01, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
                'orderDateTime' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'price' => new CartPrice(10, 10, 10, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_NET),
                'shippingCosts' => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()),
                'orderCustomer' => [
                    'customerId' => $customerId,
                    'email' => 'test@example.com',
                    'salutationId' => $this->fetchFirstIdFromTable('salutation'),
                    'firstName' => 'Max',
                    'lastName' => 'Mustermann',
                ],
                'stateId' => $this->fetchFirstIdFromTable('state_machine_state'),
                'paymentMethodId' => $this->fetchFirstIdFromTable('payment_method'),
                'currencyId' => Defaults::CURRENCY,
                'currencyFactor' => 1.0,
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
                'billingAddressId' => Uuid::randomHex(),
                'addresses' => [
                    [
                        'id' => Uuid::randomHex(),
                        'salutationId' => $this->fetchFirstIdFromTable('salutation'),
                        'firstName' => 'Max',
                        'lastName' => 'Mustermann',
                        'street' => 'Ebbinghoff 10',
                        'zipcode' => '48624',
                        'city' => 'Schöppingen',
                        'countryId' => $this->fetchFirstIdFromTable('country'),
                    ],
                ],
                'lineItems' => [
                    [
                        'id' => $lineItemId,
                        'type' => LineItem::PROMOTION_LINE_ITEM_TYPE,
                        'code' => '',
                        'identifier' => $promotionId,
                        'quantity' => 1,
                        'payload' => [
                            'promotionId' => $promotionId,
                            'code' => '',
                            'promotionCodeType' => 'global',
                        ],
                        'promotionId' => $promotionId,
                        'label' => 'label',
                        'price' => new CalculatedPrice(200, 200, new CalculatedTaxCollection(), new TaxRuleCollection()),
                        'priceDefinition' => new QuantityPriceDefinition(200, new TaxRuleCollection(), 2),
                    ],
                ],
                'deliveries' => [],
                'context' => '{}',
                'payload' => '{}',
            ]],
            Context::createDefaultContext()
        );

        return $lineItemId;
    }

    private function fetchFirstIdFromTable(string $table): string
    {
        return Uuid::fromBytesToHex((string) $this->connection->fetchOne('SELECT id FROM ' . $table . ' LIMIT 1'));
    }
}
