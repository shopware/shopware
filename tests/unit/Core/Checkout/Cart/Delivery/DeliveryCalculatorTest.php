<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart\Delivery;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryCalculator;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryProcessor;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryInformation;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPosition;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryTime;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\GrossPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\NetPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\PriceSelector;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceCollection;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceEntity;
use Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\DeliveryTime\DeliveryTimeEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(DeliveryCalculator::class)]
class DeliveryCalculatorTest extends TestCase
{
    private DeliveryTime $deliveryTime;

    protected function setUp(): void
    {
        $this->deliveryTime = (new DeliveryTime())->assign([
            'min' => 1,
            'max' => 3,
            'unit' => 'day',
            'name' => '1-3 days',
        ]);
        $deliveryTimeEntity = new DeliveryTimeEntity();
        $deliveryTimeEntity->assign([
            'min' => 1,
            'max' => 3,
            'unit' => 'day',
            'name' => '1-3 days',
        ]);
    }

    public function testCalculateAdminShippingCostZero(): void
    {
        $context = static::createStub(SalesChannelContext::class);
        $context
            ->method('getItemRounding')
            ->willReturn(new CashRoundingConfig(2, 0.01, true));

        $lineItem = new LineItem(Uuid::randomHex(), 'product');
        $lineItem->setDeliveryInformation(new DeliveryInformation(10, 12.0, false, null, $this->deliveryTime));
        $lineItem->setPrice(new CalculatedPrice(1, 1, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $price = $lineItem->getPrice();
        static::assertNotNull($price);

        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_AUTO);

        $delivery = new Delivery(
            new DeliveryPositionCollection([
                new DeliveryPosition(Uuid::randomHex(), $lineItem, 1, $price, new DeliveryDate(new \DateTime(), new \DateTime())),
            ]),
            new DeliveryDate(new \DateTime(), new \DateTime()),
            $shippingMethod,
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER,
        );

        $costs = new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection());

        $cart = new Cart('test');
        $cart->setBehavior(new CartBehavior([
            CheckoutPermissions::SKIP_DELIVERY_PRICE_RECALCULATION => true,
        ]));

        $quantityPriceCalculatorMock = $this->createMock(QuantityPriceCalculator::class);
        $quantityPriceCalculatorMock
            ->expects($this->once())
            ->method('calculate')
            ->willReturn($costs);

        $deliveryCalculator = $this->createRealDeliveryCalculator($quantityPriceCalculatorMock);

        $deliveryCalculator->calculate(new CartDataCollection(), $cart, new DeliveryCollection([$delivery]), $context);

        // the calculator stored the recalculated (zero) costs on the real delivery
        static::assertSame($costs, $delivery->getShippingCosts());
    }

    public function testCalculateShippingFreeShippingCost(): void
    {
        $context = static::createStub(SalesChannelContext::class);
        $context
            ->method('getItemRounding')
            ->willReturn(new CashRoundingConfig(2, 0.01, true));

        $lineItem = new LineItem(Uuid::randomHex(), 'product');
        $lineItem->setDeliveryInformation(new DeliveryInformation(10, 12.0, true, null, $this->deliveryTime));
        $lineItem->setPrice(new CalculatedPrice(1, 1, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $price = $lineItem->getPrice();
        static::assertNotNull($price);

        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_AUTO);

        $delivery = new Delivery(
            new DeliveryPositionCollection([
                new DeliveryPosition(Uuid::randomHex(), $lineItem, 1, $price, new DeliveryDate(new \DateTime(), new \DateTime())),
            ]),
            new DeliveryDate(new \DateTime(), new \DateTime()),
            $shippingMethod,
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER,
        );

        $costs = new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection());
        $quantityPriceCalculatorMock = $this->createMock(QuantityPriceCalculator::class);
        $quantityPriceCalculatorMock
            ->expects($this->once())
            ->method('calculate')
            ->willReturn($costs);

        $deliveryCalculator = $this->createRealDeliveryCalculator($quantityPriceCalculatorMock);

        $deliveryCalculator->calculate(new CartDataCollection(), new Cart('test'), new DeliveryCollection([$delivery]), $context);

        // the calculator stored the computed free-shipping costs on the real delivery
        static::assertSame($costs, $delivery->getShippingCosts());
    }

