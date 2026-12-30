<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\MailTemplate;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Shared\MailFlow\DataProvider\OrderProvider;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\StateMachine\Loader\InitialStateIdLoader;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Content\MailTemplate\_fixtures\PreviousVersionEntity;

/**
 * @internal
 */
#[Package('after-sales')]
class ShipmentMailTemplatesTest extends TestCase
{
    use IntegrationTestBehaviour;
    use OrderFixture;

    private const FIXTURE_FOLDER = __DIR__ . '/../../../../../src/Core/Migration/Fixtures/mails/';

    private const FIRST_STREET = 'First Street 1';

    private const SECOND_STREET = 'Second Street 2';

    private const ORDER_TEMPLATE_TYPES = [
        'order_confirmation_mail',
        'order_transaction.state.paid',
        'order_transaction.state.reminded',
    ];

    private const DELIVERY_TEMPLATE_TYPES = [
        'order_delivery.state.cancelled',
        'order_delivery.state.returned',
        'order_delivery.state.returned_partially',
        'order_delivery.state.shipped',
        'order_delivery.state.shipped_partially',
    ];

    private const VARIANTS = ['en-html', 'en-plain', 'de-html', 'de-plain'];

    public function testRendersAnOrderWithOneShipmentTheSameOnThePreviousVersion(): void
    {
        $salesChannel = $this->loadSalesChannel();
        $order = $this->loadOrder($this->createOrder(false, $salesChannel));
        $previousVersionOrder = $this->asOnThePreviousVersion($order);

        foreach (self::allTemplateVariants() as [$type, $variant]) {
            static::assertSame(
                $this->render($type, $variant, ['order' => $order], $salesChannel),
                $this->render($type, $variant, ['order' => $previousVersionOrder], $salesChannel),
                \sprintf('Template %s/%s should render identically on the previous version', $type, $variant),
            );
        }
    }

    public function testRendersAnOrderWithSeveralShipmentsOnThePreviousVersion(): void
    {
        $salesChannel = $this->loadSalesChannel();
        $order = $this->loadOrder($this->createOrder(true, $salesChannel));
        $previousVersionOrder = $this->asOnThePreviousVersion($order);
        $secondDelivery = $order->getDeliveries()?->firstWhere(
            static fn ($delivery): bool => $delivery->getShippingOrderAddress()?->getStreet() === self::SECOND_STREET
        );

        foreach (self::ORDER_TEMPLATE_TYPES as $type) {
            foreach (self::VARIANTS as $variant) {
                static::assertStringContainsString(
                    self::SECOND_STREET,
                    $this->render($type, $variant, ['order' => $previousVersionOrder], $salesChannel),
                    \sprintf('Template %s/%s should include the second shipment street', $type, $variant),
                );
            }
        }

        foreach (self::DELIVERY_TEMPLATE_TYPES as $type) {
            foreach (self::VARIANTS as $variant) {
                static::assertStringContainsString(
                    self::SECOND_STREET,
                    $this->render($type, $variant, ['order' => $previousVersionOrder, 'orderDelivery' => $secondDelivery], $salesChannel),
                    \sprintf('Template %s/%s should include the second shipment street', $type, $variant),
                );
            }
        }
    }

    public function testListsShipmentsByPosition(): void
    {
        $salesChannel = $this->loadSalesChannel();
        $order = $this->loadOrder($this->createOrder(true, $salesChannel, firstShipmentPosition: 2, secondShipmentPosition: 1));

        foreach (self::allTemplateVariants() as [$type, $variant]) {
            $mail = $this->render($type, $variant, ['order' => $order], $salesChannel);

            $secondStreetOffset = strpos($mail, self::SECOND_STREET);
            static::assertIsInt($secondStreetOffset, \sprintf('Template %s/%s should include the second shipment street', $type, $variant));
            static::assertGreaterThan(
                $secondStreetOffset,
                strpos($mail, self::FIRST_STREET),
                \sprintf('Template %s/%s should list shipments ordered by position', $type, $variant),
            );
        }
    }

    /**
     * @return iterable<array{string, string}>
     */
    private static function allTemplateVariants(): iterable
    {
        foreach ([...self::ORDER_TEMPLATE_TYPES, ...self::DELIVERY_TEMPLATE_TYPES] as $type) {
            foreach (self::VARIANTS as $variant) {
                yield [$type, $variant];
            }
        }
    }

