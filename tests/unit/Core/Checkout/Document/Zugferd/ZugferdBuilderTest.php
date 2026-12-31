<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Zugferd;

use horstoeko\zugferd\codelists\ZugferdInvoiceType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityDelivery;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Document\DocumentConfiguration;
use Shopware\Core\Checkout\Document\DocumentConfigurationFactory;
use Shopware\Core\Checkout\Document\Zugferd\ZugferdBuilder;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(ZugferdBuilder::class)]
class ZugferdBuilderTest extends TestCase
{
    private const ALLOWANCE_TOTAL = 20.00;

    private const SHIPPING_COST_NET = 20.00;

    private int $position = 0;

    private float $totalAmount = 0.0;

    protected function tearDown(): void
    {
        $this->position = 0;
        $this->totalAmount = 0.0;
    }

    public function testBuildDocument(): void
    {
        $order = $this->buildOrder();
        $documentConfig = $this->buildDocumentConfig();

        $xmlContent = $this->createZugferdBuilder()->buildDocumentWithType(
            $order,
            $documentConfig,
            Context::createDefaultContext(),
            ZugferdInvoiceType::CORRECTION,
            [
                'documentNumber' => '1001',
                'config' => [
                    'documentDate' => (new \DateTime('2024-01-01'))->format('Y-m-d'),
                ],
            ]
        );

        $typeCode = ZugferdInvoiceType::CORRECTION;
        $totalAmount = number_format($this->totalAmount, 2, '.', '');
        $shippingCost = number_format(self::SHIPPING_COST_NET, 2, '.', '');
        $allowance = number_format(self::ALLOWANCE_TOTAL, 2, '.', '');
        $grandTotal = number_format($order->getAmountTotal(), 2, '.', '');
        $taxBasis = number_format($order->getAmountNet(), 2, '.', '');
        $taxTotal = number_format($order->getAmountTotal() - $order->getAmountNet(), 2, '.', '');

        static::assertStringStartsWith('<?xml', $xmlContent);
        static::assertStringContainsString("LineTotalAmount>$totalAmount<", $xmlContent);
        static::assertStringContainsString("ChargeTotalAmount>$shippingCost<", $xmlContent);
        static::assertStringContainsString("AllowanceTotalAmount>$allowance<", $xmlContent);
        static::assertStringContainsString("TaxBasisTotalAmount>$taxBasis<", $xmlContent);
        static::assertStringContainsString("TaxTotalAmount currencyID=\"EUR\">$taxTotal<", $xmlContent);
        static::assertStringContainsString("GrandTotalAmount>$grandTotal<", $xmlContent);
        static::assertStringContainsString("DuePayableAmount>$grandTotal<", $xmlContent);
        static::assertStringContainsString("TypeCode>$typeCode<", $xmlContent);
        static::assertStringContainsString('IssuerAssignedID>1001<', $xmlContent);
        static::assertStringContainsString('DateTimeString format="102">20240101<', $xmlContent);

        static::assertStringContainsString('UK', $xmlContent);
        static::assertStringContainsString('DueDateDateTime', $xmlContent);

        $lineItems = $order->getLineItems();
        static::assertNotNull($lineItems);

        foreach ($lineItems as $lineItem) {
            $this->assertLineItemProperties($lineItem, $xmlContent);
        }

        $customerData = \array_filter($order->getOrderCustomer()?->getVars() ?? []);
        static::assertNotCount(0, $customerData);

        foreach ($customerData as $value) {
            static::assertStringContainsString($value, $xmlContent);
        }
    }

