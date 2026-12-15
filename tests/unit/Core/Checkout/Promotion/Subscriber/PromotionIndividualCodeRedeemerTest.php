<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Promotion\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderEvents;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionIndividualCode\PromotionIndividualCodeCollection;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionIndividualCode\PromotionIndividualCodeEntity;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Checkout\Promotion\Subscriber\PromotionIndividualCodeRedeemer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PromotionIndividualCodeRedeemer::class)]
class PromotionIndividualCodeRedeemerTest extends TestCase
{
    /**
     * This test verifies that our subscriber has the
     * correct event that it's listening to.
     * This is important, because we have to ensure that
     * we save metadata in the payload of the line item
     * when the order is created.
     * This payload data helps us to reference used individual codes
     * with placed orders.
     */
    #[Group('promotions')]
    public function testSubscribeToOrderLineItemWritten(): void
    {
        // we need to have a key for the Shopware event
        static::assertArrayHasKey(OrderEvents::ORDER_LINE_ITEM_WRITTEN_EVENT, PromotionIndividualCodeRedeemer::getSubscribedEvents());
    }

    public function testOnOrderCreateWithOtherLineItem(): void
    {
        $codeRepository = $this->createMock(EntityRepository::class);
        $codeRepository->expects($this->never())->method('search');
        $codeRepository->expects($this->never())->method('searchIds');
        $redeemer = new PromotionIndividualCodeRedeemer($codeRepository, static::createStub(EntityRepository::class));

        $customer = new OrderCustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setFirstName('foo');
        $customer->setLastName('bar');
        $customer->setDisplayName('foo bar');
        $customer->setCustomerId(Uuid::randomHex());

        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setType('test');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setLineItems(new OrderLineItemCollection([$lineItem]));
        $order->setOrderCustomer($customer);

        $lineItem->setOrderId($order->getId());

        $context = Generator::generateSalesChannelContext();

        $event = new EntityWrittenEvent(
            'order_line_item',
            [
                new EntityWriteResult($lineItem->getId(), $lineItem->getVars(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
            ],
            $context->getContext()
        );

        $redeemer->onOrderLineItemWritten($event);
    }

    public function testOnOrderLineItemWrittenWillProcessMultipleCodes(): void
    {
        $code = new PromotionIndividualCodeEntity();
        $code->setId(Uuid::randomHex());
        $code->setCode('ÄXISTING');

        $codeRepository = new StaticEntityRepository([
            static function (Criteria $criteria) use ($code): PromotionIndividualCodeCollection {
                $filter = $criteria->getFilters()[0];
                static::assertInstanceOf(EqualsAnyFilter::class, $filter);
                static::assertSame(['äxisting'], $filter->getValue());

                return new PromotionIndividualCodeCollection([$code]);
            },
        ]);

        $orderRepository = $this->createMock(EntityRepository::class);
        $redeemer = new PromotionIndividualCodeRedeemer($codeRepository, $orderRepository);

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());

        $customer = new OrderCustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setFirstName('foo');
        $customer->setLastName('bar');
        $customer->setDisplayName('foo bar');
        $customer->setCustomerId(Uuid::randomHex());
        $customer->setOrderId($order->getId());

        $lineItem1 = new OrderLineItemEntity();
        $lineItem1->setId(Uuid::randomHex());
        $lineItem1->setOrderId($order->getId());
        $lineItem1->setType('test');

        $lineItem2 = new OrderLineItemEntity();
        $lineItem2->setId(Uuid::randomHex());
        $lineItem2->setOrderId($order->getId());
        $lineItem2->setType(PromotionProcessor::LINE_ITEM_TYPE);
        $lineItem2->setPayload(['code' => 'äxisting']);

        $context = Context::createDefaultContext();

        $order->setLineItems(new OrderLineItemCollection([$lineItem1, $lineItem2]));
        $order->setOrderCustomer($customer);

        $orderRepository->expects($this->once())->method('search')->willReturn(
            new EntitySearchResult('order_customer', 1, new OrderCustomerCollection([$customer]), null, new Criteria(), $context),
        );

        $event = new EntityWrittenEvent(
            'order_line_item',
            [
                new EntityWriteResult($lineItem1->getId(), $lineItem1->getVars(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
                new EntityWriteResult($lineItem2->getId(), $lineItem2->getVars(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
            ],
            $context
        );

        $redeemer->onOrderLineItemWritten($event);

        static::assertSame([[[
            'id' => $code->getId(),
            'payload' => [
                'orderId' => $order->getId(),
                'customerId' => $customer->getCustomerId(),
                'customerName' => 'foo bar',
            ],
        ]]], $codeRepository->updates);
    }

    public function testTestOrderDoesNotUseUpAnIndividualCode(): void
    {
        $code = new PromotionIndividualCodeEntity();
        $code->setId(Uuid::randomHex());
        $code->setCode('individual-code');

        $codeRepository = new StaticEntityRepository([new PromotionIndividualCodeCollection([$code])]);

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setIsTest(true);

        $customer = new OrderCustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setFirstName('foo');
        $customer->setLastName('bar');
        $customer->setDisplayName('foo bar');
        $customer->setCustomerId(Uuid::randomHex());
        $customer->setOrderId($order->getId());
        $customer->setOrder($order);

        $orderCustomerRepository = new StaticEntityRepository([new OrderCustomerCollection([$customer])]);

        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setOrderId($order->getId());
        $lineItem->setType(PromotionProcessor::LINE_ITEM_TYPE);
        $lineItem->setPayload(['code' => 'individual-code']);

        $redeemer = new PromotionIndividualCodeRedeemer($codeRepository, $orderCustomerRepository);

        $redeemer->onOrderLineItemWritten(new EntityWrittenEvent(
            'order_line_item',
            [
                new EntityWriteResult($lineItem->getId(), $lineItem->jsonSerialize(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
            ],
            Context::createDefaultContext()
        ));

        static::assertTrue($orderCustomerRepository->searchedCriteria[0]->hasAssociation('order'));
        static::assertSame([], $codeRepository->updates);
    }

    /**
     * A write through the Admin or Sync API can carry the promotion line items of several orders,
     * so whether a code is used up depends on the order of its own line item.
     */
    #[DataProvider('provideTwoOrdersInOneWrite')]
    public function testOnlyTheLiveOrderUsesUpItsCodeWhenOneWriteCarriesATestAndALiveOrder(bool $testOrderFirst): void
    {
        $liveCode = new PromotionIndividualCodeEntity();
        $liveCode->setId(Uuid::randomHex());
        $liveCode->setCode('live-order-code');

        $testCode = new PromotionIndividualCodeEntity();
        $testCode->setId(Uuid::randomHex());
        $testCode->setCode('test-order-code');

        $codeRepository = new StaticEntityRepository([new PromotionIndividualCodeCollection([$liveCode, $testCode])]);

        $liveOrder = new OrderEntity();
        $liveOrder->setId(Uuid::randomHex());

        $testOrder = new OrderEntity();
        $testOrder->setId(Uuid::randomHex());
        $testOrder->setIsTest(true);

        $liveCustomer = $this->createOrderCustomer(order: $liveOrder, firstName: 'Live');
        $testCustomer = $this->createOrderCustomer(order: $testOrder, firstName: 'Test');

        // the stub ignores the filter, so each line item has to find the customer of its own order
        $orderCustomerRepository = new StaticEntityRepository([new OrderCustomerCollection([$testCustomer, $liveCustomer])]);

        $liveItem = $this->createPromotionLineItem(order: $liveOrder, code: 'live-order-code');
        $testItem = $this->createPromotionLineItem(order: $testOrder, code: 'test-order-code');

        $redeemer = new PromotionIndividualCodeRedeemer($codeRepository, $orderCustomerRepository);

        $redeemer->onOrderLineItemWritten(new EntityWrittenEvent(
            'order_line_item',
            array_map(
                static fn (OrderLineItemEntity $item): EntityWriteResult => new EntityWriteResult($item->getId(), $item->jsonSerialize(), OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
                $testOrderFirst ? [$testItem, $liveItem] : [$liveItem, $testItem]
            ),
            Context::createDefaultContext()
        ));

        static::assertSame([[[
            'id' => $liveCode->getId(),
            'payload' => [
                'orderId' => $liveOrder->getId(),
                'customerId' => $liveCustomer->getCustomerId(),
                'customerName' => 'Live Customer',
            ],
        ]]], $codeRepository->updates);

        static::assertCount(1, $orderCustomerRepository->searchedCriteria);
        $filter = $orderCustomerRepository->searchedCriteria[0]->getFilters()[0] ?? null;
        static::assertInstanceOf(EqualsAnyFilter::class, $filter);
        static::assertSame('orderId', $filter->getField());
        static::assertEqualsCanonicalizing([$liveOrder->getId(), $testOrder->getId()], array_values($filter->getValue()));
    }

    /**
     * @return \Generator<string, array{bool}>
     */
    public static function provideTwoOrdersInOneWrite(): \Generator
    {
        yield 'the line item of the test order comes first, the live order still uses up its code' => [true];
        yield 'the line item of the live order comes first, the test order still keeps its code' => [false];
    }

    public function testPayloadWithoutTypeIsSkipped(): void
    {
        $codeRepository = new StaticEntityRepository([]);

        $redeemer = new PromotionIndividualCodeRedeemer(
            $codeRepository,
            static::createStub(EntityRepository::class)
        );

        $customer = new OrderCustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setFirstName('foo');
        $customer->setLastName('bar');
        $customer->setDisplayName('foo bar');
        $customer->setCustomerId(Uuid::randomHex());

        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setLineItems(new OrderLineItemCollection([$lineItem]));
        $order->setOrderCustomer($customer);

        $lineItem->setOrderId($order->getId());

        $context = Generator::generateSalesChannelContext();

        $payload = $lineItem->getVars();
        unset($payload['type']);

        $event = new EntityWrittenEvent(
            'order_line_item',
            [
                new EntityWriteResult($lineItem->getId(), $payload, OrderLineItemDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
            ],
            $context->getContext()
        );

        $redeemer->onOrderLineItemWritten($event);

        static::assertCount(0, $codeRepository->updates);
    }

    private function createOrderCustomer(OrderEntity $order, string $firstName): OrderCustomerEntity
    {
        $customer = new OrderCustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setFirstName($firstName);
        $customer->setLastName('Customer');
        $customer->setDisplayName($firstName . ' Customer');
        $customer->setCustomerId(Uuid::randomHex());
        $customer->setOrderId($order->getId());
        $customer->setOrder($order);

        return $customer;
    }

    private function createPromotionLineItem(OrderEntity $order, string $code): OrderLineItemEntity
    {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setOrderId($order->getId());
        $lineItem->setType(PromotionProcessor::LINE_ITEM_TYPE);
        $lineItem->setPayload(['code' => $code]);

        return $lineItem;
    }
}