    /**
     * The order as workers of the previous version load it: its deliveries have no getShipments() and no position
     */
    private function asOnThePreviousVersion(OrderEntity $order): PreviousVersionEntity
    {
        $deliveries = ($order->getDeliveries() ?? new OrderDeliveryCollection())->map(
            static fn (OrderDeliveryEntity $delivery): PreviousVersionEntity => new PreviousVersionEntity($delivery, missing: ['position'])
        );

        /** @extends Collection<PreviousVersionEntity> */
        $withoutShipments = new class(array_values($deliveries)) extends Collection {};

        return new PreviousVersionEntity($order, replaced: ['deliveries' => $withoutShipments]);
    }

    private function loadSalesChannel(): SalesChannelEntity
    {
        $criteria = new Criteria([TestDefaults::SALES_CHANNEL]);
        $criteria->addAssociation('domains');
        $salesChannel = static::getContainer()->get('sales_channel.repository')
            ->search($criteria, Context::createDefaultContext())
            ->getEntities()
            ->first();
        static::assertInstanceOf(SalesChannelEntity::class, $salesChannel);

        return $salesChannel;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $type, string $variant, array $data, SalesChannelEntity $salesChannel): string
    {
        $context = Context::createDefaultContext();

        $template = (string) file_get_contents(self::FIXTURE_FOLDER . $type . '/' . $variant . '.html.twig');
        $renderer = static::getContainer()->get(StringTemplateRenderer::class);
        $renderer->disableTestMode();

        return $renderer->render(
            $template,
            [...$data, 'salesChannel' => $salesChannel, 'a11yDocuments' => []],
            $context,
            str_ends_with($variant, 'html')
        );
    }

    private function createOrder(bool $withSecondShipment, SalesChannelEntity $salesChannel, int $firstShipmentPosition = 0, int $secondShipmentPosition = 0): string
    {
        $context = Context::createDefaultContext();
        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);

        $orderData[0]['transactions'] = [[
            'paymentMethodId' => $salesChannel->getPaymentMethodId(),
            'stateId' => static::getContainer()->get(InitialStateIdLoader::class)->get(OrderTransactionStates::STATE_MACHINE),
            'amount' => new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
        ]];

        if ($withSecondShipment) {
            $orderData[0]['deliveries'][0]['position'] = $firstShipmentPosition;
            $orderData[0]['deliveries'][0]['shippingOrderAddress']['street'] = self::FIRST_STREET;
            $firstDelivery = $orderData[0]['deliveries'][0];

            foreach ([[5.0, self::SECOND_STREET, $secondShipmentPosition], [-2.0, self::FIRST_STREET, 3]] as [$shippingCosts, $street, $position]) {
                $orderData[0]['deliveries'][] = [
                    'position' => $position,
                    'stateId' => static::getContainer()->get(InitialStateIdLoader::class)->get(OrderDeliveryStates::STATE_MACHINE),
                    'shippingMethodId' => $firstDelivery['shippingMethodId'],
                    'shippingCosts' => new CalculatedPrice($shippingCosts, $shippingCosts, new CalculatedTaxCollection(), new TaxRuleCollection()),
                    'shippingDateEarliest' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_FORMAT),
                    'shippingDateLatest' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_FORMAT),
                    'shippingOrderAddress' => [
                        'salutationId' => $firstDelivery['shippingOrderAddress']['salutationId'],
                        'firstName' => 'Floy',
                        'lastName' => 'Glover',
                        'zipcode' => '59438-0403',
                        'city' => 'Stellaberg',
                        'street' => $street,
                        'countryId' => $firstDelivery['shippingOrderAddress']['country']['id'],
                    ],
                ];
            }
        }

        static::getContainer()->get('order.repository')->create($orderData, $context);

        return $orderId;
    }

    private function loadOrder(string $orderId): OrderEntity
    {
        $order = static::getContainer()->get(OrderProvider::class)->getData($orderId, Context::createDefaultContext());
        static::assertInstanceOf(OrderEntity::class, $order);

        return $order;
    }
}
