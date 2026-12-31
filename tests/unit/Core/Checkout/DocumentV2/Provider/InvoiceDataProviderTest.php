<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2\Provider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityDelivery;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Validation\VatIdPatternProvider;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigDefinition;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigEntity;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentConfigLoader;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerationRequest;
use Shopware\Core\Checkout\DocumentV2\Provider\InvoiceDataProvider;
use Shopware\Core\Checkout\DocumentV2\Provider\RenderData\InvoiceRenderData;
use Shopware\Core\Checkout\DocumentV2\Struct\ProviderInput;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\TaxCategory;
use Shopware\Core\Checkout\DocumentV2\Template\View\AllowanceChargeView;
use Shopware\Core\Checkout\DocumentV2\Template\View\LineItemView;
use Shopware\Core\Checkout\DocumentV2\Template\View\TaxBreakdownView;
use Shopware\Core\Checkout\DocumentV2\Type\DocumentTypeRegistry;
use Shopware\Core\Checkout\DocumentV2\Type\InvoiceDocumentType;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Framework\App\Feature\AppFeatureStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\TaxFreeConfig;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryDefinition;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(InvoiceDataProvider::class)]
class InvoiceDataProviderTest extends TestCase
{
    private const COMPANY_COUNTRY_ID = '0190a3f5cafa70f5b6e7e5b8f0c0c0c0';

    public function testKeyIsInvoice(): void
    {
        static::assertSame('invoice', $this->createProvider()->getKey());
    }

    public function testSupportsInvoice(): void
    {
        static::assertTrue($this->createProvider()->supports(DocumentType::INVOICE->value));
    }