    public function testBuildDocumentRemovesWhitespaceFromIbanAndBic(): void
    {
        $iban = "DE89 3704\u{00A0}0044\t0532\u{202F}0130 00";
        $bic = " COBA\u{00A0}DE\tFF\u{202F}XXX ";
        $documentConfig = $this->buildDocumentConfig();
        $documentConfig->setBankIban($iban);
        $documentConfig->setBankBic($bic);

        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setTechnicalName('payment_invoicepayment');
        $paymentMethod->setName('Invoice');

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethod($paymentMethod);

        $order = $this->buildOrder();
        $order->setPrimaryOrderTransaction($transaction);
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        $xml = $this->createZugferdBuilder()->buildDocument($order, $documentConfig, Context::createDefaultContext());

        static::assertStringContainsString('<ram:IBANID>DE89370400440532013000</ram:IBANID>', $xml);
        static::assertStringContainsString('<ram:BICID>COBADEFFXXX</ram:BICID>', $xml);
        static::assertSame($iban, $documentConfig->getBankIban());
        static::assertSame($bic, $documentConfig->getBankBic());
    }

    public function testHandleCreditLineItemByDocumentType(): void
    {
        $creditLabel = 'credit-item-label-' . Uuid::randomHex();

        $order = $this->buildOrderWithCreditLineItem($creditLabel);
        $documentConfig = $this->buildDocumentConfig();
        $builder = $this->createZugferdBuilder();

        $creditNoteXml = $builder->buildDocumentWithType(
            $order,
            $documentConfig,
            Context::createDefaultContext(),
            ZugferdInvoiceType::CREDITNOTE,
        );

        static::assertStringContainsString('TypeCode>' . ZugferdInvoiceType::CREDITNOTE . '<', $creditNoteXml);
        static::assertStringContainsString("Name>$creditLabel<", $creditNoteXml);
        static::assertStringNotContainsString("Reason>$creditLabel<", $creditNoteXml);

        $this->position = 0;
        $this->totalAmount = 0.0;

        $order = $this->buildOrderWithCreditLineItem($creditLabel);

        $invoiceXml = $builder->buildDocument(
            $order,
            $documentConfig,
            Context::createDefaultContext()
        );

        static::assertStringContainsString('TypeCode>' . ZugferdInvoiceType::INVOICE . '<', $invoiceXml);
        static::assertStringContainsString("Reason>$creditLabel<", $invoiceXml);
        static::assertStringNotContainsString("Name>$creditLabel<", $invoiceXml);
    }

    public function testAnIntraCommunityDeliveryIsStatedWithTheVatIdOfTheDocumentSettings(): void
    {
        $resolver = static::createStub(IntraCommunityTaxResolver::class);
        $resolver->method('getIntraCommunityDelivery')->willReturn(new IntraCommunityDelivery($this->getOrderAddress(), 'FR12345678901'));
        $builder = $this->createZugferdBuilder($resolver);

        $xml = $builder->buildDocument($this->buildTaxFreeOrder(), $this->buildDocumentConfig(), Context::createDefaultContext());

        static::assertStringContainsString('<ram:CategoryCode>K</ram:CategoryCode>', $xml);
        static::assertStringNotContainsString('<ram:CategoryCode>Z</ram:CategoryCode>', $xml);
        static::assertStringContainsString('<ram:ID schemeID="VA">FR12345678901</ram:ID>', $xml);

        $xml = $builder->buildDocument($this->buildTaxFreeOrder(), $this->buildDocumentConfig(['vatId' => '']), Context::createDefaultContext());

        static::assertStringContainsString('<ram:CategoryCode>Z</ram:CategoryCode>', $xml);
        static::assertStringNotContainsString('<ram:CategoryCode>K</ram:CategoryCode>', $xml);
        static::assertStringNotContainsString('FR12345678901', $xml);
    }