    public function testCalculateWithoutShippingCostsAddsBlockedShippingMethodError(): void
    {
        $shippingMethodId = Uuid::randomHex();
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId($shippingMethodId);
        $shippingMethod->setTranslated(['name' => 'Test shipping']);
        $shippingMethod->setPrices(new ShippingMethodPriceCollection());

        $lineItem = new LineItem(Uuid::randomHex(), 'product');
        $lineItem->setDeliveryInformation(
            new DeliveryInformation(
                10,
                12.0,
                false,
                null,
                $this->deliveryTime
            )
        );
        $lineItem->setPrice(new CalculatedPrice(1, 1, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $price = $lineItem->getPrice();
        static::assertNotNull($price);

        $delivery = new Delivery(
            new DeliveryPositionCollection([
                new DeliveryPosition(
                    Uuid::randomHex(),
                    $lineItem,
                    1,
                    $price,
                    new DeliveryDate(new \DateTime(), new \DateTime())
                ),
            ]),
            new DeliveryDate(new \DateTime(), new \DateTime()),
            $shippingMethod,
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $context = $this->createMock(SalesChannelContext::class);
        $context
            ->expects($this->once())
            ->method('getRuleIds')
            ->willReturn([]);

        $data = new CartDataCollection();
        $data->set(DeliveryProcessor::buildKey($shippingMethodId), $shippingMethod);

        $cart = new Cart('test');

        $quantityPriceCalculatorMock = $this->createMock(QuantityPriceCalculator::class);
        $quantityPriceCalculatorMock
            ->expects($this->never())
            ->method('calculate');

        $deliveryCalculator = $this->createRealDeliveryCalculator($quantityPriceCalculatorMock);

        $deliveryCalculator->calculate($data, $cart, new DeliveryCollection([$delivery]), $context);

        $error = $cart->getErrors()->first();

        static::assertInstanceOf(ShippingMethodBlockedError::class, $error);
        static::assertSame([
            'id' => $shippingMethodId,
            'name' => 'Test shipping',
            'reason' => 'no shipping costs found',
            'deliveryIdentifiers' => [Delivery::DEFAULT_IDENTIFIER],
        ], $error->getParameters());
    }

    public function testBlockedShippingMethodErrorsReferenceTheirDeliveries(): void
    {
        $data = new CartDataCollection();
        $shippingMethods = [];

        foreach (['First shipping', 'Second shipping'] as $name) {
            $shippingMethod = new ShippingMethodEntity();
            $shippingMethod->setId(Uuid::randomHex());
            $shippingMethod->setTranslated(['name' => $name]);
            $shippingMethod->setPrices(new ShippingMethodPriceCollection());

            $data->set(DeliveryProcessor::buildKey($shippingMethod->getId()), $shippingMethod);
            $shippingMethods[] = $shippingMethod;
        }

        $first = $this->createDeliveryWithCartTotal($shippingMethods[0], 10.0);
        $second = $this->createDeliveryWithCartTotal($shippingMethods[1], 10.0);
        $third = $this->createDeliveryWithCartTotal($shippingMethods[0], 10.0);
        $deliveries = new DeliveryCollection([$first, $second, $third]);

        $cart = new Cart('test');
        $this->createRealDeliveryCalculator()->calculate($data, $cart, $deliveries, static::createStub(SalesChannelContext::class));

        $deliveryIdentifiers = [];
        foreach ($cart->getErrors() as $error) {
            static::assertInstanceOf(ShippingMethodBlockedError::class, $error);
            $deliveryIdentifiers[$error->getName()] = $error->getDeliveryIdentifiers();
        }

        static::assertSame([
            'First shipping' => [$first->getIdentifier(), $third->getIdentifier()],
            'Second shipping' => [$second->getIdentifier()],
        ], $deliveryIdentifiers);
    }

    public function testCalculateManualShippingCost(): void
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context
            ->expects($this->atLeastOnce())
            ->method('buildTaxRules')
            ->willReturn(new TaxRuleCollection());

        $costs = new CalculatedPrice(10.00, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection());

        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setTaxType('fixed');
        $shippingMethod->setTaxId(Uuid::randomHex());

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTime(), new \DateTime()),
            $shippingMethod,
            new ShippingLocation(new CountryEntity(), null, null),
            $costs,
            Delivery::DEFAULT_IDENTIFIER,
        );

        $quantityPriceCalculatorMock = $this->createMock(QuantityPriceCalculator::class);
        $quantityPriceCalculatorMock
            ->expects($this->once())
            ->method('calculate')
            ->willReturn($costs);

        $deliveryCalculator = $this->createRealDeliveryCalculator($quantityPriceCalculatorMock);

        $deliveryCalculator->calculate(new CartDataCollection(), new Cart('test'), new DeliveryCollection([$delivery]), $context);

        static::assertSame($costs, $delivery->getShippingCosts());
    }

    public function testPriceMatrixCartPriceRangeConvertsRangesToActiveCurrencyWhenFeatureIsEnabled(): void
    {
        Feature::withFeatureEnabled('SHIPPING_PRICE_RANGE_CURRENCY_CONVERSION', function (): void {
            $shippingCosts = $this->calculateShippingCostsForCartPriceRange();

            static::assertSame(22.0, $shippingCosts->getTotalPrice());
        });
    }

