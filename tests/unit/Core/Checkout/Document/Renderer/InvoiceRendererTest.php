<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Renderer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Validation\VatIdPatternProvider;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentConfigLoader;
use Shopware\Core\Checkout\Document\Service\DocumentFileRendererRegistry;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigDefinition;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigEntity;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\TestOrderDocumentNumberGenerator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\TaxFreeConfig;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\Locale\LocaleEntity;
use Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 *
 * @phpstan-type OrderSettings array{accountType: string, isCountryCompanyTaxFree: bool, setOrderDelivery: bool, setShippingCountry: bool, setEuCountry: bool, shouldCheckVatIdPattern?: bool, validVat?: bool, domesticSupply?: bool, taxStatus?: string}
 * @phpstan-type InvoiceConfig array{displayAdditionalNoteDelivery: bool, fileTypes: array<string>}
 */
#[Package('after-sales')]
#[CoversClass(InvoiceRenderer::class)]
class InvoiceRendererTest extends TestCase
{
    private const COUNTRY_ID = 'country-id';

    /**
     * @param OrderSettings $orderSettings
     * @param InvoiceConfig $config
     */
    #[DataProvider('configDataProvider')]
    public function testRenderIsAllowIntraCommunityDelivery(
        array $orderSettings,
        array $config,
        bool $expectedResult
    ): void {
        $context = Context::createDefaultContext();

        $order = $this->createOrder($orderSettings);
        $orderId = $order->getId();
        $orderCollection = new OrderCollection([$order]);
        $orderSearchResult = new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, $orderCollection, null, new Criteria(), $context);

        $documentConfigSearchResult = $this->createDocumentConfigSearchResult($config, $context);

        $documentConfigRepository = static::createStub(EntityRepository::class);
        $documentConfigRepository->method('search')->willReturn($documentConfigSearchResult);

        $documentConfigLoaderMock = new DocumentConfigLoader($documentConfigRepository, static::createStub(EntityRepository::class));

        $ordersLanguageId = [
            [
                'language_id' => Defaults::LANGUAGE_SYSTEM,
                'ids' => $orderId,
            ],
        ];
        $connectionMock = static::createStub(Connection::class);
        $connectionMock->method('fetchAllAssociative')->willReturn($ordersLanguageId);

        $orderRepositoryMock = static::createStub(EntityRepository::class);
        $orderRepositoryMock->method('search')->willReturn($orderSearchResult);

        $vatIdPatternProvider = static::createStub(VatIdPatternProvider::class);
        // The shop supplies from the delivery country only for a domestic supply
        $vatIdPatternProvider->method('getMemberStateOfCountry')->willReturn(($orderSettings['domesticSupply'] ?? false) ? 'DE' : null);
        $vatIdPatternProvider->method('matches')->willReturn($orderSettings['validVat'] ?? false);

        $invoiceRenderer = new InvoiceRenderer(
            $orderRepositoryMock,
            $documentConfigLoaderMock,
            static::createStub(EventDispatcherInterface::class),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $connectionMock,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            new IntraCommunityTaxResolver(
                $vatIdPatternProvider,
                static::createStub(SystemConfigService::class),
                new ExtensionDispatcher(new EventDispatcher()),
                StaticEntityRepository::of(OrderLineItemCollection::class, [new OrderLineItemCollection()]),
            ),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $operations = [
            $orderId => new DocumentGenerateOperation(
                $orderId
            ),
        ];

        $result = $invoiceRenderer->render($operations, $context, new DocumentRendererConfig());

        $successResults = $result->getSuccess();
        static::assertCount(1, $successResults);
        static::assertCount(0, $result->getErrors());
        static::assertArrayHasKey($orderId, $successResults);

        static::assertNotNull($successResults[$orderId]->getOrder());
        static::assertNotNull($successResults[$orderId]->getContext());
        static::assertSame($successResults[$orderId]->getTemplate(), '@Framework/documents/invoice.html.twig');

        if ($expectedResult) {
            static::assertTrue($successResults[$orderId]->getConfig()['intraCommunityDelivery']);
        } else {
            static::assertFalse($successResults[$orderId]->getConfig()['intraCommunityDelivery']);
        }
    }