    public function testReverseChargeIsStatedWithTheVatIdOfTheDocumentSettings(): void
    {
        $resolver = static::createStub(IntraCommunityTaxResolver::class);
        $resolver->method('getReverseChargeVatId')->willReturn('NL123456789B01');
        $builder = $this->createZugferdBuilder($resolver);

        $xml = $builder->buildDocument($this->buildTaxFreeOrder(), $this->buildDocumentConfig(), Context::createDefaultContext());

        static::assertStringContainsString('<ram:CategoryCode>AE</ram:CategoryCode>', $xml);
        static::assertStringNotContainsString('<ram:CategoryCode>Z</ram:CategoryCode>', $xml);
        static::assertStringContainsString('<ram:ID schemeID="VA">NL123456789B01</ram:ID>', $xml);
        static::assertStringNotContainsString('ShipToTradeParty', $xml);

        $xml = $builder->buildDocument($this->buildTaxFreeOrder(), $this->buildDocumentConfig(['vatId' => '']), Context::createDefaultContext());

        static::assertStringContainsString('<ram:CategoryCode>Z</ram:CategoryCode>', $xml);
        static::assertStringNotContainsString('<ram:CategoryCode>AE</ram:CategoryCode>', $xml);
        static::assertStringNotContainsString('NL123456789B01', $xml);
    }

    #[DataProvider('discountLineItemProvider')]
    public function testDiscountLineItemIsAddedAsAllowanceOrCharge(
        float $discountGross,
        string $expectedChargeIndicator,
        string $expectedAllowanceTotal,
        string $expectedChargeTotal,
        string $expectedTaxBasisTotal,
        string $expectedGrandTotal,
    ): void {
        $discountLabel = 'discount-item-label-' . Uuid::randomHex();
        $order = $this->buildOrderWithDiscountLineItem($discountLabel, $discountGross);

        $xmlContent = $this->createZugferdBuilder()->buildDocument(
            $order,
            $this->buildDocumentConfig(),
            Context::createDefaultContext()
        );

        static::assertStringContainsString("Reason>$discountLabel<", $xmlContent);
        static::assertStringNotContainsString("Name>$discountLabel<", $xmlContent);
        static::assertStringContainsString("Indicator>$expectedChargeIndicator<", $xmlContent);
        static::assertStringContainsString('LineTotalAmount>100.00<', $xmlContent);
        static::assertStringContainsString("AllowanceTotalAmount>$expectedAllowanceTotal<", $xmlContent);
        static::assertStringContainsString("ChargeTotalAmount>$expectedChargeTotal<", $xmlContent);
        static::assertStringContainsString("TaxBasisTotalAmount>$expectedTaxBasisTotal<", $xmlContent);
        static::assertStringContainsString("GrandTotalAmount>$expectedGrandTotal<", $xmlContent);
    }

    public static function discountLineItemProvider(): \Generator
    {
        yield 'negative discount item reduces the tax basis as allowance' => [
            'discountGross' => -11.90,
            'expectedChargeIndicator' => 'false',
            'expectedAllowanceTotal' => '10.00',
            'expectedChargeTotal' => '0.00',
            'expectedTaxBasisTotal' => '90.00',
            'expectedGrandTotal' => '107.10',
        ];

        yield 'positive discount item (surcharge) increases the tax basis as charge' => [
            'discountGross' => 11.90,
            'expectedChargeIndicator' => 'true',
            'expectedAllowanceTotal' => '0.00',
            'expectedChargeTotal' => '10.00',
            'expectedTaxBasisTotal' => '110.00',
            'expectedGrandTotal' => '130.90',
        ];
    }

