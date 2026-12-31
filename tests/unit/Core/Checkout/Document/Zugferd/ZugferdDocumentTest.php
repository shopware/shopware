<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Zugferd;

use horstoeko\zugferd\codelists\ZugferdInvoiceType;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Document\DocumentConfigurationFactory;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\Zugferd\ZugferdDocument;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\TaxCategory;
use Shopware\Core\Checkout\DocumentV2\Template\View\TaxExemptionView;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(ZugferdDocument::class)]
class ZugferdDocumentTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testViolations(): void
    {
        $this->expectException(DocumentException::class);
        $this->expectExceptionMessageMatches('/Unable to generate document. ([0-9]+) violation\(s\) found/');

        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        (new ZugferdDocument(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3)))
            ->getContent(
                $order,
                new AmountCalculator(
                    new CashRounding(),
                    new PercentageTaxRuleBuilder(),
                    new TaxCalculator()
                )
            );
    }

    public function testWithUnsetPrice(): void
    {
        static::expectExceptionObject(DocumentException::generationError('Price can\'t be null'));

        $lineItem = new OrderLineItemEntity();
        $lineItem->setLabel('Test Item');

        (new ZugferdDocument(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3)))
            ->withProductLineItem($lineItem, '');
    }

    #[DoesNotPerformAssertions]
    public function testWithNegativePriceDoesNotThrow(): void
    {
        (new ZugferdDocument(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3)))
            ->withProductLineItem($this->createNegativePriceLineItem(), '');
    }

    public function testPaidAmountAboveNonNegativeOrderTotalThrows(): void
    {
        static::expectExceptionObject(DocumentException::generationError('Paid amount is greater than order total amount.'));

        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_NET);
        $order->setAmountTotal(107.10);
        $order->setAmountNet(90.0);

        $document = new ZugferdDocument(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3));
        $document->withPaidAmount(500.0);

        $document->getContent($order, new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator()));
    }

    public function testChargesKeepTheSignOfEachTaxRate(): void
    {
        $document = $this->createDocument();

        $shippingCosts = new CalculatedPrice(8.0, 8.0, new CalculatedTaxCollection([
            new CalculatedTax(1.9, 19.0, 10.0),
            new CalculatedTax(-0.14, 7.0, -2.0),
        ]), new TaxRuleCollection());
        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setShippingCosts($shippingCosts);

        $discount = new OrderLineItemEntity();
        $discount->setLabel('Credit');
        $discount->setTotalPrice(-20.0);
        $discount->setPrice(new CalculatedPrice(-20.0, -20.0, new CalculatedTaxCollection([
            new CalculatedTax(-4.75, 19.0, -25.0),
            new CalculatedTax(0.35, 7.0, 5.0),
        ]), new TaxRuleCollection()));

        $document->withDelivery(new OrderDeliveryCollection([$delivery]));
        $document->withDiscountItem($discount);

        $amounts = [];
        foreach ($this->getDom($document)->getElementsByTagName('SpecifiedTradeAllowanceCharge') as $allowanceCharge) {
            $amounts[] = self::nodeValue($allowanceCharge, 'ActualAmount');
        }

        static::assertSame(['10.00', '-2.00', '25.00', '-5.00'], $amounts);
        $summation = $this->getDom($document)->getElementsByTagName('SpecifiedTradeSettlementHeaderMonetarySummation')->item(0);
        static::assertSame('8.00', self::nodeValue($summation, 'ChargeTotalAmount'));
        static::assertSame('20.00', self::nodeValue($summation, 'AllowanceTotalAmount'));
    }

    #[DataProvider('negativeUnitPriceProvider')]
    public function testWithProductLineItemNormalizesNegativeUnitPriceIntoQuantity(
        float $totalPrice,
        int $quantity,
        string $expectedChargeAmount,
        string $expectedQuantity,
        string $expectedLineTotal,
    ): void {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setLabel('Goodwill');
        $lineItem->setUnitPrice($totalPrice / $quantity);
        $lineItem->setTotalPrice($totalPrice);
        $lineItem->setPosition(1);
        $lineItem->setQuantity($quantity);
        $lineItem->setPrice(new CalculatedPrice(
            $totalPrice / $quantity,
            $totalPrice,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            $quantity
        ));

        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        (new ZugferdDocument($builder))
            ->withProductLineItem($lineItem, '');

        $xml = $builder->getContent();

        static::assertStringContainsString("ChargeAmount>$expectedChargeAmount<", $xml);
        static::assertStringContainsString("BilledQuantity unitCode=\"H87\">$expectedQuantity<", $xml);
        static::assertStringContainsString("LineTotalAmount>$expectedLineTotal<", $xml);
    }

    public static function negativeUnitPriceProvider(): \Generator
    {
        yield 'negative total with positive quantity' => [
            'totalPrice' => -10.0,
            'quantity' => 2,
            'expectedChargeAmount' => '5.0000',
            'expectedQuantity' => '-2.00',
            'expectedLineTotal' => '-10.00',
        ];

        yield 'positive total with negative quantity' => [
            'totalPrice' => 10.0,
            'quantity' => -2,
            'expectedChargeAmount' => '5.0000',
            'expectedQuantity' => '2.00',
            'expectedLineTotal' => '10.00',
        ];
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('dataProviderDifferentType')]
    public function testDifferentTaxCalculationType(string $calculationType, bool $isGross, array $expected): void
    {
        $taxStatus = $isGross ? CartPrice::TAX_STATE_GROSS : CartPrice::TAX_STATE_NET;
        $itemRounding = new CashRoundingConfig(2, .01, false);

        $order = new OrderEntity();
        $order->setTaxCalculationType($calculationType);
        $order->setItemRounding($itemRounding);
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));
        $order->setTaxStatus($taxStatus);

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), $isGross);

        $lineItemGross = [1.87, 4.5, 2.42, 4.74, 1.93, 2.6, 4.21, 10.7];
        $lineItems = [
            $this->createOrderLineItem($lineItemGross[0], 19.0, $isGross, 1),
            $this->createOrderLineItem($lineItemGross[1], 19.0, $isGross, 2),
            $this->createOrderLineItem($lineItemGross[2], 19.0, $isGross, 3),
            $this->createOrderLineItem($lineItemGross[3], 19.0, $isGross, 4),
            $this->createOrderLineItem($lineItemGross[4], 19.0, $isGross, 5),
            $this->createOrderLineItem($lineItemGross[5], 19.0, $isGross, 6),
            $this->createOrderLineItem($lineItemGross[6], 19.0, $isGross, 7),
            $this->createOrderLineItem($lineItemGross[7], 7.0, $isGross, 8),
        ];
        foreach ($lineItems as $lineItem) {
            $document->withProductLineItem($lineItem, '');
        }

        $discountGross = [-1.4, -1.34, 5.2, 2.4, -0.7, -0.2];
        $discounts = [
            $this->createOrderLineItem($discountGross[0], 19.0, $isGross),
            $this->createOrderLineItem($discountGross[1], 19.0, $isGross),
            $this->createOrderLineItem($discountGross[2], 19.0, $isGross),
            $this->createOrderLineItem($discountGross[3], 19.0, $isGross),
            $this->createOrderLineItem($discountGross[4], 19.0, $isGross),
            $this->createOrderLineItem($discountGross[5], 7.0, $isGross),
        ];
        foreach ($discounts as $discount) {
            $document->withDiscountItem($discount);
        }

        $deliveryGross = [20.33, 15.44, 10.28, 5.0];
        $deliveries = new OrderDeliveryCollection([
            $this->createOrderDeliveryItem($deliveryGross[0], 19.0, $isGross),
            $this->createOrderDeliveryItem($deliveryGross[1], 19.0, $isGross),
            $this->createOrderDeliveryItem($deliveryGross[2], 19.0, $isGross),
            $this->createOrderDeliveryItem($deliveryGross[3], 7.0, $isGross),
        ]);
        $document->withDelivery($deliveries);

        $document->withInvoiceReference('1001', new \DateTimeImmutable('2024-01-01'));

        $document
            ->withDocumentInformation(
                (new \DateTime('2024-01-03'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                '1002',
                'EUR',
                ZugferdInvoiceType::CORRECTION,
            )
            ->withDocumentSupplyChainEvent(new \DateTime('2024-01-02'));

        $calculator = new AmountCalculator(
            new CashRounding(),
            new PercentageTaxRuleBuilder(),
            new TaxCalculator()
        );

        $prices = new PriceCollection(array_filter([
            ...array_map(static fn (OrderLineItemEntity $item): ?CalculatedPrice => $item->getPrice(), [...$lineItems, ...$discounts]),
            ...array_values($deliveries->map(static fn (OrderDeliveryEntity $delivery): CalculatedPrice => $delivery->getShippingCosts())),
        ]));
        $taxes = $calculator->calculateTaxes($prices, $calculationType, $taxStatus, $itemRounding);
        $positionTotal = round(array_sum($lineItemGross) + array_sum($discountGross) + array_sum($deliveryGross), 2);

        if ($isGross) {
            $order->setAmountTotal($positionTotal);
            $order->setAmountNet(round($positionTotal - $taxes->getAmount(), 2));
        } else {
            $order->setAmountTotal(round($positionTotal + $taxes->getAmount(), 2));
            $order->setAmountNet($positionTotal);
        }

        $document->withPaidAmount((float) $expected[6]);
        $document->withTaxes(new CartPrice(
            $order->getAmountNet(),
            $order->getAmountTotal(),
            $order->getAmountTotal(),
            $taxes,
            new TaxRuleCollection(),
            $taxStatus,
        ));

        $this->validateDocument($document->getDomContent($order, $calculator), $expected);
    }

    /**
     * @return array<array{0: string, 1: bool, 2: string[]}>
     */
    public static function dataProviderDifferentType(): array
    {
        return [
            'Gross horizontal' => [
                SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL,
                true,
                ['28.70', '49.75', '3.09', '75.36', '12.62', '87.98', '45.26', '42.72'],
            ],
            'Gross vertical' => [
                SalesChannelDefinition::CALCULATION_TYPE_VERTICAL,
                true,
                ['28.70', '49.79', '3.09', '75.40', '12.58', '87.98', '45.26', '42.72'],
            ],
            'Net horizontal' => [
                SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL,
                false,
                ['32.97', '58.65', '3.64', '87.98', '14.87', '102.85', '45.26', '57.59'],
            ],
            'Net vertical' => [
                SalesChannelDefinition::CALCULATION_TYPE_VERTICAL,
                false,
                ['32.97', '58.65', '3.64', '87.98', '14.86', '102.84', '45.26', '57.58'],
            ],
        ];
    }

    /**
     * @param list<float> $lineItemGross
     * @param list<array{string, string, string, string}> $expectedAllowanceCharges
     * @param array{string, string, string, string, string, string} $expectedSummation
     * @param list<float> $unmappedGross
     */
    #[DataProvider('roundingDifferenceProvider')]
    public function testRoundingDifferenceOfAVerticalTaxCalculationIsBookedAsAllowanceOrCharge(
        string $calculationType,
        array $lineItemGross,
        array $expectedAllowanceCharges,
        array $expectedSummation,
        array $unmappedGross = [],
    ): void {
        $itemRounding = new CashRoundingConfig(2, .01, false);
        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $document = $this->createDocument(isGross: true);

        $prices = new PriceCollection();
        foreach ([...$lineItemGross, ...$unmappedGross] as $index => $gross) {
            $lineItem = $this->createOrderLineItem($gross, 7.0, true, $index + 1);
            if ($index < \count($lineItemGross)) {
                $document->withProductLineItem($lineItem, '');
            }
            $price = $lineItem->getPrice();
            static::assertNotNull($price);
            $prices->add($price);
        }

        $taxes = $calculator->calculateTaxes($prices, $calculationType, CartPrice::TAX_STATE_GROSS, $itemRounding);
        $total = $prices->getTotalPriceAmount();
        $net = round($total - $taxes->getAmount(), 2);
        $document->withTaxes(new CartPrice($net, $total, $total, $taxes, new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        $order = new OrderEntity();
        $order->setTaxCalculationType($calculationType);
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setItemRounding($itemRounding);
        $order->setTotalRounding($itemRounding);
        $order->setAmountTotal($total);
        $order->setAmountNet($net);

        $dom = $document->getDomContent($order, $calculator);

        $allowanceCharges = [];
        foreach ($dom->getElementsByTagName('SpecifiedTradeAllowanceCharge') as $allowanceCharge) {
            $allowanceCharges[] = [
                self::nodeValue($allowanceCharge, 'Indicator'),
                self::nodeValue($allowanceCharge, 'ActualAmount'),
                self::nodeValue($allowanceCharge, 'Reason'),
                self::nodeValue($allowanceCharge, 'RateApplicablePercent'),
            ];
        }
        static::assertSame($expectedAllowanceCharges, $allowanceCharges);

        $settlement = $dom->getElementsByTagName('ApplicableHeaderTradeSettlement')->item(0);
        static::assertInstanceOf(\DOMElement::class, $settlement);
        $taxBreakdown = $settlement->getElementsByTagName('ApplicableTradeTax')->item(0);
        static::assertSame($expectedSummation[3], self::nodeValue($taxBreakdown, 'BasisAmount'));

        $summation = $settlement->getElementsByTagName('SpecifiedTradeSettlementHeaderMonetarySummation')->item(0);
        static::assertSame($expectedSummation, [
            self::nodeValue($summation, 'LineTotalAmount'),
            self::nodeValue($summation, 'ChargeTotalAmount'),
            self::nodeValue($summation, 'AllowanceTotalAmount'),
            self::nodeValue($summation, 'TaxBasisTotalAmount'),
            self::nodeValue($summation, 'RoundingAmount'),
            self::nodeValue($summation, 'GrandTotalAmount'),
        ]);
    }

    public static function roundingDifferenceProvider(): \Generator
    {
        yield 'vertical net above the sum of the lines adds a charge' => [
            SalesChannelDefinition::CALCULATION_TYPE_VERTICAL,
            [27.60, 56.20],
            [['true', '0.01', 'Rounding difference', '7.00']],
            ['78.31', '0.01', '0.00', '78.32', '0.00', '83.80'],
        ];

        yield 'vertical net below the sum of the lines adds an allowance' => [
            SalesChannelDefinition::CALCULATION_TYPE_VERTICAL,
            [10.00, 20.04],
            [['false', '0.01', 'Rounding difference', '7.00']],
            ['28.08', '0.00', '0.01', '28.07', '0.00', '30.04'],
        ];

        yield 'cancellation of a vertical order adds an allowance for the inverted cent' => [
            SalesChannelDefinition::CALCULATION_TYPE_VERTICAL,
            [-27.60, -56.20],
            [['false', '0.01', 'Rounding difference', '7.00']],
            ['-78.31', '0.00', '0.01', '-78.32', '0.00', '-83.80'],
        ];

        yield 'a gap rounding cannot explain stays in the rounding amount' => [
            SalesChannelDefinition::CALCULATION_TYPE_VERTICAL,
            [27.60, 56.20],
            [],
            ['78.31', '0.00', '0.00', '125.05', '46.74', '133.80'],
            [50.00],
        ];

        yield 'horizontal calculation has no rounding difference' => [
            SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL,
            [27.60, 56.20],
            [],
            ['78.31', '0.00', '0.00', '78.31', '0.00', '83.80'],
        ];
    }

    /**
     * @param array{string, string, string, string, string, string, string} $expectedSummation
     */
    #[DataProvider('negativeLineTotalProvider')]
    public function testNegativeLineTotalKeepsItsSignOnANonNegativeOrder(string $calculationType, float $shippingGross, array $expectedSummation): void
    {
        $itemRounding = new CashRoundingConfig(2, .01, true);
        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $document = $this->createDocument(isGross: true);

        $prices = new PriceCollection();
        foreach ([11.90, -17.85] as $index => $gross) {
            $lineItem = $this->createOrderLineItem($gross, 19.0, true, $index + 1);
            $document->withProductLineItem($lineItem, '');
            $price = $lineItem->getPrice();
            static::assertNotNull($price);
            $prices->add($price);
        }

        $delivery = $this->createOrderDeliveryItem($shippingGross, 19.0, true);
        $document->withDelivery(new OrderDeliveryCollection([$delivery]));
        $prices->add($delivery->getShippingCosts());

        $taxes = $calculator->calculateTaxes($prices, $calculationType, CartPrice::TAX_STATE_GROSS, $itemRounding);
        $total = round($prices->getTotalPriceAmount(), 2);
        $net = round($total - $taxes->getAmount(), 2);
        $document->withTaxes(new CartPrice($net, $total, $total, $taxes, new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        $order = new OrderEntity();
        $order->setTaxCalculationType($calculationType);
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setItemRounding($itemRounding);
        $order->setTotalRounding($itemRounding);
        $order->setAmountTotal($total);
        $order->setAmountNet($net);

        $dom = $document->getDomContent($order, $calculator);
        $summation = $dom->getElementsByTagName('SpecifiedTradeSettlementHeaderMonetarySummation')->item(0);

        static::assertSame($expectedSummation, [
            self::nodeValue($summation, 'LineTotalAmount'),
            self::nodeValue($summation, 'ChargeTotalAmount'),
            self::nodeValue($summation, 'AllowanceTotalAmount'),
            self::nodeValue($summation, 'TaxBasisTotalAmount'),
            self::nodeValue($summation, 'TaxTotalAmount'),
            self::nodeValue($summation, 'RoundingAmount'),
            self::nodeValue($summation, 'GrandTotalAmount'),
        ]);
    }

    public static function negativeLineTotalProvider(): \Generator
    {
        yield 'horizontal calculation with a positive total' => [
            SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL,
            23.80,
            ['-5.00', '20.00', '0.00', '15.00', '2.85', '0.00', '17.85'],
        ];

        yield 'vertical calculation with a positive total' => [
            SalesChannelDefinition::CALCULATION_TYPE_VERTICAL,
            23.80,
            ['-5.00', '20.00', '0.00', '15.00', '2.85', '0.00', '17.85'],
        ];

        yield 'shipping costs that offset the lines to a total of zero' => [
            SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL,
            5.95,
            ['-5.00', '5.00', '0.00', '0.00', '0.00', '0.00', '0.00'],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith([11.03, 11.05, ['9.27', '1.76', '11.03', '0.02', '11.05']])]
    #[TestWith([-11.03, -11.05, ['-9.27', '-1.76', '-11.03', '-0.02', '-11.05']])]
    #[TestWith([11.07, 11.05, ['9.30', '1.77', '11.07', '-0.02', '11.05']])]
    #[TestWith([11.03, 11.05, ['9.27', '1.76', '11.03', '0.02', '0.00'], 11.05])]
    #[TestWith([10.055, 10.06, ['8.45', '1.61', '10.06', '0.00', '10.06'], 0.0, 3, .01])]
    #[TestWith([-10.055, -10.06, ['-8.45', '-1.61', '-10.06', '0.00', '-10.06'], 0.0, 3, .01])]
    #[TestWith([11.025, 11.05, ['9.27', '1.76', '11.03', '0.02', '11.05'], 0.0, 3, .05])]
    #[TestWith([10.105, 10.10, ['8.49', '1.61', '10.10', '0.00', '10.10'], 0.0, 3, .05])]
    #[TestWith([10.053, 10.05, ['8.45', '1.61', '10.06', '-0.01', '10.05'], 0.0, 3, .01])]
    public function testCashRoundingDifferenceIsWrittenAsRoundingAmount(float $gross, float $total, array $expected, float $paid = 0.0, int $itemDecimals = 2, float $totalInterval = .05): void
    {
        $itemRounding = new CashRoundingConfig($itemDecimals, .01, true);
        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $document = $this->createDocument(isGross: true);

        $document->withPaidAmount($paid);

        $lineItem = $this->createOrderLineItem($gross, 19.0, true, 1);
        $price = $lineItem->getPrice();
        static::assertNotNull($price);
        $price->getCalculatedTaxes()->first()?->setTax(round($gross - $gross / 1.19, $itemDecimals));
        $document->withProductLineItem($lineItem, '');

        $taxes = $calculator->calculateTaxes(new PriceCollection([$price]), SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL, CartPrice::TAX_STATE_GROSS, $itemRounding);
        $net = round($gross - $taxes->getAmount(), $itemDecimals);
        $document->withTaxes(new CartPrice($net, $total, $gross, $taxes, new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS, $gross));

        $order = new OrderEntity();
        $order->setTaxCalculationType(SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL);
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setItemRounding($itemRounding);
        $order->setTotalRounding(new CashRoundingConfig(2, $totalInterval, true));
        $order->setAmountTotal($total);
        $order->setAmountNet($net);

        $dom = $document->getDomContent($order, $calculator);
        $summation = $dom->getElementsByTagName('SpecifiedTradeSettlementHeaderMonetarySummation')->item(0);

        static::assertSame($expected, [
            self::nodeValue($summation, 'TaxBasisTotalAmount'),
            self::nodeValue($summation, 'TaxTotalAmount'),
            self::nodeValue($summation, 'GrandTotalAmount'),
            self::nodeValue($summation, 'RoundingAmount'),
            self::nodeValue($summation, 'DuePayableAmount'),
        ]);
    }

    public function testWithDocumentInformation(): void
    {
        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), true);
        $document->withDocumentInformation('2024-01-03', '1002', 'EUR', ZugferdInvoiceType::CORRECTION);

        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $dom = $document->getDomContent($order, $calculator);

        $general = $dom->getElementsByTagName('ExchangedDocument')->item(0);

        static::assertNotNull($general);
        static::assertSame('1002', $general->getElementsByTagName('ID')->item(0)?->nodeValue);
        static::assertSame(ZugferdInvoiceType::CORRECTION, $general->getElementsByTagName('TypeCode')->item(0)?->nodeValue);
        static::assertSame('20240103', \trim($general->getElementsByTagName('IssueDateTime')->item(0)->nodeValue ?? ''));
    }

    #[DataProvider('buyerNameProvider')]
    public function testWithBuyerInformationBuildsTheBuyerName(string $firstName, string $lastName, ?string $company, string $expected): void
    {
        $customer = new OrderCustomerEntity();
        $customer->setFirstName($firstName);
        $customer->setLastName($lastName);
        $customer->setCompany($company);
        $customer->setCustomerNumber('10001');
        $customer->setEmail('buyer@example.com');

        $country = new CountryEntity();
        $country->setIso('DE');

        $address = new OrderAddressEntity();
        $address->setStreet('Ebbinghoff 10');
        $address->setZipcode('48624');
        $address->setCity('Schöppingen');
        $address->setCountry($country);

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), true);
        $document->withBuyerInformation($customer, $address);

        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $buyer = $document->getDomContent($order, $calculator)->getElementsByTagName('BuyerTradeParty')->item(0);

        static::assertNotNull($buyer);
        static::assertSame($expected, $buyer->getElementsByTagName('Name')->item(0)?->nodeValue);
    }

    /**
     * @return iterable<string, array{string, string, string|null, string}>
     */
    public static function buyerNameProvider(): iterable
    {
        yield 'person name without a company' => ['Ada', 'Lovelace', null, 'Ada Lovelace'];
        yield 'the company is appended to a person name' => ['Ada', 'Lovelace', 'Acme GmbH', 'Ada Lovelace - Acme GmbH'];
        yield 'a company already carried by the name is not repeated' => ['', 'Acme GmbH', 'Acme GmbH', 'Acme GmbH'];
        yield 'no contact person falls back to the company' => ['', '', 'Acme GmbH', 'Acme GmbH'];
        yield 'a blank company is ignored' => ['Ada', 'Lovelace', '   ', 'Ada Lovelace'];
    }

    public function testWithDocumentSupplyChainEvent(): void
    {
        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), true);
        $document->withDocumentSupplyChainEvent(new \DateTime('2024-01-02'));

        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $dom = $document->getDomContent($order, $calculator);

        $occurrenceDateTime = $dom->getElementsByTagName('ActualDeliverySupplyChainEvent')->item(0)
            ?->getElementsByTagName('OccurrenceDateTime')->item(0);

        static::assertNotNull($occurrenceDateTime);
        static::assertSame('20240102', \trim($occurrenceDateTime->getElementsByTagName('DateTimeString')->item(0)->nodeValue ?? ''));
    }

    public function testWithDeliverySkipsZeroAmountAllowanceCharge(): void
    {
        $dom = $this->createDeliveryDocumentDom(0.0, ZugferdInvoiceType::INVOICE);

        static::assertSame(0, $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->length);
    }

    public function testWithDeliveryAddsChargeNodeForPositiveInvoiceShippingCosts(): void
    {
        $dom = $this->createDeliveryDocumentDom(10.0, ZugferdInvoiceType::INVOICE);

        static::assertSame(1, $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->length);

        $allowanceCharge = $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->item(0);
        static::assertNotNull($allowanceCharge);
        static::assertSame('true', $allowanceCharge->getElementsByTagName('Indicator')->item(0)?->nodeValue);
        static::assertSame('10.00', $allowanceCharge->getElementsByTagName('ActualAmount')->item(0)?->nodeValue);
        static::assertSame('DL', $allowanceCharge->getElementsByTagName('ReasonCode')->item(0)?->nodeValue);
        static::assertSame('Delivery', $allowanceCharge->getElementsByTagName('Reason')->item(0)?->nodeValue);
    }

    /**
     * @param list<string> $expectedAmounts
     */
    #[TestWith([-4.99, ['4.19', '-4.19'], '0.00'])]
    #[TestWith([-2.0, ['4.19', '-1.68'], '2.51'])]
    public function testShippingDiscountOnAnInvoiceIsWrittenAsNegativeDeliveryCharge(float $discount, array $expectedAmounts, string $expectedChargeTotal): void
    {
        $document = $this->createDocument(isGross: true);
        $document->withDelivery(new OrderDeliveryCollection([
            $this->createOrderDeliveryItem(4.99, 19.0, true),
            $this->createOrderDeliveryItem($discount, 19.0, true),
        ]));

        $dom = $this->getDom($document);

        $amounts = [];
        foreach ($dom->getElementsByTagName('SpecifiedTradeAllowanceCharge') as $allowanceCharge) {
            static::assertSame('true', self::nodeValue($allowanceCharge, 'Indicator'));
            $amounts[] = self::nodeValue($allowanceCharge, 'ActualAmount');
        }

        static::assertSame($expectedAmounts, $amounts);
        $summation = $dom->getElementsByTagName('SpecifiedTradeSettlementHeaderMonetarySummation')->item(0);
        static::assertSame($expectedChargeTotal, self::nodeValue($summation, 'ChargeTotalAmount'));
    }

    public function testWithDeliveryAddsChargeNodeForPositiveCorrectionShippingCosts(): void
    {
        $dom = $this->createDeliveryDocumentDom(10.0, ZugferdInvoiceType::CORRECTION);

        static::assertSame(1, $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->length);

        $allowanceCharge = $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->item(0);
        static::assertNotNull($allowanceCharge);
        static::assertSame('true', $allowanceCharge->getElementsByTagName('Indicator')->item(0)?->nodeValue);
        static::assertSame('10.00', $allowanceCharge->getElementsByTagName('ActualAmount')->item(0)?->nodeValue);
        static::assertSame('DAM', $allowanceCharge->getElementsByTagName('ReasonCode')->item(0)?->nodeValue);
        static::assertSame('Return handling', $allowanceCharge->getElementsByTagName('Reason')->item(0)?->nodeValue);
    }

    public function testWithDeliveryAddsAllowanceNodeForNegativeCorrectionShippingCosts(): void
    {
        $dom = $this->createDeliveryDocumentDom(-10.0, ZugferdInvoiceType::CORRECTION);

        static::assertSame(1, $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->length);

        $allowanceCharge = $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->item(0);
        static::assertNotNull($allowanceCharge);
        static::assertSame('false', $allowanceCharge->getElementsByTagName('Indicator')->item(0)?->nodeValue);
        static::assertSame('10.00', $allowanceCharge->getElementsByTagName('ActualAmount')->item(0)?->nodeValue);
        static::assertSame('95', $allowanceCharge->getElementsByTagName('ReasonCode')->item(0)?->nodeValue);
        static::assertSame('Delivery refund', $allowanceCharge->getElementsByTagName('Reason')->item(0)?->nodeValue);
    }

    public function testWithDiscountItemAddsAllowanceForTaxFreeOrder(): void
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_FREE);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $discount = new OrderLineItemEntity();
        $discount->setId(Uuid::randomHex());
        $discount->setLabel('Summer sale');
        $discount->setQuantity(1);
        $discount->setPosition(1);
        $discount->setPayload(['value' => 10.0]);
        $discount->setUnitPrice(-10.0);
        $discount->setTotalPrice(-10.0);
        $discount->setPrice(new CalculatedPrice(
            -10.0,
            -10.0,
            new CalculatedTaxCollection([]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), false);
        $document->withDiscountItem($discount);

        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $dom = $document->getDomContent($order, $calculator);

        static::assertSame(1, $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->length);

        $allowanceCharge = $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->item(0);
        static::assertNotNull($allowanceCharge);

        static::assertSame('false', $allowanceCharge->getElementsByTagName('Indicator')->item(0)?->nodeValue);
        static::assertSame('10.00', $allowanceCharge->getElementsByTagName('ActualAmount')->item(0)?->nodeValue);
        static::assertSame('95', $allowanceCharge->getElementsByTagName('ReasonCode')->item(0)?->nodeValue);
        static::assertSame('Summer sale', $allowanceCharge->getElementsByTagName('Reason')->item(0)?->nodeValue);
        static::assertSame('Z', $allowanceCharge->getElementsByTagName('CategoryCode')->item(0)?->nodeValue);
        static::assertSame('10.00', $dom->getElementsByTagName('AllowanceTotalAmount')->item(0)?->nodeValue);

        $this->assertAllowanceChargeTotalsReconcile($dom);
    }

    public function testWithDiscountItemAddsChargeWithoutAllowanceReasonCodeForPositivePrice(): void
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_FREE);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $discount = new OrderLineItemEntity();
        $discount->setId(Uuid::randomHex());
        $discount->setLabel('Summer sale');
        $discount->setQuantity(1);
        $discount->setPosition(1);
        $discount->setPayload(['value' => 10.0]);
        $discount->setUnitPrice(10.0);
        $discount->setTotalPrice(10.0);
        $discount->setPrice(new CalculatedPrice(
            10.0,
            10.0,
            new CalculatedTaxCollection([]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), false);
        $document->withDiscountItem($discount);

        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $dom = $document->getDomContent($order, $calculator);

        $allowanceCharge = $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->item(0);
        static::assertNotNull($allowanceCharge);

        static::assertSame('true', $allowanceCharge->getElementsByTagName('Indicator')->item(0)?->nodeValue);
        static::assertSame(0, $allowanceCharge->getElementsByTagName('ReasonCode')->length);
        static::assertSame('Summer sale', $allowanceCharge->getElementsByTagName('Reason')->item(0)?->nodeValue);
    }

    public function testWithDiscountItemSkipsZeroAmountAllowanceCharge(): void
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_FREE);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $discount = new OrderLineItemEntity();
        $discount->setId(Uuid::randomHex());
        $discount->setLabel('Summer sale');
        $discount->setQuantity(1);
        $discount->setPosition(1);
        $discount->setPayload(['value' => 0.0]);
        $discount->setUnitPrice(0.0);
        $discount->setTotalPrice(0.0);
        $discount->setPrice(new CalculatedPrice(
            0.0,
            0.0,
            new CalculatedTaxCollection([]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), false);
        $document->withDiscountItem($discount);

        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $dom = $document->getDomContent($order, $calculator);

        static::assertSame(0, $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->length);
    }

    public function testWithDeliveryAddsChargeForTaxFreeShippingCosts(): void
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_FREE);
        $order->setAmountTotal(10.0);
        $order->setAmountNet(10.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setUniqueIdentifier($delivery->getId());
        $delivery->setShippingCosts(new CalculatedPrice(
            10.0,
            10.0,
            new CalculatedTaxCollection([]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), false);
        $document->withDocumentInformation('2024-01-03', '1002', 'EUR', ZugferdInvoiceType::INVOICE);
        $document->withDelivery(new OrderDeliveryCollection([$delivery]));

        $calculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $dom = $document->getDomContent($order, $calculator);

        static::assertSame(1, $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->length);

        $allowanceCharge = $dom->getElementsByTagName('SpecifiedTradeAllowanceCharge')->item(0);
        static::assertNotNull($allowanceCharge);

        static::assertSame('true', $allowanceCharge->getElementsByTagName('Indicator')->item(0)?->nodeValue);
        static::assertSame('10.00', $allowanceCharge->getElementsByTagName('ActualAmount')->item(0)?->nodeValue);
        static::assertSame('DL', $allowanceCharge->getElementsByTagName('ReasonCode')->item(0)?->nodeValue);
        static::assertSame('Delivery', $allowanceCharge->getElementsByTagName('Reason')->item(0)?->nodeValue);
        static::assertSame('Z', $allowanceCharge->getElementsByTagName('CategoryCode')->item(0)?->nodeValue);
        static::assertSame('10.00', $dom->getElementsByTagName('ChargeTotalAmount')->item(0)?->nodeValue);

        $this->assertAllowanceChargeTotalsReconcile($dom);
    }

    public function testEmptyCalculatedTaxes(): void
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(100.0);
        $order->setAmountNet(100);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setLabel('Product ' . $lineItem->getId());
        $lineItem->setQuantity(1);
        $lineItem->setPosition(1);
        $lineItem->setPrice(new CalculatedPrice(
            100.0,
            100.0,
            new CalculatedTaxCollection([]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), true);
        $document->withProductLineItem($lineItem, '');
        $document->withPaidAmount(100.0);
        $document->withInvoiceReference('1001', new \DateTimeImmutable('2024-01-01'));
        $document
            ->withDocumentInformation(
                (new \DateTime('2024-01-03'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                '1002',
                'EUR',
                ZugferdInvoiceType::CORRECTION,
            )
            ->withDocumentSupplyChainEvent(new \DateTime('2024-01-02'));

        $calculator = new AmountCalculator(
            new CashRounding(),
            new PercentageTaxRuleBuilder(),
            new TaxCalculator()
        );

        $this->validateDocument($document->getDomContent($order, $calculator), ['100.00', '0.00', '0.00', '100.00', '0.00', '100.00', '100.00', '0.00']);
    }

    public function testProductEanUsesGtinScheme(): void
    {
        $product = new ProductEntity();
        $product->setProductNumber('123');
        $product->setEan('4012345001235');

        $lineItem = $this->createOrderLineItem(price: 10.0, taxRate: 7.0, isGross: false, position: 1);
        $lineItem->setProduct($product);

        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        (new ZugferdDocument($builder))->withProductLineItem($lineItem, '');

        $productIdentifier = $builder->getContentAsDomDocument()->getElementsByTagName('GlobalID')->item(0);

        static::assertInstanceOf(\DOMElement::class, $productIdentifier);
        static::assertSame('0160', $productIdentifier->getAttribute('schemeID'));
        static::assertSame('4012345001235', $productIdentifier->textContent);
    }

    #[DataProvider('basisQuantityProvider')]
    public function testBasisQuantityIsAlwaysOne(?int $purchaseUnit, string $expectedBasisQuantity): void
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(100.0);
        $order->setAmountNet(100);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $product = new ProductEntity();
        $product->setProductNumber('123');
        if ($purchaseUnit !== null) {
            $product->setPurchaseUnit($purchaseUnit);
        }

        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setProduct($product);
        $lineItem->setLabel('Product ' . $lineItem->getId());
        $lineItem->setQuantity(1);
        $lineItem->setPosition(1);
        $lineItem->setPrice(new CalculatedPrice(
            100.0,
            100.0,
            new CalculatedTaxCollection([]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), true);
        $document->withProductLineItem($lineItem, '');
        $document->withPaidAmount(100.0);

        $calculator = new AmountCalculator(
            new CashRounding(),
            new PercentageTaxRuleBuilder(),
            new TaxCalculator()
        );

        $document = $document->getDomContent($order, $calculator);

        $basisQuantity = $document
            ->getElementsByTagName('SupplyChainTradeTransaction')->item(0)
            ?->getElementsByTagName('IncludedSupplyChainTradeLineItem')->item(0)
            ?->getElementsByTagName('SpecifiedLineTradeAgreement')->item(0)
            ?->getElementsByTagName('NetPriceProductTradePrice')->item(0)
            ?->getElementsByTagName('BasisQuantity')->item(0);

        static::assertSame($expectedBasisQuantity, $basisQuantity?->nodeValue);
    }

    /**
     * @return \Generator<string, array{purchaseUnit: ?int, expectedBasisQuantity: string}>
     */
    public static function basisQuantityProvider(): \Generator
    {
        yield 'purchase unit is ignored' => [
            'purchaseUnit' => 5,
            'expectedBasisQuantity' => '1.00',
        ];
        yield 'without purchase unit' => [
            'purchaseUnit' => null,
            'expectedBasisQuantity' => '1.00',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('unitCodeProvider')]
    public function testLineUsesTheUnitCodeFromThePayload(array $payload, string $expectedCode): void
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(100.0);
        $order->setAmountNet(100);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setLabel('Product ' . $lineItem->getId());
        $lineItem->setQuantity(1);
        $lineItem->setPosition(1);
        $lineItem->setPayload($payload);
        $lineItem->setPrice(new CalculatedPrice(
            100.0,
            100.0,
            new CalculatedTaxCollection([]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), true);
        $document->withProductLineItem($lineItem, '');
        $document->withPaidAmount(100.0);

        $calculator = new AmountCalculator(
            new CashRounding(),
            new PercentageTaxRuleBuilder(),
            new TaxCalculator()
        );

        $line = $document->getDomContent($order, $calculator)
            ->getElementsByTagName('IncludedSupplyChainTradeLineItem')->item(0);

        $basisQuantity = $line?->getElementsByTagName('BasisQuantity')->item(0);
        $billedQuantity = $line?->getElementsByTagName('BilledQuantity')->item(0);

        static::assertInstanceOf(\DOMElement::class, $basisQuantity);
        static::assertInstanceOf(\DOMElement::class, $billedQuantity);
        static::assertSame($expectedCode, $basisQuantity->getAttribute('unitCode'));
        static::assertSame($expectedCode, $billedQuantity->getAttribute('unitCode'));
    }

    /**
     * @return \Generator<string, array{payload: array<string, mixed>, expectedCode: string}>
     */
    public static function unitCodeProvider(): \Generator
    {
        yield 'code stored at order time is used' => [
            'payload' => ['uneceCode' => 'KGM'],
            'expectedCode' => 'KGM',
        ];
        yield 'order placed before the code existed falls back to piece' => [
            'payload' => ['productNumber' => '123'],
            'expectedCode' => 'H87',
        ];
        yield 'product without a code falls back to piece' => [
            'payload' => ['uneceCode' => null],
            'expectedCode' => 'H87',
        ];
        yield 'code is used without a purchase unit' => [
            'payload' => ['uneceCode' => 'KGM', 'purchaseUnit' => null],
            'expectedCode' => 'KGM',
        ];
        yield 'code is used when one pack is exactly one unit' => [
            'payload' => ['uneceCode' => 'KGM', 'purchaseUnit' => 1.0],
            'expectedCode' => 'KGM',
        ];
        yield 'packed goods keep piece so the quantity still counts packs' => [
            'payload' => ['uneceCode' => 'KGM', 'purchaseUnit' => 0.5],
            'expectedCode' => 'H87',
        ];
    }

    public function testUnitPriceIsWrittenWithFourDecimals(): void
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(69.93);
        $order->setAmountNet(58.76);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setLabel('Product ' . $lineItem->getId());
        $lineItem->setQuantity(7);
        $lineItem->setPosition(1);
        $lineItem->setPrice(new CalculatedPrice(
            9.99,
            69.93,
            new CalculatedTaxCollection([new CalculatedTax(11.17, 19.0, 69.93)]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), true);
        $document->withProductLineItem($lineItem, '');
        $document->withPaidAmount(69.93);

        $calculator = new AmountCalculator(
            new CashRounding(),
            new PercentageTaxRuleBuilder(),
            new TaxCalculator()
        );

        $unitPrice = $document->getDomContent($order, $calculator)
            ->getElementsByTagName('SupplyChainTradeTransaction')->item(0)
            ?->getElementsByTagName('IncludedSupplyChainTradeLineItem')->item(0)
            ?->getElementsByTagName('SpecifiedLineTradeAgreement')->item(0)
            ?->getElementsByTagName('NetPriceProductTradePrice')->item(0)
            ?->getElementsByTagName('ChargeAmount')->item(0);

        static::assertSame('8.3943', $unitPrice?->nodeValue);
    }

    public function testWithBuyerInformationWritesTheBuyerParty(): void
    {
        $customer = new OrderCustomerEntity();
        $customer->setFirstName('Max');
        $customer->setLastName('Mustermann');
        $customer->setCompany('ACME GmbH');
        $customer->setCustomerNumber('10001');
        $customer->setEmail('max@example.com');

        $address = $this->createBillingAddress(countryIso: 'DE', stateShortCode: 'DE-NW');
        $address->setAdditionalAddressLine1('Hinterhaus');
        $address->setAdditionalAddressLine2('2. OG');

        $document = $this->createDocument();
        $document->withBuyerInformation($customer, $address);

        $buyer = $this->getDom($document)->getElementsByTagName('BuyerTradeParty')->item(0);
        static::assertNotNull($buyer);
        static::assertSame('Max Mustermann - ACME GmbH', self::nodeValue($buyer, 'Name'));
        static::assertSame('10001', self::nodeValue($buyer, 'ID'));
        static::assertSame('max@example.com', self::nodeValue($buyer, 'URIID'));
        static::assertSame('Musterstraße 1', self::nodeValue($buyer, 'LineOne'));
        static::assertSame('Hinterhaus', self::nodeValue($buyer, 'LineTwo'));
        static::assertSame('2. OG', self::nodeValue($buyer, 'LineThree'));
        static::assertSame('48149', self::nodeValue($buyer, 'PostcodeCode'));
        static::assertSame('Münster', self::nodeValue($buyer, 'CityName'));
        static::assertSame('DE', self::nodeValue($buyer, 'CountryID'));
        // the country prefix of the ISO 3166-2 state code is dropped, the country is already given
        static::assertSame('NW', self::nodeValue($buyer, 'CountrySubDivisionName'));
    }

    public function testWithBuyerInformationKeepsAStateCodeOfAnotherCountry(): void
    {
        $customer = new OrderCustomerEntity();
        $customer->setFirstName('Max');
        $customer->setLastName('Mustermann');
        $customer->setEmail('max@example.com');

        $document = $this->createDocument();
        $document->withBuyerInformation($customer, $this->createBillingAddress(countryIso: 'DE', stateShortCode: 'US-NY'));

        $buyer = $this->getDom($document)->getElementsByTagName('BuyerTradeParty')->item(0);
        static::assertNotNull($buyer);
        static::assertSame('Max Mustermann', self::nodeValue($buyer, 'Name'));
        static::assertSame('US-NY', self::nodeValue($buyer, 'CountrySubDivisionName'));
    }

    public function testWithBuyerReferenceWritesTheBuyerReference(): void
    {
        $document = $this->createDocument();
        $document->withBuyerReference('PO-4711');

        static::assertSame('PO-4711', self::nodeValue($this->getDom($document)->documentElement, 'BuyerReference'));
    }

    public function testWithSellerInformationWritesTheSellerPartyAndThePaymentTerm(): void
    {
        self::mockTime('2026-10-13 10:00:00');

        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setIso('DE');

        $documentConfig = DocumentConfigurationFactory::createConfiguration([
            'companyName' => 'Muster company SE',
            'companyStreet' => 'Musterstreet 1',
            'companyZipcode' => '12345',
            'companyCity' => 'Mustercity',
            'companyEmail' => 'billing@example.com',
            'companyPhone' => '0123456789',
            'executiveDirector' => 'Erika Musterfrau',
            'taxNumber' => '123/456/7890',
            'vatId' => 'DE123456789',
            'paymentDueDate' => '+14 days',
        ]);
        $documentConfig->setCompanyCountry($country);

        $document = $this->createDocument();
        $document->withSellerInformation($documentConfig);
        $dom = $this->getDom($document);

        $seller = $dom->getElementsByTagName('SellerTradeParty')->item(0);
        static::assertNotNull($seller);
        static::assertSame('Muster company SE', self::nodeValue($seller, 'Name'));
        static::assertSame('Musterstreet 1', self::nodeValue($seller, 'LineOne'));
        static::assertSame('12345', self::nodeValue($seller, 'PostcodeCode'));
        static::assertSame('Mustercity', self::nodeValue($seller, 'CityName'));
        static::assertSame('DE', self::nodeValue($seller, 'CountryID'));
        static::assertSame('Erika Musterfrau', self::nodeValue($seller, 'PersonName'));
        static::assertSame('0123456789', self::nodeValue($seller, 'CompleteNumber'));

        $registrations = [];
        foreach ($seller->getElementsByTagName('SpecifiedTaxRegistration') as $registration) {
            $id = $registration->getElementsByTagName('ID')->item(0);
            static::assertNotNull($id);
            $registrations[$id->getAttribute('schemeID')] = $id->nodeValue;
        }
        static::assertSame(['FC' => '123/456/7890', 'VA' => 'DE123456789'], $registrations);

        $emails = [];
        foreach ($seller->getElementsByTagName('URIID') as $uri) {
            $emails[] = $uri->nodeValue;
        }
        static::assertSame(['billing@example.com', 'billing@example.com'], $emails);

        $paymentTerm = $dom->getElementsByTagName('SpecifiedTradePaymentTerms')->item(0);
        static::assertNotNull($paymentTerm);
        static::assertSame('20261027', \trim(self::nodeValue($paymentTerm, 'DateTimeString') ?? ''));
    }

    public function testWithSellerInformationCalculatesPaymentDueDateFromDocumentDate(): void
    {
        self::mockTime('2026-12-16 10:00:00');

        $documentConfig = DocumentConfigurationFactory::createConfiguration([
            'documentDate' => '2026-12-10',
            'paymentDueDate' => '+30 days',
        ]);

        $document = $this->createDocument();
        $document->withSellerInformation($documentConfig);
        $dom = $this->getDom($document);

        $paymentTerm = $dom->getElementsByTagName('SpecifiedTradePaymentTerms')->item(0);
        static::assertNotNull($paymentTerm);
        static::assertSame('20270109', \trim(self::nodeValue($paymentTerm, 'DateTimeString') ?? ''));
    }

    public function testWithSellerInformationUsesDefaultModifierWithDocumentDate(): void
    {
        self::mockTime('2026-12-16 10:00:00');

        $documentConfig = DocumentConfigurationFactory::createConfiguration([
            'documentDate' => '2026-12-10',
        ]);

        $document = $this->createDocument();
        $document->withSellerInformation($documentConfig);
        $dom = $this->getDom($document);

        $paymentTerm = $dom->getElementsByTagName('SpecifiedTradePaymentTerms')->item(0);
        static::assertNotNull($paymentTerm);
        static::assertSame('20270109', \trim(self::nodeValue($paymentTerm, 'DateTimeString') ?? ''));
    }

    public function testWithGeneralOrderDataWritesTheInvoiceHeader(): void
    {
        $document = $this->createDocument();
        $document->withGeneralOrderData(new \DateTime('2024-01-05'), '2024-01-03', '1002', 'EUR');
        $dom = $this->getDom($document);

        $general = $dom->getElementsByTagName('ExchangedDocument')->item(0);
        static::assertNotNull($general);
        static::assertSame('1002', self::nodeValue($general, 'ID'));
        static::assertSame(ZugferdInvoiceType::INVOICE, self::nodeValue($general, 'TypeCode'));
        static::assertSame('20240103', \trim(self::nodeValue($general, 'DateTimeString') ?? ''));
        static::assertSame('EUR', self::nodeValue($dom->documentElement, 'InvoiceCurrencyCode'));

        $delivery = $dom->getElementsByTagName('ActualDeliverySupplyChainEvent')->item(0);
        static::assertNotNull($delivery);
        static::assertSame('20240105', \trim(self::nodeValue($delivery, 'DateTimeString') ?? ''));
    }

    public function testWithTaxesWritesOneBreakdownPerTaxRateOnANetBasis(): void
    {
        $taxes = new CalculatedTaxCollection([
            new CalculatedTax(15.97, 19.0, 100.0),
            new CalculatedTax(1.31, 7.0, 20.0),
        ]);
        $price = new CartPrice(102.72, 120.0, 120.0, $taxes, new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS);

        $document = $this->createDocument(isGross: true);
        $document->withTaxes($price);

        $breakdowns = [];
        foreach ($this->getDom($document)->getElementsByTagName('ApplicableTradeTax') as $tax) {
            $rate = self::nodeValue($tax, 'RateApplicablePercent');
            static::assertNotNull($rate);
            $breakdowns[$rate] = [
                self::nodeValue($tax, 'CategoryCode'),
                self::nodeValue($tax, 'BasisAmount'),
                self::nodeValue($tax, 'CalculatedAmount'),
            ];
        }

        // the basis is the gross price of the tax group minus its tax
        static::assertSame([
            '19.00' => ['S', '84.03', '15.97'],
            '7.00' => ['S', '18.69', '1.31'],
        ], $breakdowns);
    }

    public function testWithTaxesOnATaxFreeOrderWritesASingleZeroRatedBreakdown(): void
    {
        $price = new CartPrice(50.0, 50.0, 50.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_FREE);

        $document = $this->createDocument();
        $document->withTaxes($price);

        $taxes = $this->getDom($document)->getElementsByTagName('ApplicableTradeTax');
        static::assertSame(1, $taxes->length);
        $tax = $taxes->item(0);
        static::assertNotNull($tax);
        static::assertSame('Z', self::nodeValue($tax, 'CategoryCode'));
        static::assertSame('50.00', self::nodeValue($tax, 'BasisAmount'));
        static::assertSame('0.00', self::nodeValue($tax, 'CalculatedAmount'));
        static::assertSame('0.00', self::nodeValue($tax, 'RateApplicablePercent'));
    }

    public function testAnIntraCommunitySupplyStatesCategoryKOnEveryPositionAndOneExemptBreakdown(): void
    {
        $document = $this->createIntraCommunitySupplyDocument(new TaxExemptionView(TaxCategory::INTRA_COMMUNITY_SUPPLY, 'FR12345678901', $this->createShippingAddress('75001')));
        $this->addTaxFreePositions($document);
        $dom = $this->getDom($document);

        $categories = [];
        foreach ($dom->getElementsByTagName('CategoryCode') as $category) {
            $categories[] = $category->nodeValue;
        }
        // the product line, the shipping charge, the allowance and the breakdown
        static::assertSame(['K', 'K', 'K', 'K'], $categories);

        $breakdown = $dom->getElementsByTagName('ApplicableTradeTax')->item(1);
        static::assertNotNull($breakdown);
        static::assertSame('Intra-community supply', self::nodeValue($breakdown, 'ExemptionReason'));
        static::assertSame('VATEX-EU-IC', self::nodeValue($breakdown, 'ExemptionReasonCode'));
        static::assertSame('0.00', self::nodeValue($breakdown, 'RateApplicablePercent'));
        static::assertSame('0.00', self::nodeValue($breakdown, 'CalculatedAmount'));
        static::assertSame('100.00', self::nodeValue($breakdown, 'BasisAmount'));
    }

    public function testAnIntraCommunitySupplyNamesTheBuyerVatIdAndTheDeliveryAddress(): void
    {
        $document = $this->createIntraCommunitySupplyDocument(new TaxExemptionView(TaxCategory::INTRA_COMMUNITY_SUPPLY, 'FR12345678901', $this->createShippingAddress('75001')));
        $dom = $this->getDom($document);

        $buyerVatId = $dom->getElementsByTagName('BuyerTradeParty')->item(0)?->getElementsByTagName('SpecifiedTaxRegistration')->item(0);
        static::assertNotNull($buyerVatId);
        static::assertSame('VA', $buyerVatId->getElementsByTagName('ID')->item(0)?->getAttribute('schemeID'));
        static::assertSame('FR12345678901', self::nodeValue($buyerVatId, 'ID'));

        $shipTo = $dom->getElementsByTagName('ShipToTradeParty')->item(0);
        static::assertNotNull($shipTo);
        static::assertSame('1 Rue de Rivoli', self::nodeValue($shipTo, 'LineOne'));
        static::assertSame('75001', self::nodeValue($shipTo, 'PostcodeCode'));
        static::assertSame('Paris', self::nodeValue($shipTo, 'CityName'));
        static::assertSame('FR', self::nodeValue($shipTo, 'CountryID'));
    }

    public function testWithoutATaxExemptionThePositionsKeepTheRateBasedCategory(): void
    {
        $document = $this->createIntraCommunitySupplyDocument(null);
        $this->addTaxFreePositions($document);
        $dom = $this->getDom($document);

        foreach ($dom->getElementsByTagName('CategoryCode') as $category) {
            static::assertSame('Z', $category->nodeValue);
        }
        static::assertSame(0, $dom->getElementsByTagName('ExemptionReason')->length);
        static::assertSame(0, $dom->getElementsByTagName('ExemptionReasonCode')->length);
        static::assertSame(0, $dom->getElementsByTagName('BuyerTradeParty')->item(0)?->getElementsByTagName('SpecifiedTaxRegistration')->length);
        static::assertSame(0, $dom->getElementsByTagName('ShipToTradeParty')->length);
    }

    public function testReverseChargeStatesCategoryAEOnEveryPositionAndOneExemptBreakdown(): void
    {
        $document = $this->createIntraCommunitySupplyDocument(new TaxExemptionView(TaxCategory::REVERSE_CHARGE, 'NL123456789B01', null));
        $this->addTaxFreePositions($document);
        $dom = $this->getDom($document);

        $categories = [];
        foreach ($dom->getElementsByTagName('CategoryCode') as $category) {
            $categories[] = $category->nodeValue;
        }
        // the product line, the shipping charge, the allowance and the breakdown
        static::assertSame(['AE', 'AE', 'AE', 'AE'], $categories);

        $breakdown = $dom->getElementsByTagName('ApplicableTradeTax')->item(1);
        static::assertNotNull($breakdown);
        static::assertSame('Reverse charge', self::nodeValue($breakdown, 'ExemptionReason'));
        static::assertSame('VATEX-EU-AE', self::nodeValue($breakdown, 'ExemptionReasonCode'));
        static::assertSame('0.00', self::nodeValue($breakdown, 'RateApplicablePercent'));
        static::assertSame('0.00', self::nodeValue($breakdown, 'CalculatedAmount'));
        static::assertSame('100.00', self::nodeValue($breakdown, 'BasisAmount'));
    }

    public function testReverseChargeNamesTheBuyerVatIdWithoutADeliverToAddress(): void
    {
        $document = $this->createIntraCommunitySupplyDocument(new TaxExemptionView(TaxCategory::REVERSE_CHARGE, 'NL123456789B01', null));
        $dom = $this->getDom($document);

        $buyerVatId = $dom->getElementsByTagName('BuyerTradeParty')->item(0)?->getElementsByTagName('SpecifiedTaxRegistration')->item(0);
        static::assertNotNull($buyerVatId);
        static::assertSame('VA', $buyerVatId->getElementsByTagName('ID')->item(0)?->getAttribute('schemeID'));
        static::assertSame('NL123456789B01', self::nodeValue($buyerVatId, 'ID'));
        static::assertSame(0, $dom->getElementsByTagName('ShipToTradeParty')->length);
    }

    public function testGetBuilderReturnsTheBuilderTheDocumentWritesTo(): void
    {
        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);

        static::assertSame($builder, (new ZugferdDocument($builder))->getBuilder());
    }

    private function createNegativePriceLineItem(): OrderLineItemEntity
    {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setLabel('Test Item');
        $lineItem->setUnitPrice(-10);
        $lineItem->setTotalPrice(-10);
        $lineItem->setPosition(1);
        $lineItem->setQuantity(1);

        $lineItem->setPrice(new CalculatedPrice(
            $lineItem->getUnitPrice(),
            $lineItem->getTotalPrice(),
            new CalculatedTaxCollection(),
            new TaxRuleCollection()
        ));

        return $lineItem;
    }

    private function createDocument(bool $isGross = false, ?TaxExemptionView $taxExemption = null): ZugferdDocumentMock
    {
        return new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), $isGross, $taxExemption);
    }

    /**
     * Renders the document for an empty order; the mock skips the schema validation so partial documents can be inspected.
     */
    private function getDom(ZugferdDocumentMock $document): \DOMDocument
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        return $document->getDomContent($order, new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator()));
    }

    private function createIntraCommunitySupplyDocument(?TaxExemptionView $taxExemption): ZugferdDocumentMock
    {
        $customer = new OrderCustomerEntity();
        $customer->setFirstName('Max');
        $customer->setLastName('Mustermann');
        $customer->setEmail('max@example.com');

        $document = $this->createDocument(taxExemption: $taxExemption);
        $document->withBuyerInformation($customer, $this->createBillingAddress(countryIso: 'FR', stateShortCode: ''));

        return $document;
    }

    private function createShippingAddress(string $zipcode): OrderAddressEntity
    {
        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setIso('FR');

        $address = new OrderAddressEntity();
        $address->setId(Uuid::randomHex());
        $address->setStreet('1 Rue de Rivoli');
        $address->setZipcode($zipcode);
        $address->setCity('Paris');
        $address->setCountry($country);

        return $address;
    }

    /**
     * A tax-free product line of 100.00, shipping costs of 10.00 and a discount of 10.00.
     */
    private function addTaxFreePositions(ZugferdDocumentMock $document): void
    {
        $product = new OrderLineItemEntity();
        $product->setId(Uuid::randomHex());
        $product->setLabel('Widget');
        $product->setQuantity(1);
        $product->setPosition(1);
        $product->setPrice(new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $discount = new OrderLineItemEntity();
        $discount->setId(Uuid::randomHex());
        $discount->setLabel('TENOFF');
        $discount->setQuantity(1);
        $discount->setPosition(2);
        $discount->setPrice(new CalculatedPrice(-10.0, -10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setShippingCosts(new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $document
            ->withDelivery(new OrderDeliveryCollection([$delivery]))
            ->withTaxes(new CartPrice(100.0, 100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_FREE))
            ->withProductLineItem($product, '')
            ->withDiscountItem($discount);
    }

    private function createBillingAddress(string $countryIso, string $stateShortCode): OrderAddressEntity
    {
        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setIso($countryIso);

        $state = new CountryStateEntity();
        $state->setId(Uuid::randomHex());
        $state->setShortCode($stateShortCode);

        $address = new OrderAddressEntity();
        $address->setId(Uuid::randomHex());
        $address->setFirstName('Max');
        $address->setLastName('Mustermann');
        $address->setStreet('Musterstraße 1');
        $address->setZipcode('48149');
        $address->setCity('Münster');
        $address->setCountry($country);
        $address->setCountryState($state);

        return $address;
    }

    private static function nodeValue(?\DOMElement $parent, string $tag): ?string
    {
        return $parent?->getElementsByTagName($tag)->item(0)?->nodeValue;
    }

    private function createDeliveryDocumentDom(float $shippingTotal, string $documentType): \DOMDocument
    {
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setAmountTotal(abs($shippingTotal));
        $order->setAmountNet(abs($shippingTotal));
        $order->setItemRounding(new CashRoundingConfig(2, .01, false));
        $order->setTotalRounding(new CashRoundingConfig(2, .01, false));

        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setUniqueIdentifier($delivery->getId());
        $delivery->setShippingCosts(new CalculatedPrice(
            $shippingTotal,
            $shippingTotal,
            new CalculatedTaxCollection([new CalculatedTax(0.0, 19.0, $shippingTotal)]),
            new TaxRuleCollection(),
        ));

        $document = new ZugferdDocumentMock(ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3), true);
        $document->withDocumentInformation('2024-01-03', '1002', 'EUR', $documentType);
        $document->withDelivery(new OrderDeliveryCollection([$delivery]));

        $calculator = new AmountCalculator(
            new CashRounding(),
            new PercentageTaxRuleBuilder(),
            new TaxCalculator()
        );

        return $document->getDomContent($order, $calculator);
    }

    /**
     * @param string[] $expected
     */
    private function validateDocument(\DOMDocument $document, array $expected): void
    {
        $summary = $document->getElementsByTagName('SpecifiedTradeSettlementHeaderMonetarySummation')->item(0);

        static::assertNotNull($summary);

        $lineTotalAmount = $summary->getElementsByTagName('LineTotalAmount');
        $chargeTotalAmount = $summary->getElementsByTagName('ChargeTotalAmount');
        $allowanceTotalAmount = $summary->getElementsByTagName('AllowanceTotalAmount');
        $taxBasisTotalAmount = $summary->getElementsByTagName('TaxBasisTotalAmount');
        $taxTotalAmount = $summary->getElementsByTagName('TaxTotalAmount');
        $roundingAmount = $summary->getElementsByTagName('RoundingAmount');
        $grandTotalAmount = $summary->getElementsByTagName('GrandTotalAmount');
        $totalPrepaidAmount = $summary->getElementsByTagName('TotalPrepaidAmount');
        $duePayableAmount = $summary->getElementsByTagName('DuePayableAmount');

        static::assertSame(1, $lineTotalAmount->length);
        static::assertSame(1, $chargeTotalAmount->length);
        static::assertSame(1, $allowanceTotalAmount->length);
        static::assertSame(1, $taxBasisTotalAmount->length);
        static::assertSame(1, $taxTotalAmount->length);
        static::assertSame(1, $roundingAmount->length);
        static::assertSame(1, $grandTotalAmount->length);
        static::assertSame(1, $totalPrepaidAmount->length);
        static::assertSame(1, $duePayableAmount->length);

        static::assertSame($expected[0], $lineTotalAmount->item(0)?->nodeValue);
        static::assertSame($expected[1], $chargeTotalAmount->item(0)?->nodeValue);
        static::assertSame($expected[2], $allowanceTotalAmount->item(0)?->nodeValue);
        static::assertSame($expected[3], $taxBasisTotalAmount->item(0)?->nodeValue);
        static::assertSame($expected[4], $taxTotalAmount->item(0)?->nodeValue);
        static::assertSame('0.00', $roundingAmount->item(0)?->nodeValue);
        static::assertSame($expected[5], $grandTotalAmount->item(0)?->nodeValue);
        static::assertSame($expected[6], $totalPrepaidAmount->item(0)?->nodeValue);
        static::assertSame($expected[7], $duePayableAmount->item(0)?->nodeValue);

        $totalNet = (float) $lineTotalAmount->item(0)->nodeValue + (float) $chargeTotalAmount->item(0)->nodeValue - (float) $allowanceTotalAmount->item(0)->nodeValue;
        $totalGross = (float) $taxBasisTotalAmount->item(0)->nodeValue + (float) $taxTotalAmount->item(0)->nodeValue;
        $paidWithDuePayableAmount = (float) $totalPrepaidAmount->item(0)->nodeValue + (float) $duePayableAmount->item(0)->nodeValue;

        static::assertSame((float) $taxBasisTotalAmount->item(0)->nodeValue, round($totalNet, 2));
        static::assertSame((float) $grandTotalAmount->item(0)->nodeValue, round($totalGross, 2));
        static::assertSame((float) $grandTotalAmount->item(0)->nodeValue, round($paidWithDuePayableAmount, 2));

        $invoiceReference = $document->getElementsByTagName('InvoiceReferencedDocument')->item(0);
        static::assertNotNull($invoiceReference);

        static::assertSame('1001', $invoiceReference->getElementsByTagName('IssuerAssignedID')->item(0)?->nodeValue);
        static::assertSame('20240101', $invoiceReference->getElementsByTagName('DateTimeString')->item(0)?->nodeValue);

        $general = $document->getElementsByTagName('ExchangedDocument')->item(0);
        static::assertNotNull($general);

        static::assertSame('1002', $general->getElementsByTagName('ID')->item(0)?->nodeValue);
        static::assertSame(ZugferdInvoiceType::CORRECTION, $general->getElementsByTagName('TypeCode')->item(0)?->nodeValue);
        static::assertSame('20240103', \trim($general->getElementsByTagName('IssueDateTime')->item(0)->nodeValue ?? ''));
    }

    private function assertAllowanceChargeTotalsReconcile(\DOMDocument $document): void
    {
        $settlement = $document->getElementsByTagName('ApplicableHeaderTradeSettlement')->item(0);
        static::assertNotNull($settlement);

        $chargeSum = 0.0;
        $allowanceSum = 0.0;

        foreach ($settlement->getElementsByTagName('SpecifiedTradeAllowanceCharge') as $group) {
            $actualAmount = (float) $group->getElementsByTagName('ActualAmount')->item(0)?->nodeValue;

            if ($group->getElementsByTagName('Indicator')->item(0)?->nodeValue === 'true') {
                $chargeSum += $actualAmount;
            } else {
                $allowanceSum += $actualAmount;
            }
        }

        $summary = $settlement->getElementsByTagName('SpecifiedTradeSettlementHeaderMonetarySummation')->item(0);
        static::assertNotNull($summary);

        static::assertSame(
            $summary->getElementsByTagName('AllowanceTotalAmount')->item(0)?->nodeValue,
            \number_format($allowanceSum, 2, '.', '')
        );

        static::assertSame(
            $summary->getElementsByTagName('ChargeTotalAmount')->item(0)?->nodeValue,
            \number_format($chargeSum, 2, '.', '')
        );
    }

    private function createOrderLineItem(float $price, float $taxRate, bool $isGross, ?int $position = null): OrderLineItemEntity
    {
        // multiplier, to minimize rounding errors
        $calculationPrice = $price * 100;
        $rate = $isGross ? $calculationPrice - $calculationPrice / (1 + $taxRate / 100) : ($calculationPrice * (1 + $taxRate / 100) - $calculationPrice);

        $tax = new CalculatedTax(
            round($rate / 100, 2),
            $taxRate,
            $price
        );

        $item = new OrderLineItemEntity();
        $item->setId(Uuid::randomHex());
        $item->setLabel('Product ' . $item->getId());
        $item->setQuantity(1);
        $item->setPrice(new CalculatedPrice(
            $price,
            $price,
            new CalculatedTaxCollection([$tax]),
            new TaxRuleCollection(),
        ));

        if ($position !== null) {
            $item->setPosition($position);
        }

        return $item;
    }

    private function createOrderDeliveryItem(float $price, float $taxRate, bool $isGross): OrderDeliveryEntity
    {
        $rate = $isGross ? $price - $price / (1 + $taxRate / 100) : ($price * (1 + $taxRate / 100) - $price);
        $tax = new CalculatedTax(
            round($rate, 2),
            $taxRate,
            $price
        );

        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setShippingCosts(new CalculatedPrice(
            $price,
            $price,
            new CalculatedTaxCollection([$tax]),
            new TaxRuleCollection(),
        ));

        return $delivery;
    }
}