    public function testEnrichOrderCriteria(): void
    {
        $provider = $this->createProvider();
        $criteria = new Criteria();

        $provider->enrichOrderCriteria($criteria);

        static::assertSame(
            [
                'currency',
                'language',
                'addresses',
                'orderCustomer',
                'lineItems',
                'deliveries',
                'primaryOrderTransaction',
                'primaryOrderDelivery',
                'transactions',
            ],
            \array_keys($criteria->getAssociations()),
        );

        $lineItemsSorting = $criteria->getAssociation('lineItems')->getSorting();
        static::assertCount(1, $lineItemsSorting);
        static::assertSame('position', $lineItemsSorting[0]->getField());

        $deliveriesSorting = $criteria->getAssociation('deliveries')->getSorting();
        static::assertCount(1, $deliveriesSorting);
        static::assertSame('createdAt', $deliveriesSorting[0]->getField());

        $transactions = $criteria->getAssociation('transactions');
        static::assertArrayHasKey('paymentMethod', $transactions->getAssociations());
        static::assertArrayHasKey('stateMachineState', $transactions->getAssociations());

        $transactionSorting = $transactions->getSorting();
        static::assertCount(1, $transactionSorting);
        static::assertSame('createdAt', $transactionSorting[0]->getField());

        $primaryOrderTransaction = $criteria->getAssociation('primaryOrderTransaction');
        static::assertArrayHasKey('paymentMethod', $primaryOrderTransaction->getAssociations());
        static::assertArrayHasKey('stateMachineState', $primaryOrderTransaction->getAssociations());
        static::assertArrayHasKey(
            'shippingOrderAddress',
            $criteria->getAssociation('primaryOrderDelivery')->getAssociations(),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('provideRenderingData')]
    public function testProvideRenderingData(
        array $config,
        OrderEntity $order,
        bool $expectedIntraCommunityDelivery,
    ): void {
        $provider = $this->createProvider($config);

        $request = new DocumentGenerationRequest(
            $order->getId(),
            DocumentType::INVOICE,
            [DocumentFormat::PDF],
            '12345',
            documentDate: '2026-05-05T12:00:00+00:00',
        );

        $result = $provider->provideRenderingData(
            new ProviderInput($order, $request),
            Context::createDefaultContext()
        );

        static::assertSame('12345', $result->custom['invoiceNumber']);
        static::assertSame($expectedIntraCommunityDelivery, $result->intraCommunityDelivery);
    }

    public function testProvideRenderingDataDerivesPaymentDueDateFromDocumentDate(): void
    {
        $provider = $this->createProvider(['paymentDueDate' => '+30 days']);

        $order = self::createOrder();
        $request = new DocumentGenerationRequest(
            $order->getId(),
            DocumentType::INVOICE,
            [DocumentFormat::PDF],
            '12345',
            documentDate: '2026-05-05T12:00:00+00:00',
        );

        $result = $provider->provideRenderingData(new ProviderInput($order, $request), Context::createDefaultContext());

        static::assertEquals(
            new \DateTimeImmutable('2026-06-04T12:00:00+00:00'),
            $result->paymentDueDate,
        );
    }

    public function testProvideRenderingDataBooksTheVerticalRoundingDifferenceInsteadOfARoundingAmount(): void
    {
        $order = self::createOrder();
        $order->setTaxCalculationType(SalesChannelDefinition::CALCULATION_TYPE_VERTICAL);
        $order->setPrice(new CartPrice(
            78.32,
            83.80,
            83.80,
            new CalculatedTaxCollection([new CalculatedTax(5.48, 7.0, 83.80)]),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS,
        ));
        $order->setAmountTotal(83.80);
        $order->setAmountNet(78.32);
        $order->setLineItems(new OrderLineItemCollection([
            self::createProductLineItem(position: 1, gross: 27.60, tax: 1.81),
            self::createProductLineItem(position: 2, gross: 56.20, tax: 3.68),
        ]));

        $request = new DocumentGenerationRequest(
            $order->getId(),
            DocumentType::INVOICE,
            [DocumentFormat::PDF],
            '12345',
        );

        $result = $this->createProvider([])->provideRenderingData(new ProviderInput($order, $request), Context::createDefaultContext());

        static::assertCount(1, $result->allowanceCharges);
        static::assertTrue($result->allowanceCharges[0]->isCharge);
        static::assertSame(0.01, $result->allowanceCharges[0]->actualAmount);

        $summation = $result->monetarySummation;
        static::assertEqualsWithDelta(78.31, $summation->lineTotal, 0.001);
        static::assertEqualsWithDelta(0.01, $summation->chargeTotal, 0.001);
        static::assertSame(78.32, $summation->taxBasisTotal);
        static::assertEqualsWithDelta(0.0, $summation->rounding, 0.001);
    }

    public function testProvideRenderingDataReturnsNullPaymentDueDateForInvalidDocumentDate(): void
    {
        $provider = $this->createProvider(['paymentDueDate' => '+30 days']);

        $order = self::createOrder();
        $request = new DocumentGenerationRequest(
            $order->getId(),
            DocumentType::INVOICE,
            [DocumentFormat::PDF],
            '12345',
            documentDate: 'not-a-date',
        );

        $result = $provider->provideRenderingData(new ProviderInput($order, $request), Context::createDefaultContext());

        static::assertNull($result->paymentDueDate);
    }

    public function testProvideRenderingDataThrowsWhenDocumentNumberMissing(): void
    {
        $provider = $this->createProvider();
        $order = self::createOrder();
        $request = new DocumentGenerationRequest(
            $order->getId(),
            DocumentType::INVOICE,
            [DocumentFormat::PDF],
            documentNumber: null,
            documentDate: '2026-05-05T12:00:00+00:00',
        );

        $this->expectExceptionObject(DocumentV2Exception::missingDocumentNumber(DocumentType::INVOICE->value));

        $provider->provideRenderingData(new ProviderInput($order, $request), Context::createDefaultContext());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testProvideRenderingDataResolvesDeliveryDateFromDeliveriesWhenV68IsInactive(): void
    {
        $provider = $this->createProvider();
        $order = self::createOrder(
            country: self::createCountry(companyTaxEnabled: true, isEu: true),
            skipPrimaryDelivery: true,
        );
        $request = new DocumentGenerationRequest(
            $order->getId(),
            DocumentType::INVOICE,
            [DocumentFormat::PDF],
            '12345',
            documentDate: '2026-05-05T12:00:00+00:00',
        );

        $result = $provider->provideRenderingData(new ProviderInput($order, $request), Context::createDefaultContext());

        static::assertEquals(new \DateTimeImmutable('2026-05-15'), $result->deliveryDate);
    }

    public function testProvideRenderingDataConvertsMutableShippingDateToImmutable(): void
    {
        $provider = $this->createProvider();
        $order = self::createOrder(
            country: self::createCountry(companyTaxEnabled: true, isEu: true),
            shippingDateLatest: new \DateTime('2026-05-15'),
        );
        $request = new DocumentGenerationRequest(
            $order->getId(),
            DocumentType::INVOICE,
            [DocumentFormat::PDF],
            '12345',
            documentDate: '2026-05-05T12:00:00+00:00',
        );

        $result = $provider->provideRenderingData(new ProviderInput($order, $request), Context::createDefaultContext());

        static::assertInstanceOf(\DateTimeImmutable::class, $result->deliveryDate);
        static::assertEquals(new \DateTimeImmutable('2026-05-15'), $result->deliveryDate);
    }

    public static function provideRenderingData(): iterable
    {
        $flag = ['displayAdditionalNoteDelivery' => true];
        $business = CustomerEntity::ACCOUNT_TYPE_BUSINESS;

        $validEuCountry = self::createCountry(
            companyTaxEnabled: true,
            isEu: true
        );

        $validEuCountryNoPatternCheck = self::createCountry(
            companyTaxEnabled: true,
            isEu: true,
            checkVatIdPattern: false
        );

        yield 'intra false - displayAdditionalNoteDelivery flag not set' => [
            'config' => [],
            'order' => self::createOrder(),
            'expectedIntraCommunityDelivery' => false,
        ];

        yield 'intra false - displayAdditionalNoteDelivery flag explicitly false' => [
            'config' => ['displayAdditionalNoteDelivery' => false],
            'order' => self::createOrder(
                accountType: $business,
                country: $validEuCountry,
                vatIds: ['DE123456789']
            ),
            'expectedIntraCommunityDelivery' => false,
        ];

        foreach ([CartPrice::TAX_STATE_NET, CartPrice::TAX_STATE_GROSS] as $taxStatus) {
            yield $taxStatus . ' orders do not carry the exemption note' => [
                'config' => $flag,
                'order' => self::createOrder(
                    accountType: $business,
                    country: $validEuCountryNoPatternCheck,
                    vatIds: ['NL123456789B01'],
                    taxStatus: $taxStatus,
                ),
                'expectedIntraCommunityDelivery' => false,
            ];
        }

        yield 'intra false - flag set, customer is not business' => [
            'config' => $flag,
            'order' => self::createOrder(),
            'expectedIntraCommunityDelivery' => false,
        ];

        yield 'intra false - business customer, order has no deliveries' => [
            'config' => $flag,
            'order' => self::createOrder(accountType: $business),
            'expectedIntraCommunityDelivery' => false,
        ];

        yield 'intra false - delivery exists but shipping address has no country' => [
            'config' => $flag,
            'order' => self::createOrder(
                accountType: $business,
                deliveryWithoutCountry: true
            ),
            'expectedIntraCommunityDelivery' => false,
        ];

        yield 'intra false - country is non-EU' => [
            'config' => $flag,
            'order' => self::createOrder(
                accountType: $business,
                country: self::createCountry(
                    companyTaxEnabled: true,
                    isEu: false
                ),
            ),
            'expectedIntraCommunityDelivery' => false,
        ];

        yield 'intra false - EU country but companyTax disabled' => [
            'config' => $flag,
            'order' => self::createOrder(
                accountType: $business,
                country: self::createCountry(
                    companyTaxEnabled: false,
                    isEu: true
                ),
            ),
            'expectedIntraCommunityDelivery' => false,
        ];

        yield 'intra true - country has checkVatIdPattern disabled' => [
            'config' => $flag,
            'order' => self::createOrder(
                accountType: $business,
                country: $validEuCountryNoPatternCheck,
                vatIds: ['NL123456789B01'],
            ),
            'expectedIntraCommunityDelivery' => true,
        ];

        yield 'intra false - unchecked VAT format still requires a stored VAT ID' => [
            'config' => $flag,
            'order' => self::createOrder(
                accountType: $business,
                country: $validEuCountryNoPatternCheck,
            ),
            'expectedIntraCommunityDelivery' => false,
        ];

        yield 'intra false - all preconditions met but customer has no vatIds' => [
            'config' => $flag,
            'order' => self::createOrder(
                accountType: $business,
                country: $validEuCountry
            ),
            'expectedIntraCommunityDelivery' => false,
        ];

        yield 'intra true - all preconditions met and vatId validates cleanly' => [
            'config' => $flag,
            'order' => self::createOrder(
                accountType: $business,
                country: $validEuCountry,
                vatIds: ['DE123456789']
            ),
            'expectedIntraCommunityDelivery' => true,
        ];
    }

    public function testAVatIdOfAnotherEuMemberStateStillCarriesTheIntraCommunityNote(): void
    {
        static::assertTrue($this->resolveIntraCommunityDelivery(['NL123456789B01']));
    }

    public function testADomesticDeliveryDropsTheIntraCommunityNote(): void
    {
        static::assertFalse($this->resolveIntraCommunityDelivery(['NL123456789B01'], 'DE'));
    }

    public function testAVatIdOfNoEuMemberStateDropsTheIntraCommunityNote(): void
    {
        static::assertFalse($this->resolveIntraCommunityDelivery(['CHE116281838']));
    }

    public function testASingleVatIdOfNoMemberStateDropsTheIntraCommunityNoteForTheWholeList(): void
    {
        static::assertFalse($this->resolveIntraCommunityDelivery(['NL123456789B01', 'INVALID']));
    }

    public function testASellerVatIdDropsTheIntraCommunityNoteWithoutPatternValidation(): void
    {
        static::assertFalse($this->resolveIntraCommunityDelivery(['DE123456789'], checkVatIdPattern: false));
    }

    public function testAForeignVatIdKeepsTheIntraCommunityNoteWithoutPatternValidation(): void
    {
        static::assertTrue($this->resolveIntraCommunityDelivery(['NL123456789B01'], checkVatIdPattern: false));
    }

    public function testAnIntraCommunitySupplyGivesEveryPositionCategoryKAndNamesTheBuyerAndTheDeliveryAddress(): void
    {
        $data = $this->provideIntraCommunitySupplyData(['vatId' => 'DE123456789']);

        $categories = static fn (array $views): array => array_map(static fn (LineItemView|AllowanceChargeView|TaxBreakdownView $view): TaxCategory => $view->taxCategory, $views);
        static::assertSame([TaxCategory::INTRA_COMMUNITY_SUPPLY], $categories($data->lineItems));
        static::assertSame([TaxCategory::INTRA_COMMUNITY_SUPPLY], $categories($data->allowanceCharges));
        static::assertSame([TaxCategory::INTRA_COMMUNITY_SUPPLY], $categories($data->taxBreakdown));
        static::assertSame('FR12345678901', $data->buyer->vatId);
        static::assertSame(TaxCategory::INTRA_COMMUNITY_SUPPLY, $data->taxExemption?->taxCategory);
        static::assertSame('75001', $data->taxExemption->deliveryAddress?->getZipcode());
    }

    public function testWithoutTheVatIdSettingAnIntraCommunitySupplyKeepsTheRateBasedCategory(): void
    {
        $data = $this->provideIntraCommunitySupplyData([]);

        static::assertSame(TaxCategory::ZERO_RATED, $data->lineItems[0]->taxCategory);
        static::assertSame(TaxCategory::ZERO_RATED, $data->allowanceCharges[0]->taxCategory);
        static::assertSame(TaxCategory::ZERO_RATED, $data->taxBreakdown[0]->taxCategory);
        static::assertNull($data->buyer->vatId);
        static::assertNull($data->taxExemption);
    }

    public function testReverseChargeGivesEveryPositionCategoryAEAndNamesTheBuyerWithoutADeliveryAddress(): void
    {
        $data = $this->provideReverseChargeData(['vatId' => 'DE123456789']);

        $categories = static fn (array $views): array => array_map(static fn (LineItemView|AllowanceChargeView|TaxBreakdownView $view): TaxCategory => $view->taxCategory, $views);
        static::assertSame([TaxCategory::REVERSE_CHARGE], $categories($data->lineItems));
        static::assertSame([TaxCategory::REVERSE_CHARGE], $categories($data->allowanceCharges));
        static::assertSame([TaxCategory::REVERSE_CHARGE], $categories($data->taxBreakdown));
        static::assertSame('NL123456789B01', $data->buyer->vatId);
        static::assertSame(TaxCategory::REVERSE_CHARGE, $data->taxExemption?->taxCategory);
        static::assertNull($data->taxExemption->deliveryAddress);
    }

    public function testWithoutTheVatIdSettingReverseChargeKeepsTheRateBasedCategory(): void
    {
        $data = $this->provideReverseChargeData([]);

        static::assertSame(TaxCategory::ZERO_RATED, $data->lineItems[0]->taxCategory);
        static::assertNull($data->buyer->vatId);
        static::assertNull($data->taxExemption);
    }

    #[DataProvider('labelSettingProvider')]
    public function testTheReverseChargeNoteFollowsTheIntraCommunityDeliveryLabel(bool $displayAdditionalNoteDelivery): void
    {
        $data = $this->provideReverseChargeData(['displayAdditionalNoteDelivery' => $displayAdditionalNoteDelivery]);

        static::assertSame($displayAdditionalNoteDelivery, $data->reverseCharge);
        static::assertFalse($data->intraCommunityDelivery);
    }

    public static function labelSettingProvider(): \Generator
    {
        yield 'label on' => [true];
        yield 'label off' => [false];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function provideReverseChargeData(array $config): InvoiceRenderData
    {
        $resolver = static::createStub(IntraCommunityTaxResolver::class);
        $resolver->method('getDocumentNotes')->willReturn([
            'intraCommunityDelivery' => false,
            'reverseCharge' => (bool) ($config['displayAdditionalNoteDelivery'] ?? false),
        ]);
        $resolver->method('getReverseChargeVatId')->willReturn('NL123456789B01');

        return $this->provideTaxFreeData($config, $resolver);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function provideIntraCommunitySupplyData(array $config): InvoiceRenderData
    {
        $resolver = static::createStub(IntraCommunityTaxResolver::class);
        $resolver->method('getDocumentNotes')->willReturn(['intraCommunityDelivery' => false, 'reverseCharge' => false]);
        $resolver->method('getIntraCommunityDelivery')->willReturnCallback(static function (OrderEntity $order): IntraCommunityDelivery {
            $shippingAddress = $order->getPrimaryOrderDelivery()?->getShippingOrderAddress();
            static::assertNotNull($shippingAddress);

            return new IntraCommunityDelivery($shippingAddress, 'FR12345678901');
        });

        return $this->provideTaxFreeData($config, $resolver);
    }

    /**
     * A tax-free product line of 100.00 to a French business customer, delivered to Paris
     *
     * @param array<string, mixed> $config
     */
    private function provideTaxFreeData(array $config, IntraCommunityTaxResolver $resolver): InvoiceRenderData
    {
        $order = self::createOrder(
            accountType: CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            country: self::createCountry(companyTaxEnabled: true, isEu: true, iso: 'FR'),
            vatIds: ['FR12345678901'],
        );
        $shippingAddress = $order->getPrimaryOrderDelivery()?->getShippingOrderAddress();
        static::assertNotNull($shippingAddress);
        $shippingAddress->setZipcode('75001');

        $product = new OrderLineItemEntity();
        $product->setUniqueIdentifier(Uuid::randomHex());
        $product->setType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        $product->setIdentifier('widget');
        $product->setLabel('Widget');
        $product->setPosition(1);
        $product->setQuantity(1);
        $product->setPrice(new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $order->setLineItems(new OrderLineItemCollection([$product]));

        return $this->createProvider($config, $resolver)->provideRenderingData(
            new ProviderInput($order, new DocumentGenerationRequest(
                $order->getId(),
                DocumentType::INVOICE,
                [DocumentFormat::ZUGFERD_XML],
                '12345',
                documentDate: '2026-05-05T12:00:00+00:00',
            )),
            Context::createDefaultContext()
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createProvider(
        array $config = [],
        ?IntraCommunityTaxResolver $intraCommunityTaxResolver = null
    ): InvoiceDataProvider {
        $companyCountry = new CountryEntity();
        $companyCountry->setUniqueIdentifier(self::COMPANY_COUNTRY_ID);
        $companyCountry->setId(self::COMPANY_COUNTRY_ID);

        $countryRepository = new StaticEntityRepository(
            [new CountryCollection([$companyCountry])],
            new CountryDefinition(),
        );

        $documentConfigRepository = new StaticEntityRepository(
            [new DocumentBaseConfigCollection([
                $this->createBaseConfig($config),
            ])],
            new DocumentBaseConfigDefinition(),
        );

        $mediaRepository = new StaticEntityRepository([new MediaCollection()], new MediaDefinition());

        $storage = static::createStub(AppFeatureStorage::class);
        $storage->method('forActiveApps')->willReturn([]);
        $documentTypeRegistry = new DocumentTypeRegistry([new InvoiceDocumentType()], $storage);

        $configLoader = new DocumentConfigLoader(
            $documentConfigRepository,
            $countryRepository,
            $mediaRepository,
            static::createStub(SystemConfigService::class),
            $documentTypeRegistry,
        );

        return new InvoiceDataProvider(
            $configLoader,
            $documentTypeRegistry,
            $intraCommunityTaxResolver ?? new IntraCommunityTaxResolver(
                static::createStub(VatIdPatternProvider::class),
                static::createStub(SystemConfigService::class),
                new ExtensionDispatcher(new EventDispatcher()),
                StaticEntityRepository::of(OrderLineItemCollection::class, [new OrderLineItemCollection()]),
            ),
        );
    }

    /**
     * @param list<string> $vatIds
     */
    private function resolveIntraCommunityDelivery(array $vatIds, ?string $deliveryCountryIso = null, bool $checkVatIdPattern = true): bool
    {
        // Delivered to Belgium unless another member state is given
        $country = self::createCountry(companyTaxEnabled: true, isEu: true, checkVatIdPattern: $checkVatIdPattern, iso: $deliveryCountryIso);
        $country->setVatIdPattern('BE\\d{10}');

        $order = self::createOrder(
            accountType: CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            country: $country,
            vatIds: $vatIds,
        );

        $provider = $this->createProvider(
            ['displayAdditionalNoteDelivery' => true],
            $this->createIntraCommunityTaxResolver()
        );

        return $provider->provideRenderingData(
            new ProviderInput($order, new DocumentGenerationRequest(
                $order->getId(),
                DocumentType::INVOICE,
                [DocumentFormat::PDF],
                '12345',
                documentDate: '2026-05-05T12:00:00+00:00',
            )),
            Context::createDefaultContext()
        )->intraCommunityDelivery;
    }

    /**
     * The shop supplies from Germany, so a Dutch VAT ID is only accepted on a Belgian delivery through
     * the intra-community fallback.
     */
    private function createIntraCommunityTaxResolver(): IntraCommunityTaxResolver
    {
        $sellerCountryId = Uuid::randomHex();

        $euCountries = new CountryCollection([
            $this->createPatternCountry($sellerCountryId, 'DE', 'DE\\d{9}'),
            $this->createPatternCountry(Uuid::randomHex(), 'NL', 'NL\\d{9}B\\d{2}'),
        ]);

        $repository = new StaticEntityRepository([$euCountries], new CountryDefinition());

        $systemConfigService = static::createStub(SystemConfigService::class);
        $systemConfigService->method('getString')->willReturn($sellerCountryId);

        return new IntraCommunityTaxResolver(
            new VatIdPatternProvider($repository),
            $systemConfigService,
            new ExtensionDispatcher(new EventDispatcher()),
            StaticEntityRepository::of(OrderLineItemCollection::class, [new OrderLineItemCollection()]),
        );
    }

    private function createPatternCountry(string $id, string $iso, string $vatIdPattern): CountryEntity
    {
        $country = new CountryEntity();
        $country->setId($id);
        $country->setIso($iso);
        $country->setVatIdPattern($vatIdPattern);
        $country->setIsEu(true);
        $country->setCheckVatIdPattern(true);

        return $country;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createBaseConfig(array $config): DocumentBaseConfigEntity
    {
        $entity = new DocumentBaseConfigEntity();
        $entity->setUniqueIdentifier(Uuid::randomHex());
        $entity->setId(Uuid::randomHex());
        $entity->setGlobal(true);
        $entity->setPageSize('A4');
        $entity->setPageOrientation('portrait');
        $entity->setItemsPerPage(10);
        $entity->setConfig([
            'companyName' => 'Example',
            'companyStreet' => 'Example Street 1',
            'companyZipcode' => '12345',
            'companyCity' => 'Example City',
            'companyCountryId' => self::COMPANY_COUNTRY_ID,
            ...$config,
        ]);

        return $entity;
    }

    /**
     * @param list<string>|null $vatIds
     */
    private static function createOrder(
        ?string $accountType = null,
        ?CountryEntity $country = null,
        ?array $vatIds = null,
        bool $deliveryWithoutCountry = false,
        ?\DateTimeInterface $shippingDateLatest = null,
        bool $skipPrimaryDelivery = false,
        string $taxStatus = CartPrice::TAX_STATE_FREE,
    ): OrderEntity {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setVersionId(Uuid::randomHex());
        $order->setSalesChannelId(Uuid::randomHex());
        $billingAddressId = Uuid::randomHex();
        $order->setBillingAddressId($billingAddressId);
        $order->setLineItems(new OrderLineItemCollection());
        $order->setPrice(new CartPrice(0.0, 0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection(), $taxStatus));
        $order->setTaxStatus($taxStatus);
        $order->setAmountTotal(0.0);
        $order->setAmountNet(0.0);

        $currency = new CurrencyEntity();
        $currency->setUniqueIdentifier(Uuid::randomHex());
        $currency->setIsoCode('EUR');
        $order->setCurrency($currency);

        $billingCountry = new CountryEntity();
        $billingCountry->setUniqueIdentifier(Uuid::randomHex());
        $billingCountry->setIso('DE');
        $billingCountry->setIsEu(true);

        $billingAddress = new OrderAddressEntity();
        $billingAddress->setUniqueIdentifier($billingAddressId);
        $billingAddress->setId($billingAddressId);
        $billingAddress->setCountry($billingCountry);
        $billingAddress->setStreet('');
        $billingAddress->setZipcode('');
        $billingAddress->setCity('');
        $order->setBillingAddress($billingAddress);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setUniqueIdentifier(Uuid::randomHex());
        $orderCustomer->setFirstName('Max');
        $orderCustomer->setLastName('Mustermann');
        $orderCustomer->setEmail('');
        $orderCustomer->setCustomerNumber('');

        if ($accountType !== null) {
            $customer = new CustomerEntity();
            $customer->setAccountType($accountType);
            $orderCustomer->setCustomer($customer);
        }

        if ($vatIds !== null) {
            $orderCustomer->setVatIds($vatIds);
        }

        $order->setOrderCustomer($orderCustomer);

        if ($country !== null || $deliveryWithoutCountry) {
            $address = new OrderAddressEntity();
            $address->setUniqueIdentifier(Uuid::randomHex());

            if ($country !== null) {
                $address->setCountry($country);
            }

            $delivery = new OrderDeliveryEntity();
            $delivery->setUniqueIdentifier(Uuid::randomHex());
            $delivery->setShippingOrderAddress($address);
            $delivery->setShippingDateLatest($shippingDateLatest ?? new \DateTimeImmutable('2026-05-15'));
            $delivery->setShippingCosts(new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

            $order->setDeliveries(new OrderDeliveryCollection([$delivery]));

            if (!$skipPrimaryDelivery) {
                $order->setPrimaryOrderDelivery($delivery);
            }
        }

        return $order;
    }

    private static function createCountry(
        bool $companyTaxEnabled,
        bool $isEu,
        bool $checkVatIdPattern = true,
        ?string $iso = null,
    ): CountryEntity {
        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setIso($iso);
        $country->setIsEu($isEu);
        $country->setCheckVatIdPattern($checkVatIdPattern);
        $country->setCompanyTax(new TaxFreeConfig(enabled: $companyTaxEnabled));

        return $country;
    }

    private static function createProductLineItem(int $position, float $gross, float $tax): OrderLineItemEntity
    {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setIdentifier($lineItem->getId());
        $lineItem->setType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        $lineItem->setLabel('Product');
        $lineItem->setPosition($position);
        $lineItem->setQuantity(1);
        $lineItem->setPrice(new CalculatedPrice(
            $gross,
            $gross,
            new CalculatedTaxCollection([new CalculatedTax($tax, 7.0, $gross)]),
            new TaxRuleCollection(),
        ));

        return $lineItem;
    }
}