    public function testBuildDocumentWithNegativeLineItemOnPositiveOrder(): void
    {
        $productItem = $this->buildOrderLineItemEntity('product-1', LineItem::PRODUCT_LINE_ITEM_TYPE);
        $productItem->setLabel('Test Product');
        $productItem->setUnitPrice(23.80);
        $productItem->setTotalPrice(23.80);
        $productItem->setPrice(new CalculatedPrice(
            23.80,
            23.80,
            new CalculatedTaxCollection([new CalculatedTax(3.80, 19, 23.80)]),
            new TaxRuleCollection(),
            1
        ));

        $goodwillItem = $this->buildOrderLineItemEntity('goodwill-1', LineItem::CUSTOM_LINE_ITEM_TYPE);
        $goodwillItem->setLabel('Goodwill');
        $goodwillItem->setUnitPrice(-15.00);
        $goodwillItem->setTotalPrice(-15.00);
        $goodwillItem->setPrice(new CalculatedPrice(
            -15.00,
            -15.00,
            new CalculatedTaxCollection([new CalculatedTax(-2.39, 19, -15.00)]),
            new TaxRuleCollection(),
            1
        ));

        $order = new OrderEntity();
        $order->setOrderNumber('10002');
        $order->setOrderCustomer($this->getOrderCustomer());
        $order->setBillingAddressId('order-address-id');
        $order->setAddresses(new OrderAddressCollection([$this->getOrderAddress()]));
        $order->setLineItems(new OrderLineItemCollection([$productItem, $goodwillItem]));
        $order->setAmountTotal(8.80);
        $order->setAmountNet(7.39);
        $order->setPositionPrice(8.80);
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setShippingTotal(0.0);
        $order->setPrice(new CartPrice(
            7.39,
            8.80,
            8.80,
            new CalculatedTaxCollection([new CalculatedTax(1.41, 19, 8.80)]),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        ));

        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $order->setCurrency($currency);

        $xmlContent = $this->createZugferdBuilder()->buildDocument(
            $order,
            $this->buildDocumentConfig(),
            Context::createDefaultContext()
        );

        static::assertStringContainsString('Name>Goodwill<', $xmlContent);
        static::assertStringContainsString('ChargeAmount>12.6100<', $xmlContent);
        static::assertStringContainsString('BilledQuantity unitCode="H87">-1.00<', $xmlContent);
        static::assertStringContainsString('LineTotalAmount>-12.61<', $xmlContent);
        static::assertStringContainsString('LineTotalAmount>7.39<', $xmlContent);
        static::assertStringContainsString('TaxBasisTotalAmount>7.39<', $xmlContent);
        static::assertStringContainsString('TaxTotalAmount currencyID="EUR">1.41<', $xmlContent);
        static::assertStringContainsString('GrandTotalAmount>8.80<', $xmlContent);
    }