    public function testPriceMatrixCartPriceRangeKeepsLegacyComparisonWhenFeatureIsDisabled(): void
    {
        Feature::withFeatureDisabled('SHIPPING_PRICE_RANGE_CURRENCY_CONVERSION', function (): void {
            $shippingCosts = $this->calculateShippingCostsForCartPriceRange();

            static::assertSame(0.0, $shippingCosts->getTotalPrice());
        });
    }

    public function testShippingCostTaxPercentagesUseRoundedLineItemTotal(): void
    {
        $context = static::createStub(SalesChannelContext::class);
        $totalRoundingConfig = new CashRoundingConfig(2, 0.01, true);

        $context->method('getTotalRounding')->willReturn($totalRoundingConfig);

        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_AUTO);

        $lineItem1 = new LineItem(Uuid::randomHex(), 'product');
        $lineItem1->setDeliveryInformation(new DeliveryInformation(1, 1.0, false, null, $this->deliveryTime));
        $lineItem1->setPrice(new CalculatedPrice(
            0.10,
            0.10,
            new CalculatedTaxCollection([new CalculatedTax(0.016, 19, 0.10)]),
            new TaxRuleCollection()
        ));

        $lineItem2 = new LineItem(Uuid::randomHex(), 'product');
        $lineItem2->setDeliveryInformation(new DeliveryInformation(1, 1.0, false, null, $this->deliveryTime));
        $lineItem2->setPrice(new CalculatedPrice(
            0.20,
            0.20,
            new CalculatedTaxCollection([new CalculatedTax(0.013, 7, 0.20)]),
            new TaxRuleCollection()
        ));

        $price1 = $lineItem1->getPrice();
        static::assertNotNull($price1);
        $price2 = $lineItem2->getPrice();
        static::assertNotNull($price2);

        $delivery = new Delivery(
            new DeliveryPositionCollection([
                new DeliveryPosition(Uuid::randomHex(), $lineItem1, 1, $price1, new DeliveryDate(new \DateTime(), new \DateTime())),
                new DeliveryPosition(Uuid::randomHex(), $lineItem2, 1, $price2, new DeliveryDate(new \DateTime(), new \DateTime())),
            ]),
            new DeliveryDate(new \DateTime(), new \DateTime()),
            $shippingMethod,
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(5.00, 5.00, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER,
        );

        $capturedDefinition = null;
        $quantityPriceCalculatorMock = $this->createMock(QuantityPriceCalculator::class);

        $quantityPriceCalculatorMock
            ->expects($this->once())
            ->method('calculate')
            ->willReturnCallback(
                static function (QuantityPriceDefinition $definition) use (&$capturedDefinition): CalculatedPrice {
                    $capturedDefinition = $definition;

                    return new CalculatedPrice(5.00, 5.00, new CalculatedTaxCollection(), new TaxRuleCollection());
                }
            );

        $cashRoundingMock = $this->createMock(CashRounding::class);
        $cashRoundingMock
            ->expects($this->once())
            ->method('mathRound')
            ->with(
                static::callback(static fn (float $price): bool => abs($price - 0.30) < 0.01),
                $totalRoundingConfig
            )
            ->willReturn(0.30);

        $deliveryCalculator = new DeliveryCalculator(
            $quantityPriceCalculatorMock,
            new PercentageTaxRuleBuilder(),
            $cashRoundingMock,
            new PriceSelector(new TaxCalculator(), new ExtensionDispatcher(new EventDispatcher())),
        );

        $deliveryCalculator->calculate(
            new CartDataCollection(),
            new Cart('test'),
            new DeliveryCollection([$delivery]),
            $context
        );

        static::assertInstanceOf(QuantityPriceDefinition::class, $capturedDefinition);

        $taxRules = $capturedDefinition->getTaxRules();

        static::assertCount(2, $taxRules);

        $totalPercentage = 0.0;

        foreach ($taxRules as $taxRule) {
            $totalPercentage += $taxRule->getPercentage();
        }

        static::assertEqualsWithDelta(100.0, $totalPercentage, 0.001);
    }

    #[DataProvider('shippingPriceBasisProvider')]
    public function testPriceBasisDecidesWhichStoredShippingValueIsAuthoritative(?string $priceBasis, string $taxState, float $expected): void
    {
        $shippingMethod = $this->createShippingMethodWithSinglePrice(new PriceCollection([
            new Price(Defaults::CURRENCY, 10.0, 99.99, false),
        ]));

        $delivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);

        $data = new CartDataCollection();
        $data->set(DeliveryProcessor::buildKey($shippingMethod->getId()), $shippingMethod);