    public function testLanguageIdChainAssignedCorrectly(): void
    {
        $contentLanguageId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $context->assign(['languageIdChain' => [$contentLanguageId, Defaults::LANGUAGE_SYSTEM]]);

        $order = $this->createOrder([
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'isCountryCompanyTaxFree' => true,
            'setOrderDelivery' => true,
            'setShippingCountry' => true,
            'setEuCountry' => true,
        ]);

        $orderId = $order->getId();
        $orderCollection = new OrderCollection([$order]);
        $DELanguageId = Uuid::randomHex();
        $DEParentLanguageId = Uuid::randomHex();

        $ordersLanguageId = [
            [
                'language_id' => $DELanguageId,
                'parent_id' => $DEParentLanguageId,
                'ids' => $orderId,
            ],
            [
                'language_id' => Defaults::LANGUAGE_SYSTEM,
                'parent_id' => null,
                'ids' => $orderId,
            ],
        ];

        $connectionMock = static::createStub(Connection::class);
        $connectionMock->method('fetchAllAssociative')->willReturn($ordersLanguageId);

        /** @var list<list<string>> $languageIdChains */
        $languageIdChains = [];

        $recordLanguageIdChain = static function (Criteria $criteria, Context $context) use (&$languageIdChains, $orderCollection): OrderCollection {
            $languageIdChains[] = $context->getLanguageIdChain();

            return $orderCollection;
        };
        $orderRepositoryMock = StaticEntityRepository::of(OrderCollection::class, [$recordLanguageIdChain, $recordLanguageIdChain]);

        $invoiceRenderer = new InvoiceRenderer(
            $orderRepositoryMock,
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $connectionMock,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            static::createStub(IntraCommunityTaxResolver::class),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $operations = [
            $orderId => new DocumentGenerateOperation(
                $orderId
            ),
        ];

        $invoiceRenderer->render($operations, $context, new DocumentRendererConfig());

        static::assertSame([
            [$DELanguageId, $DEParentLanguageId, Defaults::LANGUAGE_SYSTEM],
            [Defaults::LANGUAGE_SYSTEM],
        ], $languageIdChains);
    }

    public function testDoNotForceDocumentCreation(): void
    {
        $context = Context::createDefaultContext();

        $document = new DocumentEntity();
        $document->setId(Uuid::randomHex());

        $order = $this->createOrder([
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'isCountryCompanyTaxFree' => true,
            'setOrderDelivery' => true,
            'setShippingCountry' => true,
            'setEuCountry' => true,
        ]);

        $order->setDocuments(new DocumentCollection([$document]));

        $orderId = $order->getId();
        $orderCollection = new OrderCollection([$order]);
        $orderSearchResult = new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, $orderCollection, null, new Criteria(), $context);

        $connectionMock = static::createStub(Connection::class);
        $connectionMock->method('fetchAllAssociative')->willReturn([
            [
                'language_id' => Defaults::LANGUAGE_SYSTEM,
                'ids' => $orderId,
            ],
        ]);

        $orderRepositoryMock = static::createStub(EntityRepository::class);
        $orderRepositoryMock->method('search')->willReturn($orderSearchResult);

        $documentConfigLoaderMock = new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class));

        $invoiceRenderer = new InvoiceRenderer(
            $orderRepositoryMock,
            $documentConfigLoaderMock,
            static::createStub(EventDispatcherInterface::class),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $connectionMock,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            static::createStub(IntraCommunityTaxResolver::class),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $operations = [
            $orderId => new DocumentGenerateOperation(
                $orderId,
                FileTypes::PDF,
                ['forceDocumentCreation' => false],
            ),
        ];

        $result = $invoiceRenderer->render($operations, $context, new DocumentRendererConfig());

        $successResults = $result->getSuccess();

        static::assertCount(0, $successResults);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('documentNumberOfATestOrderProvider')]
    public function testTestOrderClaimsNoNumberRangeValue(array $config, string $expectedNumber): void
    {
        $context = Context::createDefaultContext();

        $order = $this->createOrder([
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'isCountryCompanyTaxFree' => false,
            'setOrderDelivery' => false,
            'setShippingCountry' => false,
            'setEuCountry' => false,
        ]);
        $order->setOrderNumber('10001');
        $order->setIsTest(true);

        $orderRepository = static::createStub(EntityRepository::class);
        $orderRepository->method('search')->willReturn(
            new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, new OrderCollection([$order]), null, new Criteria(), $context)
        );

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([['language_id' => Defaults::LANGUAGE_SYSTEM, 'ids' => $order->getId()]]);

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->never())->method('getValue');

        $invoiceRenderer = new InvoiceRenderer(
            $orderRepository,
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(EventDispatcherInterface::class),
            $numberRangeValueGenerator,
            $connection,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            static::createStub(IntraCommunityTaxResolver::class),
            new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection()])),
        );

        $result = $invoiceRenderer->render(
            [$order->getId() => new DocumentGenerateOperation($order->getId(), config: $config)],
            $context,
            new DocumentRendererConfig()
        );

        static::assertSame([], $result->getErrors());
        static::assertSame($expectedNumber, $result->getOrderSuccess($order->getId())?->getNumber());
    }

    /**
     * @return iterable<string, array{config: array<string, mixed>, expectedNumber: string}>
     */
    public static function documentNumberOfATestOrderProvider(): iterable
    {
        yield 'the number comes from the order number' => ['config' => [], 'expectedNumber' => 'TEST-10001'];
        yield 'a number given in the config still wins' => ['config' => ['documentNumber' => 'CUSTOM-1'], 'expectedNumber' => 'CUSTOM-1'];
    }

    public static function configDataProvider(): \Generator
    {
        yield 'will return true because all necessary configs are made' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => true,
                'setShippingCountry' => true,
                'setEuCountry' => true,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => true,
        ];

        foreach ([CartPrice::TAX_STATE_NET, CartPrice::TAX_STATE_GROSS] as $taxStatus) {
            yield $taxStatus . ' orders do not carry the exemption note' => [
                'orderSettings' => [
                    'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                    'isCountryCompanyTaxFree' => true,
                    'setOrderDelivery' => true,
                    'setShippingCountry' => true,
                    'setEuCountry' => true,
                    'taxStatus' => $taxStatus,
                ],
                'config' => [
                    'displayAdditionalNoteDelivery' => true,
                    'fileTypes' => ['pdf', 'html'],
                ],
                'expectedResult' => false,
            ];
        }

        yield 'will return false because customer is no B2B customer' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => true,
                'setShippingCountry' => true,
                'setEuCountry' => true,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => false,
        ];

        yield 'saved tax-free order keeps the note after company tax is disabled' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => false,
                'setOrderDelivery' => true,
                'setShippingCountry' => true,
                'setEuCountry' => true,
                'taxStatus' => CartPrice::TAX_STATE_FREE,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => true,
        ];

        yield 'will return false because customer address is not part of "Member countries"' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => true,
                'setShippingCountry' => true,
                'setEuCountry' => false,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => false,
        ];

        yield 'will return false because "intra-Community delivery" label is not activated' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => true,
                'setShippingCountry' => true,
                'setEuCountry' => true,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => false,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => false,
        ];

        yield 'will return false because no order-deliveries exist' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => false,
                'setShippingCountry' => false,
                'setEuCountry' => true,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => false,
        ];

        yield 'will return false because no shipping-country is set' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => true,
                'setShippingCountry' => false,
                'setEuCountry' => true,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => false,
        ];

        yield 'will return false because the goods stay in the shop\'s own member state' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => true,
                'setShippingCountry' => true,
                'setEuCountry' => true,
                'shouldCheckVatIdPattern' => true,
                'validVat' => true,
                'domesticSupply' => true,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => false,
        ];

        yield 'will return false because VAT is invalid' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => true,
                'setShippingCountry' => true,
                'setEuCountry' => true,
                'shouldCheckVatIdPattern' => true,
                'validVat' => false,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => false,
        ];

        yield 'will return true because VAT is valid' => [
            'orderSettings' => [
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'isCountryCompanyTaxFree' => true,
                'setOrderDelivery' => true,
                'setShippingCountry' => true,
                'setEuCountry' => true,
                'shouldCheckVatIdPattern' => true,
                'validVat' => true,
            ],
            'config' => [
                'displayAdditionalNoteDelivery' => true,
                'fileTypes' => ['pdf', 'html'],
            ],
            'expectedResult' => true,
        ];
    }

    /**
     * @param OrderSettings $orderSettings
     */
    private function createOrder(array $orderSettings): OrderEntity
    {
        $orderDeliverId = Uuid::randomHex();

        $salesChannelId = Uuid::randomHex();
        $salesChannelEntity = new SalesChannelEntity();
        $salesChannelEntity->setId($salesChannelId);

        $language = new LanguageEntity();
        $language->setId('language-test-id');
        $localeEntity = new LocaleEntity();
        $localeEntity->setCode('en-GB');
        $language->setLocale($localeEntity);

        $orderId = Uuid::randomHex();
        $order = new OrderEntity();
        $order->setId($orderId);
        $order->setVersionId(Defaults::LIVE_VERSION);
        $order->setSalesChannelId($salesChannelId);
        $order->setLanguage($language);
        $order->setLanguageId('language-test-id');
        $taxStatus = $orderSettings['taxStatus'] ?? CartPrice::TAX_STATE_FREE;
        $order->setTaxStatus($taxStatus);
        $order->setPrice(new CartPrice(0.0, 0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection(), $taxStatus));

        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setAccountType($orderSettings['accountType']);
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setOrder($order);
        $orderCustomer->setCustomer($customer);
        $orderCustomer->setVatIds(['VAT123']);
        $order->setOrderCustomer($orderCustomer);
        $order->setPrimaryOrderDeliveryId($orderDeliverId);

        if ($orderSettings['setOrderDelivery']) {
            $delivery = new OrderDeliveryEntity();
            $delivery->setId($orderDeliverId);
            $deliveries = new OrderDeliveryCollection([$delivery]);
            $order->setDeliveries($deliveries);
            $order->setPrimaryOrderDelivery($delivery);
        }

        if ($orderSettings['setShippingCountry'] && $orderSettings['setOrderDelivery']) {
            $country = new CountryEntity();
            $country->setId(self::COUNTRY_ID);
            $country->setIso('DE');
            if ($orderSettings['setEuCountry']) {
                $country->setIsEu(true);
            } else {
                $country->setIsEu(false);
            }
            $country->setCompanyTax(new TaxFreeConfig($orderSettings['isCountryCompanyTaxFree'], Defaults::CURRENCY, 0));
            $address = new OrderAddressEntity();
            $address->setCountry($country);
            $country->setCheckVatIdPattern($orderSettings['shouldCheckVatIdPattern'] ?? false);
            $country->setVatIdPattern('VAT\\d+');
            $delivery->setShippingOrderAddress($address);
        }

        return $order;
    }

    /**
     * @param InvoiceConfig $config
     *
     * @return EntitySearchResult<DocumentBaseConfigCollection>
     */
    private function createDocumentConfigSearchResult(array $config, Context $context): EntitySearchResult
    {
        $documentBaseConfigEntity = new DocumentBaseConfigEntity();
        $documentBaseConfigEntity->setId(Uuid::randomHex());

        $documentBaseConfigSalesChannel = new DocumentBaseConfigSalesChannelEntity();
        $documentBaseConfigSalesChannel->setId(Uuid::randomHex());

        $documentBaseConfigEntity->setSalesChannels(new DocumentBaseConfigSalesChannelCollection([$documentBaseConfigSalesChannel]));
        $documentBaseConfigEntity->setConfig($config);
        $documentBaseConfigCollection = new DocumentBaseConfigCollection([$documentBaseConfigEntity]);

        return new EntitySearchResult(
            DocumentBaseConfigDefinition::ENTITY_NAME,
            1,
            $documentBaseConfigCollection,
            null,
            new Criteria(),
            $context
        );
    }
}
