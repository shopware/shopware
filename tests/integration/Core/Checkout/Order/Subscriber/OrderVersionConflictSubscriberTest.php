<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Order\Subscriber;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\RecalculationService;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('checkout')]
class OrderVersionConflictSubscriberTest extends TestCase
{
    use BasicTestDataBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const ORDER_ID = '019b7000000070008000000000000001';
    private const SHIRT_ID = '019b7000000070008000000000000002';
    private const MUG_ID = '019b7000000070008000000000000003';
    private const DELIVERY_ID = '019b7000000070008000000000000004';
    private const ADDRESS_ID = '019b7000000070008000000000000005';
    private const OTHER_ADDRESS_ID = '019b7000000070008000000000000006';
    private const OTHER_SHIPPING_METHOD_ID = '019b7000000070008000000000000007';

    private Context $context;

    /**
     * @var EntityRepository<OrderCollection>
     */
    private EntityRepository $orderRepository;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->orderRepository = static::getContainer()->get('order.repository');

        $this->createOrder();
    }

    public function testRefusesTheSecondOfTwoParallelEdits(): void
    {
        $firstVersionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);
        $secondVersionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);

        $this->addLineItem('Poster', $firstVersionId);
        $this->addLineItem('Sticker', $secondVersionId);
        $this->orderRepository->merge($firstVersionId, $this->context);

        try {
            $this->orderRepository->merge($secondVersionId, $this->context);
            static::fail('The second merge would set the total back to an order without the poster.');
        } catch (OrderException $exception) {
            static::assertEquals(OrderException::versionOutdated(self::ORDER_ID), $exception);
        }

        $order = $this->fetchOrder();
        static::assertEqualsCanonicalizing(['Shirt', 'Mug', 'Poster'], $this->getLabels($order));
        static::assertSame(140.0, $order->getAmountTotal());
    }

    public function testRefusesToRestoreALineItemThatWasRemovedMeanwhile(): void
    {
        $versionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);
        $this->addLineItem('Sticker', $versionId);

        static::getContainer()->get('order_line_item.repository')->delete([['id' => self::MUG_ID]], $this->context);

        $this->expectExceptionObject(OrderException::versionOutdated(self::ORDER_ID));

        $this->orderRepository->merge($versionId, $this->context);
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('changesTheMergeWouldUndoProvider')]
    public function testRefusesToUndoAChangeMadeMeanwhile(array $change): void
    {
        $versionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);
        $this->addLineItem('Sticker', $versionId);

        $this->orderRepository->update([['id' => self::ORDER_ID, ...$change]], $this->context);

        $this->expectExceptionObject(OrderException::versionOutdated(self::ORDER_ID));

        $this->orderRepository->merge($versionId, $this->context);
    }

    public static function changesTheMergeWouldUndoProvider(): \Generator
    {
        yield 'other quantity' => [['lineItems' => [['id' => self::SHIRT_ID, 'quantity' => 2]]]];
        yield 'same total, but another price of a line item' => [['lineItems' => [['id' => self::SHIRT_ID, 'price' => self::createPrice(90, 19)]]]];
        yield 'same line item price, but another tax rate' => [['lineItems' => [['id' => self::SHIRT_ID, 'price' => self::createPrice(100, 7)]]]];
        yield 'renamed line item' => [['lineItems' => [['id' => self::SHIRT_ID, 'label' => 'Blue shirt']]]];
        yield 'other shipping costs' => [['shippingCosts' => self::createPrice(5, 19)]];
        yield 'other shipping costs of a delivery' => [['deliveries' => [['id' => self::DELIVERY_ID, 'shippingCosts' => self::createPrice(5, 19)]]]];
        yield 'other shipping address' => [['deliveries' => [['id' => self::DELIVERY_ID, 'shippingOrderAddressId' => self::OTHER_ADDRESS_ID]]]];
        yield 'other shipping method' => [['deliveries' => [['id' => self::DELIVERY_ID, 'shippingMethodId' => self::OTHER_SHIPPING_METHOD_ID]]]];
        yield 'other earliest delivery date' => [['deliveries' => [['id' => self::DELIVERY_ID, 'shippingDateEarliest' => '2026-12-03']]]];
        yield 'other latest delivery date' => [['deliveries' => [['id' => self::DELIVERY_ID, 'shippingDateLatest' => '2026-12-05']]]];
        yield 'other affiliate code' => [['affiliateCode' => 'other-partner']];
        yield 'removed campaign code' => [['campaignCode' => null]];
        yield 'other customer comment' => [['customerComment' => 'Please ring twice']];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('changesTheMergeKeepsProvider')]
    public function testMergesNextToAChangeItDoesNotTouch(array $change): void
    {
        $versionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);
        $this->addLineItem('Sticker', $versionId);

        $this->orderRepository->update([['id' => self::ORDER_ID, ...$change]], $this->context);
        $this->orderRepository->merge($versionId, $this->context);

        static::assertEqualsCanonicalizing(['Shirt', 'Mug', 'Sticker'], $this->getLabels($this->fetchOrder()));
    }

    public static function changesTheMergeKeepsProvider(): \Generator
    {
        yield 'internal comment' => [['internalComment' => 'Called the customer']];
        yield 'custom field' => [['customFields' => ['erp_id' => '4711']]];
        yield 'tracking code' => [['deliveries' => [['id' => self::DELIVERY_ID, 'trackingCodes' => ['TRACK-1']]]]];
    }

    public function testDoesNotRefuseAMergeBecauseOfAStatusChange(): void
    {
        $versionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);
        $this->addLineItem('Sticker', $versionId);

        static::getContainer()->get(StateMachineRegistry::class)->transition(
            new Transition(OrderDefinition::ENTITY_NAME, self::ORDER_ID, StateMachineTransitionActions::ACTION_PROCESS, 'stateId'),
            $this->context
        );
        $this->orderRepository->merge($versionId, $this->context);

        static::assertEqualsCanonicalizing(['Shirt', 'Mug', 'Sticker'], $this->getLabels($this->fetchOrder()));
    }

    public function testMergesAnEditWithoutRecalculationAfterAnotherEdit(): void
    {
        $firstVersionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);
        $secondVersionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);

        $this->addLineItem('Poster', $firstVersionId);
        $this->orderRepository->update(
            [['id' => self::ORDER_ID, 'internalComment' => 'Called the customer']],
            $this->context->createWithVersionId($secondVersionId)
        );

        $this->orderRepository->merge($firstVersionId, $this->context);
        $this->orderRepository->merge($secondVersionId, $this->context);

        $order = $this->fetchOrder();
        static::assertSame(140.0, $order->getAmountTotal());
        static::assertSame('Called the customer', $order->getInternalComment());
    }

    public function testMergesAnOrderWhoseTextsAreSanitizedInTheVersion(): void
    {
        static::getContainer()->get(Connection::class)->update(
            '`order`',
            ['affiliate_code' => '', 'customer_comment' => "Deliver <b>after</b> 5 pm\r\nThank you"],
            ['id' => hex2bin(self::ORDER_ID)]
        );

        $versionId = $this->orderRepository->createVersion(self::ORDER_ID, $this->context);
        $this->addLineItem('Sticker', $versionId);
        $this->orderRepository->merge($versionId, $this->context);

        static::assertEqualsCanonicalizing(['Shirt', 'Mug', 'Sticker'], $this->getLabels($this->fetchOrder()));
    }

    private function addLineItem(string $label, string $versionId): void
    {
        $lineItem = (new LineItem(md5($label), LineItem::CUSTOM_LINE_ITEM_TYPE))
            ->setLabel($label)
            ->setPriceDefinition(new QuantityPriceDefinition(20, new TaxRuleCollection([new TaxRule(19)])));

        static::getContainer()->get(RecalculationService::class)
            ->addCustomLineItem(self::ORDER_ID, $lineItem, $this->context->createWithVersionId($versionId));
    }

    private function fetchOrder(): OrderEntity
    {
        $criteria = (new Criteria([self::ORDER_ID]))->addAssociation('lineItems');
        $order = $this->orderRepository->search($criteria, $this->context)->getEntities()->first();
        static::assertNotNull($order);

        return $order;
    }

    /**
     * @return list<string>
     */
    private function getLabels(OrderEntity $order): array
    {
        return array_values($order->getLineItems()?->map(static fn (OrderLineItemEntity $lineItem): string => $lineItem->getLabel()) ?? []);
    }

    private function createOrder(): void
    {
        static::getContainer()->get('shipping_method.repository')->create([[
            'id' => self::OTHER_SHIPPING_METHOD_ID,
            'name' => 'Express',
            'technicalName' => 'shipping_express_test',
            'deliveryTime' => ['name' => '1 day', 'min' => 1, 'max' => 1, 'unit' => 'day'],
        ]], $this->context);

        $shippingCosts = new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection());
        $rounding = ['decimals' => 2, 'interval' => 0.01, 'roundForNet' => true];
        $address = [
            'salutationId' => $this->getValidSalutationId(),
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'street' => 'Ebbinghoff 10',
            'zipcode' => '48624',
            'city' => 'Schöppingen',
            'countryId' => $this->getValidCountryId(),
        ];

        $this->orderRepository->create([[
            'id' => self::ORDER_ID,
            'orderNumber' => '10000',
            'price' => new CartPrice(100.84, 120, 120, new CalculatedTaxCollection([new CalculatedTax(19.16, 19, 120)]), new TaxRuleCollection([new TaxRule(19)]), CartPrice::TAX_STATE_GROSS),
            'shippingCosts' => $shippingCosts,
            'stateId' => $this->getStateMachineState(OrderStates::STATE_MACHINE, OrderStates::STATE_OPEN),
            'currencyId' => Defaults::CURRENCY,
            'currencyFactor' => 1,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'orderDateTime' => '2026-12-01 10:00:00.000',
            'itemRounding' => $rounding,
            'totalRounding' => $rounding,
            'affiliateCode' => 'partner',
            'campaignCode' => 'summer',
            'customerComment' => 'Please ring',
            'billingAddressId' => self::ADDRESS_ID,
            'addresses' => [
                ['id' => self::ADDRESS_ID, ...$address],
                ['id' => self::OTHER_ADDRESS_ID, ...$address, 'street' => 'Ebbinghoff 11'],
            ],
            'orderCustomer' => [
                'email' => 'test@example.com',
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
            ],
            'lineItems' => [
                self::createLineItem(self::SHIRT_ID, 'Shirt', 100),
                self::createLineItem(self::MUG_ID, 'Mug', 20),
            ],
            'primaryOrderDeliveryId' => self::DELIVERY_ID,
            'deliveries' => [[
                'id' => self::DELIVERY_ID,
                'stateId' => $this->getStateMachineState(OrderDeliveryStates::STATE_MACHINE, OrderDeliveryStates::STATE_OPEN),
                'shippingMethodId' => $this->getValidShippingMethodId(),
                'shippingOrderAddressId' => self::ADDRESS_ID,
                'shippingCosts' => $shippingCosts,
                'shippingDateEarliest' => '2026-12-02',
                'shippingDateLatest' => '2026-12-04',
            ]],
        ]], $this->context);
    }

    /**
     * @return array<string, mixed>
     */
    private static function createLineItem(string $id, string $label, float $price): array
    {
        return [
            'id' => $id,
            'identifier' => $id,
            'type' => LineItem::CUSTOM_LINE_ITEM_TYPE,
            'label' => $label,
            'quantity' => 1,
            'price' => self::createPrice($price, 19),
            'priceDefinition' => new QuantityPriceDefinition($price, new TaxRuleCollection([new TaxRule(19)])),
        ];
    }

    private static function createPrice(float $price, float $taxRate): CalculatedPrice
    {
        $tax = new CalculatedTax(round($price - $price / (1 + $taxRate / 100), 2), $taxRate, $price);

        return new CalculatedPrice($price, $price, new CalculatedTaxCollection([$tax]), new TaxRuleCollection([new TaxRule($taxRate)]));
    }
}