        $this->createRealDeliveryCalculator()->calculate(
            $data,
            new Cart('test'),
            new DeliveryCollection([$delivery]),
            $this->createPriceBasisContext($priceBasis, $taxState)
        );

        static::assertSame($expected, $delivery->getShippingCosts()->getUnitPrice());
    }

    public static function shippingPriceBasisProvider(): \Generator
    {
        yield 'legacy basis takes the stored gross shipping price' => [null, CartPrice::TAX_STATE_GROSS, 99.99];

        yield 'net basis derives the gross shipping price from the stored net' => [
            CustomerGroupEntity::PRICE_BASIS_NET, CartPrice::TAX_STATE_GROSS, 11.9,
        ];

        yield 'gross basis takes the stored gross shipping price' => [
            CustomerGroupEntity::PRICE_BASIS_GROSS, CartPrice::TAX_STATE_GROSS, 99.99,
        ];

        yield 'gross basis derives the net shipping price from the stored gross' => [
            CustomerGroupEntity::PRICE_BASIS_GROSS, CartPrice::TAX_STATE_NET, 84.03,
        ];
    }

    public function testGrossBasisChargesTheStoredGrossOfProportionalShippingOverSeveralTaxRates(): void
    {
        $shippingMethod = $this->createShippingMethodWithSinglePrice(new PriceCollection([
            new Price(Defaults::CURRENCY, 1.0, 11.9, false),
        ]));
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_AUTO);

        $delivery = $this->createDeliveryWithMixedRatePositions($shippingMethod, standardRateTotal: 100.0, reducedRateTotal: 100.0);

        $data = new CartDataCollection();
        $data->set(DeliveryProcessor::buildKey($shippingMethod->getId()), $shippingMethod);

        $this->createRealDeliveryCalculator()->calculate(
            $data,
            new Cart('test'),
            new DeliveryCollection([$delivery]),
            $this->createPriceBasisContext(CustomerGroupEntity::PRICE_BASIS_GROSS, CartPrice::TAX_STATE_NET)
        );

        $costs = $delivery->getShippingCosts();
        static::assertEqualsWithDelta(11.9, $costs->getTotalPrice() + $costs->getCalculatedTaxes()->getAmount(), 0.000001);
    }

    public function testNetBasisKeepsTheStoredNetOfProportionalShippingOverSeveralTaxRates(): void
    {
        $shippingMethod = $this->createShippingMethodWithSinglePrice(new PriceCollection([
            new Price(Defaults::CURRENCY, 10.0, 1.0, false),
        ]));
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_AUTO);

        $delivery = $this->createDeliveryWithMixedRatePositions($shippingMethod, standardRateTotal: 119.0, reducedRateTotal: 107.0);

        $data = new CartDataCollection();
        $data->set(DeliveryProcessor::buildKey($shippingMethod->getId()), $shippingMethod);

        $this->createRealDeliveryCalculator()->calculate(
            $data,
            new Cart('test'),
            new DeliveryCollection([$delivery]),
            $this->createPriceBasisContext(CustomerGroupEntity::PRICE_BASIS_NET, CartPrice::TAX_STATE_GROSS)
        );

        $costs = $delivery->getShippingCosts();
        static::assertEqualsWithDelta(10.0, $costs->getTotalPrice() - $costs->getCalculatedTaxes()->getAmount(), 0.000001);
    }

    public function testAlreadyCalculatedShippingCostsAreNotGrossedUpAgainUnderNetBasis(): void
    {
        $shippingMethod = $this->createShippingMethodWithSinglePrice(new PriceCollection([
            new Price(Defaults::CURRENCY, 10.0, 99.99, false),
        ]));

        $delivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $delivery->setShippingCosts(new CalculatedPrice(11.9, 11.9, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $data = new CartDataCollection();
        $data->set(DeliveryProcessor::buildKey($shippingMethod->getId()), $shippingMethod);

        $this->createRealDeliveryCalculator()->calculate(
            $data,
            new Cart('test'),
            new DeliveryCollection([$delivery]),
            $this->createPriceBasisContext(CustomerGroupEntity::PRICE_BASIS_NET)
        );

        static::assertSame(11.9, $delivery->getShippingCosts()->getUnitPrice());
    }

    public function testManualShippingCostsAreTakenAsAnAlreadyCalculatedTotal(): void
    {
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId(Uuid::randomHex());
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_FIXED);
        $shippingMethod->setTaxId(Uuid::randomHex());

        $delivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);

        $cart = new Cart('test');
        $cart->addExtension(
            DeliveryProcessor::MANUAL_SHIPPING_COSTS,
            new CalculatedPrice(23.8, 23.8, new CalculatedTaxCollection(), new TaxRuleCollection())
        );

        $this->createRealDeliveryCalculator()->calculate(
            new CartDataCollection(),
            $cart,
            new DeliveryCollection([$delivery]),
            $this->createPriceBasisContext(CustomerGroupEntity::PRICE_BASIS_NET)
        );

        static::assertSame(23.8, $delivery->getShippingCosts()->getUnitPrice());
        static::assertSame(3.8, $delivery->getShippingCosts()->getCalculatedTaxes()->getAmount());
    }

    public function testShippingPriceStoredInTheContextCurrencyIsNotConvertedAgain(): void
    {
        $currencyId = Uuid::randomHex();

        $shippingMethod = $this->createShippingMethodWithSinglePrice(new PriceCollection([
            new Price($currencyId, 10.0, 20.0, false),
        ]));

        $delivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);

        $data = new CartDataCollection();
        $data->set(DeliveryProcessor::buildKey($shippingMethod->getId()), $shippingMethod);

        $this->createRealDeliveryCalculator()->calculate(
            $data,
            new Cart('test'),
            new DeliveryCollection([$delivery]),
            $this->createPriceBasisContext(null, currencyId: $currencyId, currencyFactor: 1.5)
        );

        static::assertSame(20.0, $delivery->getShippingCosts()->getUnitPrice());
    }

    public function testEveryDeliveryKeepsItsShippingCostsWhenDeliveryPricesAreNotRecalculated(): void
    {
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId(Uuid::randomHex());
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_FIXED);
        $shippingMethod->setTaxId(Uuid::randomHex());

        $primaryDelivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $primaryDelivery->setShippingCosts(new CalculatedPrice(7.0, 7.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $secondDelivery = $this->createDeliveryWithCartTotal($shippingMethod, 50.0);
        $secondDelivery->setShippingCosts(new CalculatedPrice(4.99, 4.99, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $cart = new Cart('test');
        $cart->setBehavior(new CartBehavior([CheckoutPermissions::SKIP_DELIVERY_PRICE_RECALCULATION => true]));
        $cart->addExtension(
            DeliveryProcessor::MANUAL_SHIPPING_COSTS,
            new CalculatedPrice(7.0, 7.0, new CalculatedTaxCollection(), new TaxRuleCollection())
        );

        $this->createRealDeliveryCalculator()->calculate(
            new CartDataCollection(),
            $cart,
            new DeliveryCollection([$primaryDelivery, $secondDelivery]),
            $this->createPriceBasisContext(null)
        );

        static::assertSame(7.0, $primaryDelivery->getShippingCosts()->getUnitPrice());
        static::assertSame(4.99, $secondDelivery->getShippingCosts()->getUnitPrice());
        static::assertSame(0.8, $secondDelivery->getShippingCosts()->getCalculatedTaxes()->getAmount());
    }

    public function testKeptShippingCostsAreNotConvertedToTheContextCurrencyAgain(): void
    {
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId(Uuid::randomHex());
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_FIXED);
        $shippingMethod->setTaxId(Uuid::randomHex());

        $delivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $delivery->setShippingCosts(new CalculatedPrice(4.99, 4.99, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $cart = new Cart('test');
        $cart->setBehavior(new CartBehavior([CheckoutPermissions::SKIP_DELIVERY_PRICE_RECALCULATION => true]));

        $this->createRealDeliveryCalculator()->calculate(
            new CartDataCollection(),
            $cart,
            new DeliveryCollection([$delivery]),
            $this->createPriceBasisContext(null, currencyId: Uuid::randomHex(), currencyFactor: 1.5)
        );

        static::assertSame(4.99, $delivery->getShippingCosts()->getUnitPrice());
    }

    public function testRuleBasedPriceAppliesOnlyToTheDeliveryWhoseRuleIdsContainTheRule(): void
    {
        $ruleId = Uuid::randomHex();
        $shippingMethod = $this->createShippingMethodWithRulePrice($ruleId);

        $matching = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $matching->setRuleIds([$ruleId]);
        $other = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $other->setRuleIds([]);

        $this->calculate($shippingMethod, [$matching, $other], $this->createPriceBasisContext(null, ruleIds: [$ruleId]));

        static::assertSame(2.5, $matching->getShippingCosts()->getTotalPrice());
        static::assertSame(10.0, $other->getShippingCosts()->getTotalPrice());
    }

    public function testCalculationRulePriceAppliesOnlyToTheDeliveryWhoseRuleIdsContainTheRule(): void
    {
        $calculationRuleId = Uuid::randomHex();
        $shippingMethod = $this->createShippingMethodWithCalculationRulePrice($calculationRuleId, rulePrice: 2.5, defaultPrice: 10.0);

        $matching = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $matching->setRuleIds([$calculationRuleId]);
        $other = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $other->setRuleIds([]);

        $this->calculate($shippingMethod, [$matching, $other], $this->createPriceBasisContext(null, ruleIds: [$calculationRuleId]));

        static::assertSame(2.5, $matching->getShippingCosts()->getTotalPrice());
        static::assertSame(10.0, $other->getShippingCosts()->getTotalPrice());
    }

    public function testDeliveryWithoutMatchedRuleIdsUsesTheContextRuleIds(): void
    {
        $ruleId = Uuid::randomHex();
        $shippingMethod = $this->createShippingMethodWithRulePrice($ruleId);

        $delivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);

        $this->calculate($shippingMethod, [$delivery], $this->createPriceBasisContext(null, ruleIds: [$ruleId]));

        static::assertSame(2.5, $delivery->getShippingCosts()->getTotalPrice());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testRuleBasedPriceFollowsTheContextRuleIdsWithoutTheMajorFlag(): void
    {
        $ruleId = Uuid::randomHex();
        $shippingMethod = $this->createShippingMethodWithRulePrice($ruleId);

        $matchedByDelivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $matchedByDelivery->setRuleIds([$ruleId]);
        $notMatchedByDelivery = $this->createDeliveryWithCartTotal($shippingMethod, 100.0);
        $notMatchedByDelivery->setRuleIds([]);

        $this->calculate($shippingMethod, [$matchedByDelivery, $notMatchedByDelivery], $this->createPriceBasisContext(null, ruleIds: [$ruleId]));

        static::assertSame(2.5, $matchedByDelivery->getShippingCosts()->getTotalPrice());
        static::assertSame(2.5, $notMatchedByDelivery->getShippingCosts()->getTotalPrice());
    }

    public function testCartDataHasNoShippingMethod(): void
    {
        $shippingMethodId = Uuid::randomHex();
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId($shippingMethodId);

        $lineItem = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $lineItem->setDeliveryInformation(new DeliveryInformation(1, null, false));

        $price = new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection());
        $deliveryDate = new DeliveryDate(new \DateTime(), new \DateTime());

        $delivery = new Delivery(
            new DeliveryPositionCollection([
                new DeliveryPosition(Uuid::randomHex(), $lineItem, 1, $price, $deliveryDate),
            ]),
            $deliveryDate,
            $shippingMethod,
            new ShippingLocation(new CountryEntity()),
            $price,
            Delivery::DEFAULT_IDENTIFIER,
        );

        $deliveryCalculator = $this->createRealDeliveryCalculator();

        $this->expectExceptionObject(CartException::shippingMethodNotFound($shippingMethodId));
        $deliveryCalculator->calculate(
            new CartDataCollection(),
            new Cart('test'),
            new DeliveryCollection([$delivery]),
            static::createStub(SalesChannelContext::class)
        );
    }

    public function testCartDataShippingMethodHasNoPrices(): void
    {
        $shippingMethodId = Uuid::randomHex();
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId($shippingMethodId);
        $shippingMethod->setTranslated(['name' => 'test']);

        $lineItem = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $lineItem->setDeliveryInformation(new DeliveryInformation(1, null, false));

        $price = new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection());
        $deliveryDate = new DeliveryDate(new \DateTime(), new \DateTime());

        $delivery = new Delivery(
            new DeliveryPositionCollection([
                new DeliveryPosition(Uuid::randomHex(), $lineItem, 1, $price, $deliveryDate),
            ]),
            $deliveryDate,
            $shippingMethod,
            new ShippingLocation(new CountryEntity()),
            $price,
            Delivery::DEFAULT_IDENTIFIER,
        );

        $cartData = new CartDataCollection();
        $cartData->set('shipping-method-' . $shippingMethodId, $shippingMethod);
        $cart = new Cart('test');

        $deliveryCalculator = $this->createRealDeliveryCalculator();

        $deliveryCalculator->calculate(
            $cartData,
            $cart,
            new DeliveryCollection([$delivery]),
            static::createStub(SalesChannelContext::class)
        );

        $error = $cart->getErrors()->first();
        static::assertInstanceOf(ShippingMethodBlockedError::class, $error);
        static::assertSame('Shipping method test not available. Reason: no shipping costs found', $error->getMessage());
    }

    private function createRealDeliveryCalculator(?QuantityPriceCalculator $quantityPriceCalculator = null): DeliveryCalculator
    {
        $quantityPriceCalculator ??= new QuantityPriceCalculator(
            new GrossPriceCalculator(new TaxCalculator(), new CashRounding()),
            new NetPriceCalculator(new TaxCalculator(), new CashRounding())
        );

        return new DeliveryCalculator(
            $quantityPriceCalculator,
            new PercentageTaxRuleBuilder(),
            new CashRounding(),
            new PriceSelector(new TaxCalculator(), new ExtensionDispatcher(new EventDispatcher())),
        );
    }

    /**
     * @param list<Delivery> $deliveries
     */
    private function calculate(ShippingMethodEntity $shippingMethod, array $deliveries, SalesChannelContext $context): void
    {
        $data = new CartDataCollection();
        $data->set(DeliveryProcessor::buildKey($shippingMethod->getId()), $shippingMethod);

        $deliveryCalculator = $this->createRealDeliveryCalculator($this->createQuantityPriceCalculator());

        $deliveryCalculator->calculate($data, new Cart('test'), new DeliveryCollection($deliveries), $context);
    }

    private function createShippingMethodWithRulePrice(string $ruleId): ShippingMethodEntity
    {
        $shippingMethod = $this->createShippingMethodWithPriceRanges();
        $shippingMethodId = $shippingMethod->getId();

        $rulePriceEntity = $this->createShippingMethodPrice($shippingMethodId, 0, null, 2.5);
        $rulePriceEntity->setRuleId($ruleId);

        $shippingMethod->setPrices(new ShippingMethodPriceCollection([
            $rulePriceEntity,
            $this->createShippingMethodPrice($shippingMethodId, 0, null, 10.0),
        ]));

        return $shippingMethod;
    }

    private function createShippingMethodWithCalculationRulePrice(string $calculationRuleId, float $rulePrice, float $defaultPrice): ShippingMethodEntity
    {
        $shippingMethod = $this->createShippingMethodWithPriceRanges();
        $shippingMethodId = $shippingMethod->getId();

        $calculationRulePrice = $this->createShippingMethodPrice($shippingMethodId, 0, null, $rulePrice);
        $calculationRulePrice->setCalculationRuleId($calculationRuleId);

        $shippingMethod->setPrices(new ShippingMethodPriceCollection([
            $calculationRulePrice,
            $this->createShippingMethodPrice($shippingMethodId, 0, null, $defaultPrice),
        ]));

        return $shippingMethod;
    }

    private function calculateShippingCostsForCartPriceRange(): CalculatedPrice
    {
        $shippingMethod = $this->createShippingMethodWithPriceRanges();
        $delivery = $this->createDeliveryWithCartTotal($shippingMethod, 52.0);
        $context = $this->createSalesChannelContextWithCurrencyFactor();

        $data = new CartDataCollection();
        $data->set(DeliveryProcessor::buildKey($shippingMethod->getId()), $shippingMethod);

        $deliveryCalculator = $this->createRealDeliveryCalculator($this->createQuantityPriceCalculator());

        $deliveryCalculator->calculate($data, new Cart('test'), new DeliveryCollection([$delivery]), $context);

        return $delivery->getShippingCosts();
    }

    private function createShippingMethodWithSinglePrice(PriceCollection $price): ShippingMethodEntity
    {
        $shippingMethodId = Uuid::randomHex();

        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId($shippingMethodId);
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_FIXED);
        $shippingMethod->setTaxId(Uuid::randomHex());

        $shippingMethodPrice = new ShippingMethodPriceEntity();
        $shippingMethodPrice->setId(Uuid::randomHex());
        $shippingMethodPrice->setShippingMethodId($shippingMethodId);
        $shippingMethodPrice->setCalculation(DeliveryCalculator::CALCULATION_BY_PRICE);
        $shippingMethodPrice->setCurrencyPrice($price);

        $shippingMethod->setPrices(new ShippingMethodPriceCollection([$shippingMethodPrice]));

        return $shippingMethod;
    }

    /**
     * @param array<string> $ruleIds
     */
    private function createPriceBasisContext(?string $priceBasis, string $taxState = CartPrice::TAX_STATE_GROSS, string $currencyId = Defaults::CURRENCY, float $currencyFactor = 1.0, array $ruleIds = []): SalesChannelContext
    {
        $baseContext = Context::createDefaultContext();
        $baseContext->assign(['currencyFactor' => $currencyFactor]);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getRuleIds')->willReturn($ruleIds);
        $context->method('getContext')->willReturn($baseContext);
        $context->method('getCurrencyId')->willReturn($currencyId);
        $context->method('getTaxState')->willReturn($taxState);
        $context->method('buildTaxRules')->willReturn(new TaxRuleCollection([new TaxRule(19)]));
        $context->method('getItemRounding')->willReturn(new CashRoundingConfig(2, 0.01, true));
        $context->method('getTotalRounding')->willReturn(new CashRoundingConfig(2, 0.01, true));
        $context->method('getCurrentCustomerGroup')->willReturn(
            (new CustomerGroupEntity())->assign([
                'priceBasis' => $priceBasis,
                'displayGross' => $taxState === CartPrice::TAX_STATE_GROSS,
            ])
        );

        return $context;
    }

    private function createShippingMethodWithPriceRanges(): ShippingMethodEntity
    {
        $shippingMethodId = Uuid::randomHex();

        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId($shippingMethodId);
        $shippingMethod->setTaxType(ShippingMethodEntity::TAX_TYPE_FIXED);
        $shippingMethod->setTaxId(Uuid::randomHex());
        $shippingMethod->setPrices(new ShippingMethodPriceCollection([
            $this->createShippingMethodPrice($shippingMethodId, 0, 50, 20),
            $this->createShippingMethodPrice($shippingMethodId, 50, null, 0),
        ]));

        return $shippingMethod;
    }

    private function createShippingMethodPrice(string $shippingMethodId, float $start, ?float $end, float $price): ShippingMethodPriceEntity
    {
        $shippingMethodPrice = new ShippingMethodPriceEntity();
        $shippingMethodPrice->setId(Uuid::randomHex());
        $shippingMethodPrice->setShippingMethodId($shippingMethodId);
        $shippingMethodPrice->setCalculation(DeliveryCalculator::CALCULATION_BY_PRICE);
        $shippingMethodPrice->setQuantityStart($start);
        $shippingMethodPrice->setCurrencyPrice(new PriceCollection([
            new Price(Defaults::CURRENCY, $price, $price, false),
        ]));

        if ($end !== null) {
            $shippingMethodPrice->setQuantityEnd($end);
        }

        return $shippingMethodPrice;
    }

    private function createDeliveryWithCartTotal(ShippingMethodEntity $shippingMethod, float $cartTotal): Delivery
    {
        $lineItem = new LineItem(Uuid::randomHex(), 'product');
        $lineItem->setDeliveryInformation(new DeliveryInformation(1, 1.0, false, null, $this->deliveryTime));
        $lineItem->setPrice(new CalculatedPrice($cartTotal, $cartTotal, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $price = $lineItem->getPrice();
        static::assertNotNull($price);

        return new Delivery(
            new DeliveryPositionCollection([
                new DeliveryPosition(Uuid::randomHex(), $lineItem, 1, $price, new DeliveryDate(new \DateTime(), new \DateTime())),
            ]),
            new DeliveryDate(new \DateTime(), new \DateTime()),
            $shippingMethod,
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Uuid::randomHex(),
        );
    }

    private function createDeliveryWithMixedRatePositions(ShippingMethodEntity $shippingMethod, float $standardRateTotal, float $reducedRateTotal): Delivery
    {
        $positions = new DeliveryPositionCollection();
        foreach ([[19.0, $standardRateTotal], [7.0, $reducedRateTotal]] as [$taxRate, $total]) {
            $lineItem = new LineItem(Uuid::randomHex(), 'product');
            $lineItem->setDeliveryInformation(new DeliveryInformation(1, 1.0, false, null, $this->deliveryTime));
            $lineItem->setPrice(new CalculatedPrice(
                $total,
                $total,
                new CalculatedTaxCollection([new CalculatedTax($taxRate, $taxRate, $total)]),
                new TaxRuleCollection([new TaxRule($taxRate)])
            ));

            $price = $lineItem->getPrice();
            static::assertNotNull($price);

            $positions->add(new DeliveryPosition(Uuid::randomHex(), $lineItem, 1, $price, new DeliveryDate(new \DateTime(), new \DateTime())));
        }

        return new Delivery(
            $positions,
            new DeliveryDate(new \DateTime(), new \DateTime()),
            $shippingMethod,
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER,
        );
    }

    private function createSalesChannelContextWithCurrencyFactor(): SalesChannelContext
    {
        $baseContext = Context::createDefaultContext();
        $baseContext->assign(['currencyFactor' => 1.1]);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getRuleIds')->willReturn([]);
        $context->method('getContext')->willReturn($baseContext);
        $context->method('getCurrencyId')->willReturn(Uuid::randomHex());
        $context->method('getTaxState')->willReturn(CartPrice::TAX_STATE_GROSS);
        $context->method('buildTaxRules')->willReturn(new TaxRuleCollection());

        return $context;
    }

    private function createQuantityPriceCalculator(): QuantityPriceCalculator
    {
        $quantityPriceCalculator = static::createStub(QuantityPriceCalculator::class);
        $quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static fn (QuantityPriceDefinition $definition): CalculatedPrice => new CalculatedPrice(
                $definition->getPrice(),
                $definition->getPrice(),
                new CalculatedTaxCollection(),
                new TaxRuleCollection(),
            ));

        return $quantityPriceCalculator;
    }
}