    private function buildOrderWithDiscountLineItem(string $discountLabel, float $discountGross): OrderEntity
    {
        $product = $this->buildOrderLineItemEntity(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $product->setUnitPrice(119.0);
        $product->setTotalPrice(119.0);
        $product->setPrice(new CalculatedPrice(
            119.0,
            119.0,
            new CalculatedTaxCollection([new CalculatedTax(19.0, 19, 119.0)]),
            new TaxRuleCollection()
        ));

        $discountTax = round($discountGross - $discountGross / 1.19, 2);
        $discount = $this->buildOrderLineItemEntity(Uuid::randomHex(), LineItem::DISCOUNT_LINE_ITEM);
        $discount->setLabel($discountLabel);
        $discount->setUnitPrice($discountGross);
        $discount->setTotalPrice($discountGross);
        $discount->setPrice(new CalculatedPrice(
            $discountGross,
            $discountGross,
            new CalculatedTaxCollection([new CalculatedTax($discountTax, 19, $discountGross)]),
            new TaxRuleCollection()
        ));

        $totalGross = 119.0 + $discountGross;
        $totalTax = 19.0 + $discountTax;

        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');

        $address = $this->getOrderAddress();
        $order = new OrderEntity();
        $order->setTaxStatus('gross');
        $order->setLineItems(new OrderLineItemCollection([$product, $discount]));
        $order->setOrderCustomer($this->getOrderCustomer());
        $order->setBillingAddressId($address->getId());
        $order->setAddresses(new OrderAddressCollection([$address]));
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setAmountTotal($totalGross);
        $order->setAmountNet($totalGross - $totalTax);
        $order->setCurrency($currency);
        $order->setPrice(new CartPrice(
            $totalGross - $totalTax,
            $totalGross,
            $totalGross,
            new CalculatedTaxCollection([new CalculatedTax($totalTax, 19, $totalGross)]),
            new TaxRuleCollection(),
            'gross'
        ));

        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setShippingDateLatest(new \DateTimeImmutable());
        $delivery->setShippingCosts(new CalculatedPrice(
            0.0,
            0.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection()
        ));
        $order->setDeliveries(new OrderDeliveryCollection([$delivery]));

        return $order;
    }

    private function buildOrderWithCreditLineItem(string $creditLabel): OrderEntity
    {
        $creditId = Uuid::randomHex();

        $creditItem = $this->buildOrderLineItemEntity($creditId, LineItem::CREDIT_LINE_ITEM_TYPE);
        $creditItem->setLabel($creditLabel);
        $creditItem->setUnitPrice(-50.0);
        $creditItem->setTotalPrice(-50.0);
        $creditItem->setPrice(new CalculatedPrice(
            -50.0,
            -50.0,
            new CalculatedTaxCollection([
                new CalculatedTax(-7.98, 19, -50.0),
            ]),
            new TaxRuleCollection()
        ));

        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');

        $address = $this->getOrderAddress();
        $order = new OrderEntity();
        $order->setTaxStatus('gross');
        $order->setLineItems(new OrderLineItemCollection([$creditItem]));
        $order->setOrderCustomer($this->getOrderCustomer());
        $order->setBillingAddressId($address->getId());
        $order->setAddresses(new OrderAddressCollection([$address]));
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setAmountTotal(-50.0);
        $order->setAmountNet(-42.02);
        $order->setCurrency($currency);
        $order->setPrice(new CartPrice(
            -42.02,
            -50.0,
            -50.0,
            new CalculatedTaxCollection([new CalculatedTax(-7.98, 19, -50.0)]),
            new TaxRuleCollection(),
            'gross'
        ));

        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setShippingDateLatest(new \DateTimeImmutable());
        $delivery->setShippingCosts(new CalculatedPrice(
            0.0,
            0.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection()
        ));
        $order->setDeliveries(new OrderDeliveryCollection([$delivery]));

        return $order;
    }

    private function createZugferdBuilder(?IntraCommunityTaxResolver $intraCommunityTaxResolver = null): ZugferdBuilder
    {
        return new ZugferdBuilder(
            static::createStub(EventDispatcherInterface::class),
            new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator()),
            $intraCommunityTaxResolver ?? static::createStub(IntraCommunityTaxResolver::class),
        );
    }

    private function buildTaxFreeOrder(): OrderEntity
    {
        $product = $this->buildOrderLineItemEntity(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $product->setPrice(new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');

        $address = $this->getOrderAddress();
        $order = new OrderEntity();
        $order->setTaxStatus(CartPrice::TAX_STATE_FREE);
        $order->setLineItems(new OrderLineItemCollection([$product]));
        $order->setOrderCustomer($this->getOrderCustomer());
        $order->setBillingAddressId($address->getId());
        $order->setAddresses(new OrderAddressCollection([$address]));
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setAmountTotal(100.0);
        $order->setAmountNet(100.0);
        $order->setCurrency($currency);
        $order->setPrice(new CartPrice(100.0, 100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_FREE));
        $order->setDeliveries(new OrderDeliveryCollection());

        return $order;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function buildDocumentConfig(array $overrides = []): DocumentConfiguration
    {
        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setIso('UK');

        $config = \array_merge([
            'documentNumber' => 'test-1000',
            'companyCountryId' => $country->getId(),
            'companyStreet' => 'Musterstreet 1',
            'companyZipcode' => '12345',
            'companyCity' => 'Mustercity',
            'companyName' => 'Muster company SE',
            'companyEmail' => 'test@example.de',
            'companyPhone' => '0123456789',
            'executiveDirector' => 'Max Mustermann',
            'placeOfJurisdiction' => 'Muster',
            'taxNumber' => '0123456789',
            'vatId' => '012356789',
            'paymentDueDate' => '+30 day',
        ], \array_filter($overrides, static fn ($key): bool => !str_starts_with($key, '_'), \ARRAY_FILTER_USE_KEY));

        $documentConfig = DocumentConfigurationFactory::createConfiguration($config);
        $documentConfig->setCompanyCountry($country);

        return $documentConfig;
    }

    private function buildOrder(): OrderEntity
    {
        $normalId = Uuid::randomHex();
        $bundleId = Uuid::randomHex();
        $bundleFirstId = Uuid::randomHex();
        $bundleSecondId = Uuid::randomHex();
        $promotion1Id = Uuid::randomHex();

        $orderLineItemCollection = new OrderLineItemCollection(
            [
                $normal = $this->buildOrderLineItemEntity($normalId, LineItem::PRODUCT_LINE_ITEM_TYPE),
                $bundle = $this->buildOrderLineItemEntity($bundleId, LineItem::CONTAINER_LINE_ITEM),
                $promotion1 = $this->buildOrderLineItemEntity($promotion1Id, LineItem::PROMOTION_LINE_ITEM_TYPE),
                $this->buildOrderLineItemEntity(Uuid::randomHex(), LineItem::PROMOTION_LINE_ITEM_TYPE),
            ]
        );

        $bundleFirst = $this->buildOrderLineItemEntity($bundleFirstId, LineItem::PRODUCT_LINE_ITEM_TYPE, $bundle, 2);
        $bundleSecond = $this->buildOrderLineItemEntity($bundleSecondId, LineItem::PRODUCT_LINE_ITEM_TYPE, $bundle);

        $this->setPrice($normal, $bundleFirst, $bundleSecond);
        $promotion1->setUnitPrice(-self::ALLOWANCE_TOTAL * 1.19);
        $promotion1->setTotalPrice($promotion1->getUnitPrice());

        $promotion1->setPrice(new CalculatedPrice(
            $promotion1->getUnitPrice(),
            $promotion1->getTotalPrice(),
            new CalculatedTaxCollection([
                new CalculatedTax($promotion1->getUnitPrice() + self::ALLOWANCE_TOTAL, 19, $promotion1->getTotalPrice()),
            ]),
            new TaxRuleCollection()
        ));

        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');

        $address = $this->getOrderAddress();
        $order = new OrderEntity();
        $order->setTaxStatus('gross');
        $order->setLineItems($orderLineItemCollection);
        $order->setOrderCustomer($this->getOrderCustomer());
        $order->setBillingAddressId($address->getId());
        $order->setAddresses(new OrderAddressCollection([$address]));
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setAmountTotal(1213.8);
        $order->setAmountNet(1020);
        $order->setCurrency($currency);
        $order->setPrice(new CartPrice(
            1020,
            1213.8,
            1213.8,
            new CalculatedTaxCollection([new CalculatedTax(193.8, 19, 1213.8)]),
            new TaxRuleCollection(),
            'gross'
        ));

        $shippingCost = self::SHIPPING_COST_NET * 1.19;
        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setShippingDateLatest(new \DateTimeImmutable());
        $delivery->setShippingCosts(new CalculatedPrice(
            $shippingCost,
            $shippingCost,
            new CalculatedTaxCollection([
                new CalculatedTax($shippingCost - self::SHIPPING_COST_NET, 19, $shippingCost),
            ]),
            new TaxRuleCollection()
        ));

        $order->setDeliveries(new OrderDeliveryCollection([$delivery]));

        return $order;
    }

    private function assertLineItemProperties(OrderLineItemEntity $lineItem, string $xmlContent): void
    {
        if ($lineItem->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE) {
            $quantity = number_format($lineItem->getQuantity(), 2, '.', '');
            $unitPrice = number_format($lineItem->getUnitPrice() / 1.19, 4, '.', '');
            $totalPrice = number_format($lineItem->getTotalPrice() / 1.19, 2, '.', '');

            static::assertStringContainsString("LineID>{$this->getPosition($lineItem)}<", $xmlContent);
            static::assertStringContainsString("Name>{$lineItem->getLabel()}<", $xmlContent);
            static::assertStringContainsString("ChargeAmount>$unitPrice<", $xmlContent);
            static::assertStringContainsString('BasisQuantity unitCode="H87">1.00<', $xmlContent);
            static::assertStringContainsString("BilledQuantity unitCode=\"H87\">$quantity<", $xmlContent);
            static::assertStringContainsString("LineTotalAmount>$totalPrice<", $xmlContent);
            static::assertStringContainsString("Name>{$lineItem->getLabel()}<", $xmlContent);
        }

        if ($lineItem->getChildren()) {
            foreach ($lineItem->getChildren() as $child) {
                $this->assertLineItemProperties($child, $xmlContent);
            }
        }
    }

    private function getPosition(OrderLineItemEntity $lineItem): string
    {
        $position = '';

        if ($lineItem->getParent()) {
            $position .= $this->getPosition($lineItem->getParent()) . '-';
        }

        return $position . $lineItem->getPosition();
    }

    private function buildOrderLineItemEntity(string $id, string $type, ?OrderLineItemEntity $parent = null, int $quantity = 1): OrderLineItemEntity
    {
        $orderLineItemEntity = new OrderLineItemEntity();
        $orderLineItemEntity->setId($id);
        $orderLineItemEntity->setType($type);
        $orderLineItemEntity->setPosition(++$this->position);
        $orderLineItemEntity->setIdentifier($id);
        $orderLineItemEntity->setLabel(Uuid::randomHex());
        $orderLineItemEntity->setGood(true);
        $orderLineItemEntity->setRemovable(true);
        $orderLineItemEntity->setStackable(false);
        $orderLineItemEntity->setQuantity($quantity);
        $orderLineItemEntity->setChildren(new OrderLineItemCollection());
        $orderLineItemEntity->setParent($parent);

        $parent?->getChildren()?->add($orderLineItemEntity);

        return $orderLineItemEntity;
    }

    private function getOrderCustomer(): OrderCustomerEntity
    {
        $customer = new OrderCustomerEntity();
        $customer->setEmail('order-customer-email');
        $customer->setFirstName('order-customer-first-name');
        $customer->setLastName('order-customer-last-name');
        $customer->setCustomerNumber('order-customer-number');
        $customer->setCompany('order-customer-company');

        return $customer;
    }

    private function getOrderAddress(): OrderAddressEntity
    {
        $country = new CountryEntity();
        $country->setId('country-id');
        $country->setName('country-name');
        $country->setIso('DE');

        $countryState = new CountryStateEntity();
        $countryState->setId('country-state-id');
        $countryState->setName('country-state-name');
        $countryState->setShortCode('DE-TEST');

        $address = new OrderAddressEntity();
        $address->setId('order-address-id');
        $address->setVersionId('order-address-version-id');
        $address->setSalutationId('order-address-salutation-id');
        $address->setFirstName('order-address-first-name');
        $address->setLastName('order-address-last-name');
        $address->setStreet('order-address-street');
        $address->setZipcode('order-address-zipcode');
        $address->setCity('order-address-city');
        $address->setCountryId('order-address-country-id');
        $address->setCountryStateId('order-address-country-state-id');
        $address->setCountry($country);
        $address->setCountryState($countryState);

        return $address;
    }

    private function setPrice(OrderLineItemEntity ...$items): void
    {
        foreach ($items as $item) {
            $item->setUnitPrice($item->getPosition() * 119);
            $item->setTotalPrice($item->getUnitPrice() * $item->getQuantity());

            $this->totalAmount += $item->getTotalPrice() / 1.19;

            $item->setPrice(new CalculatedPrice(
                $item->getUnitPrice(),
                $item->getTotalPrice(),
                new CalculatedTaxCollection([
                    new CalculatedTax($item->getTotalPrice() - $item->getTotalPrice() / 1.19, 19, $item->getTotalPrice()),
                ]),
                new TaxRuleCollection(),
                $item->getQuantity()
            ));
        }
    }
}
