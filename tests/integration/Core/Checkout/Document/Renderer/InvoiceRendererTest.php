<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document\Renderer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\RecalculationService;
use Shopware\Core\Checkout\Cart\Price\Struct\AbsolutePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Validation\VatIdPatternProvider;
use Shopware\Core\Checkout\Document\Event\DocumentTemplateRendererParameterEvent;
use Shopware\Core\Checkout\Document\Event\InvoiceOrdersEvent;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\OrderDocumentCriteriaFactory;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\TaxFreeConfig;
use Shopware\Core\Framework\DataAbstractionLayer\VersionManager;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\CountryAddToSalesChannelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyFormatter;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Integration\Traits\SnapshotTesting;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Checkout\Document\DocumentTrait;

/**
 * @internal
 */
#[Package('after-sales')]
class InvoiceRendererTest extends TestCase
{
    use CountryAddToSalesChannelTestBehaviour;
    use DocumentTrait;
    use SnapshotTesting;

    private SalesChannelContext $salesChannelContext;

    private Context $context;

    private InvoiceRenderer $invoiceRenderer;

    private static string $deLanguageId;

    private static ?\Closure $callback = null;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();

        $priceRuleId = Uuid::randomHex();

        $shippingAddressId = Uuid::randomHex();
        $options = [
            'defaultShippingAddressId' => $shippingAddressId,
        ];

        $additionalAddress = [
            'id' => $shippingAddressId,
            'countryId' => $this->getValidCountryId(),
            'salutationId' => $this->getValidSalutationId(),
            'firstName' => 'Maximilian',
            'lastName' => 'Musterfrau',
            'street' => 'Ebbinghoff 10a',
            'zipcode' => '48624',
            'city' => 'Schöppingen',
        ];

        $this->salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [
                SalesChannelContextService::CUSTOMER_ID => $this->createCustomer($options, $additionalAddress),
            ]
        );

        $this->salesChannelContext->setRuleIds([$priceRuleId]);
        $this->invoiceRenderer = static::getContainer()->get(InvoiceRenderer::class);
        self::$deLanguageId = $this->getDeDeLanguageId();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(Translator::class)->reset();

        parent::tearDown();
    }

    public function testDocumentSnapshot(): void
    {
        $translator = static::getContainer()->get(Translator::class);
        $translator->injectSettings(
            $this->salesChannelContext->getSalesChannelId(),
            $this->salesChannelContext->getLanguageId(),
            'en-GB',
            $this->salesChannelContext->getContext()
        );

        $cart = $this->generateDemoCartWithTaxes([7]);
        $orderId = $this->persistCart($cart);

        static::getContainer()->get('order.repository')->update([
            [
                'id' => $orderId,
                'orderDateTime' => '2023-11-24T12:00:00+00:00',
            ],
        ], $this->context);

        $config = [
            'documentComment' => '<script></script>This is an invoice.',
            'itemsPerPage' => 10,
            'displayHeader' => true,
            'displayFooter' => true,
            'displayPrices' => true,
            'displayPageCount' => true,
            'displayLineItems' => true,
            'displayCompanyAddress' => true,
            'displayReturnAddress' => true,
            'companyName' => 'Example Company',
            'documentDate' => '2023-11-24T12:00:00+00:00',
        ];

        $operationHtml = new DocumentGenerateOperation(
            $orderId,
            HtmlRenderer::FILE_EXTENSION,
            $config
        );

        $processedHtmlTemplate = $this->invoiceRenderer->render(
            [$orderId => $operationHtml],
            $this->context,
            new DocumentRendererConfig()
        );

        $renderedHtml = $processedHtmlTemplate->getSuccess()[$orderId];
        static::assertInstanceOf(RenderedDocument::class, $renderedHtml);

        $contentHtml = $renderedHtml->getContent();
        static::assertIsString($contentHtml);

        $this->assertSnapshot('invoice_renderer_default', [
            [
                'type' => self::TYPE_HTML,
                'actual' => $contentHtml,
            ],
        ]);
    }

    /**
     * @param array<int|string, int> $possibleTaxes
     */
    #[DataProvider('invoiceDataProvider')]
    public function testRender(array $possibleTaxes, ?\Closure $beforeRenderHook, \Closure $assertionCallback): void
    {
        $cart = $this->generateDemoCartWithTaxes($possibleTaxes);
        $orderId = $this->persistCart($cart);

        $operationInvoice = new DocumentGenerateOperation($orderId, HtmlRenderer::FILE_EXTENSION);

        $caughtEvent = null;

        EventHookDispatcher::fromContainer(static::getContainer())->on(InvoiceOrdersEvent::class, static function (InvoiceOrdersEvent $event) use (&$caughtEvent): void {
            $caughtEvent = $event;
        });

        if ($beforeRenderHook instanceof \Closure) {
            $beforeRenderHook($operationInvoice, static::getContainer(), EventHookDispatcher::fromContainer(static::getContainer())->on(...));
        }

        $processedTemplate = $this->invoiceRenderer->render(
            [$orderId => $operationInvoice],
            $this->context,
            new DocumentRendererConfig()
        );

        static::assertInstanceOf(InvoiceOrdersEvent::class, $caughtEvent);
        static::assertCount(1, $caughtEvent->getOperations());
        static::assertSame($operationInvoice, $caughtEvent->getOperations()[$orderId] ?? null);
        static::assertCount(1, $caughtEvent->getOrders());
        $order = $caughtEvent->getOrders()->get($orderId);
        static::assertNotNull($order);

        if ($processedTemplate->getSuccess() !== []) {
            static::assertArrayHasKey($orderId, $processedTemplate->getSuccess());

            $rendered = $processedTemplate->getSuccess()[$orderId];

            static::assertInstanceOf(OrderLineItemCollection::class, $lineItems = $order->getLineItems());
            static::assertInstanceOf(OrderLineItemEntity::class, $firstLineItem = $lineItems->first());
            static::assertInstanceOf(OrderLineItemEntity::class, $lastLineItem = $lineItems->last());
            static::assertStringContainsString($firstLineItem->getLabel(), $rendered->getContent());
            static::assertStringContainsString($lastLineItem->getLabel(), $rendered->getContent());

            $assertionCallback($rendered, $order, static::getContainer());
        } else {
            $assertionCallback($order->getId(), $processedTemplate->getErrors());
        }
    }

    public static function invoiceDataProvider(): \Generator
    {
        $documentDate = (new \DateTime());

        yield 'render with default language' => [
            [7],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container) use ($documentDate): void {
                $operation->assign([
                    'config' => [
                        'displayHeader' => true,
                        'documentDate' => $documentDate->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                        'displayLineItems' => true,
                    ],
                ]);
            },
            static function (RenderedDocument $rendered, OrderEntity $order, ContainerInterface $container) use ($documentDate): void {
                static::assertNotNull($order->getCurrency());

                static::assertStringContainsString(
                    $container->get(CurrencyFormatter::class)->formatCurrencyByLanguage(
                        $order->getAmountTotal(),
                        $order->getCurrency()->getIsoCode(),
                        Context::createDefaultContext()->getLanguageId(),
                        Context::createDefaultContext(),
                    ),
                    $rendered->getContent()
                );

                static::assertNotNull($order->getLanguage());
                static::assertNotNull($locale = $order->getLanguage()->getLocale());
                $formatter = new \IntlDateFormatter($locale->getCode(), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE);
                $formattedDate = $formatter->format($documentDate);

                static::assertNotFalse($formattedDate);
                static::assertStringContainsString(
                    \sprintf('Date %s', $formattedDate),
                    $rendered->getContent()
                );

                static::assertStringContainsString('<html lang="en-GB">', $rendered->getContent());
                static::assertStringContainsString('</html>', $rendered->getContent());
            },
        ];

        yield 'render with different language' => [
            [7],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container) use ($documentDate): void {
                $container->get('order.repository')->upsert([[
                    'id' => $operation->getOrderId(),
                    'languageId' => self::$deLanguageId,
                ]], Context::createDefaultContext());

                $criteria = OrderDocumentCriteriaFactory::create([$operation->getOrderId()]);
                $order = $container->get('order.repository')->search($criteria, Context::createDefaultContext())->getEntities()->get($operation->getOrderId());
                static::assertInstanceOf(OrderEntity::class, $order);

                $context = clone Context::createDefaultContext();
                $context = $context->assign([
                    'languageIdChain' => array_unique(array_filter([self::$deLanguageId, Context::createDefaultContext()->getLanguageId()])),
                ]);
                $delivery = $order->getDeliveries()?->first();
                static::assertNotNull($delivery);
                $shippingMethod = $delivery->getShippingMethod();
                static::assertNotNull($shippingMethod);

                $container->get('shipping_method.repository')->upsert([[
                    'id' => $shippingMethod->getId(),
                    'name' => 'DE express',
                ]], $context);

                $operation->assign([
                    'config' => [
                        'displayHeader' => true,
                        'documentDate' => $documentDate->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                        'displayLineItems' => true,
                    ],
                ]);
            },
            static function (RenderedDocument $rendered, OrderEntity $order, ContainerInterface $container) use ($documentDate): void {
                static::assertNotNull($order->getCurrency());

                static::assertStringContainsString(
                    preg_replace('/\xc2\xa0/', ' ', $container->get(CurrencyFormatter::class)->formatCurrencyByLanguage(
                        $order->getAmountTotal(),
                        $order->getCurrency()->getIsoCode(),
                        self::$deLanguageId,
                        Context::createDefaultContext(),
                    )) ?? '',
                    preg_replace('/\xc2\xa0/', ' ', $rendered->getContent()) ?? ''
                );
                static::assertStringContainsString('DE express', preg_replace('/\xc2\xa0/', ' ', $rendered->getContent()) ?? 'DE express');

                static::assertNotNull($order->getLanguage());
                static::assertNotNull($locale = $order->getLanguage()->getLocale());
                $formatter = new \IntlDateFormatter($locale->getCode(), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE);
                $formattedDate = $formatter->format($documentDate);

                static::assertNotFalse($formattedDate);
                static::assertStringContainsString(
                    \sprintf('Datum %s', $formattedDate),
                    $rendered->getContent()
                );

                static::assertStringContainsString('<html lang="de-DE">', $rendered->getContent());
                static::assertStringContainsString('</html>', $rendered->getContent());
            },
        ];

        yield 'render with syntax error' => [
            [7, 19, 22],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container, \Closure $onEvent): void {
                self::$callback = static function (DocumentTemplateRendererParameterEvent $event): void {
                    throw new \RuntimeException('Errors happened while rendering');
                };

                $onEvent(DocumentTemplateRendererParameterEvent::class, self::$callback);
            },
            static function (string $orderId, array $errors): void {
                static::assertNotNull(self::$callback);
                static::assertNotCount(0, $errors);
                static::assertArrayHasKey($orderId, $errors);

                $error = $errors[$orderId];
                self::assertInstanceOf(\RuntimeException::class, $error);
                static::assertSame(
                    'Errors happened while rendering',
                    $error->getMessage()
                );
            },
        ];

        yield 'render with different taxes' => [
            [7, 19, 22],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container): void {
                $operation->assign([
                    'config' => [
                        'displayLineItems' => true,
                    ],
                ]);
            },
            static function (RenderedDocument $rendered): void {
                foreach ([7, 19, 22] as $possibleTax) {
                    static::assertStringContainsString(
                        \sprintf('plus %d%% VAT', $possibleTax),
                        $rendered->getContent()
                    );
                }
            },
        ];

        yield 'render with shipping address and displayDivergentDeliveryAddress is true' => [
            [7],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container): void {
                $orderId = $operation->getOrderId();
                $criteria = OrderDocumentCriteriaFactory::create([$orderId]);
                $order = $container->get('order.repository')->search($criteria, Context::createDefaultContext())->getEntities()->get($orderId);
                static::assertInstanceOf(OrderEntity::class, $order);
                $country = $order->getDeliveries()?->getShippingAddress()->getCountries()->first();
                self::assertNotNull($country);
                $country->setCompanyTax(new TaxFreeConfig(true, Defaults::CURRENCY, 0));

                $container->get('country.repository')->update([[
                    'id' => $country->getId(),
                    'companyTax' => ['enabled' => true, 'currencyId' => Defaults::CURRENCY, 'amount' => 0],
                ]], Context::createDefaultContext());
                $companyPhone = '123123123';
                $vatIds = ['VAT-123123'];

                static::assertNotNull($order->getOrderCustomer());
                $container->get('customer.repository')->update([[
                    'id' => $order->getOrderCustomer()->getCustomerId(),
                    'vatIds' => $vatIds,
                ]], Context::createDefaultContext());

                $operation->assign([
                    'config' => [
                        'displayLineItems' => true,
                        'itemsPerPage' => 10,
                        'displayFooter' => true,
                        'displayHeader' => true,
                        'executiveDirector' => 'Max Mustermann',
                        'displayDivergentDeliveryAddress' => true,
                        'companyPhone' => $companyPhone,
                        'displayAdditionalNoteDelivery' => true,
                        'deliveryCountries' => [$country->getId()],
                    ],
                ]);
            },
            static function (RenderedDocument $rendered, OrderEntity $order): void {
                static::assertNotNull($orderDeliveries = $order->getDeliveries());
                $shippingAddress = $orderDeliveries->getShippingAddress()->first();
                static::assertNotNull($shippingAddress);

                $rendered = $rendered->getContent();

                static::assertNotNull($shippingAddress->getZipcode());

                static::assertStringContainsString('Shipping address', $rendered);
                static::assertStringContainsString($shippingAddress->getStreet(), $rendered);
                static::assertStringContainsString($shippingAddress->getCity(), $rendered);
                static::assertStringContainsString($shippingAddress->getFirstName(), $rendered);
                static::assertStringContainsString($shippingAddress->getLastName(), $rendered);
                static::assertStringContainsString($shippingAddress->getZipcode(), $rendered);
                static::assertStringContainsString('123123123', $rendered);
            },
        ];

        yield 'render with displayDivergentDeliveryAddress is false' => [
            [7],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container): void {
                $orderId = $operation->getOrderId();
                $criteria = OrderDocumentCriteriaFactory::create([$orderId]);

                $order = $container->get('order.repository')
                    ->search($criteria, Context::createDefaultContext())->getEntities()->get($orderId);
                static::assertInstanceOf(OrderEntity::class, $order);

                static::assertNotNull($order->getOrderCustomer());
                $container->get('customer.repository')->update([[
                    'id' => $order->getOrderCustomer()->getCustomerId(),
                    'vatIds' => ['VAT-123123'],
                ]], Context::createDefaultContext());

                $operation->assign([
                    'config' => [
                        'displayDivergentDeliveryAddress' => false,
                        'displayLineItems' => true,
                        'displayFooter' => true,
                        'displayHeader' => true,
                    ],
                ]);
            },
            static function (RenderedDocument $rendered, OrderEntity $order): void {
                $rendered = $rendered->getContent();
                static::assertNotNull($orderDeliveries = $order->getDeliveries());
                $shippingAddress = $orderDeliveries->getShippingAddress()->first();
                static::assertInstanceOf(OrderAddressEntity::class, $shippingAddress);
                $country = $shippingAddress->getCountry();
                static::assertNotNull($country);

                static::assertNotNull($country->getName());
                static::assertNotNull($shippingAddress->getZipcode());

                static::assertStringNotContainsString($shippingAddress->getFirstName(), $rendered);
                static::assertStringNotContainsString($shippingAddress->getLastName(), $rendered);
            },
        ];

        yield 'render customer VAT-ID with displayCustomerVatId is checked' => [
            [7],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container): void {
                $orderId = $operation->getOrderId();
                $criteria = OrderDocumentCriteriaFactory::create([$orderId]);

                $order = $container->get('order.repository')
                    ->search($criteria, Context::createDefaultContext())->getEntities()->get($orderId);
                static::assertInstanceOf(OrderEntity::class, $order);

                static::assertNotNull($order->getOrderCustomer());
                $container->get('order.repository')->update([[
                    'id' => $orderId,
                    'orderCustomer' => [
                        'id' => $order->getOrderCustomer()->getId(),
                        'vatIds' => ['VAT-123123'],
                    ],
                ]], Context::createDefaultContext());

                $orderAddress = $order->getDeliveries()?->first()?->getShippingOrderAddress();

                static::assertNotNull($orderAddress);
                static::assertNotNull($orderAddress->getCountry());

                $container->get('country.repository')->upsert([[
                    'id' => $orderAddress->getCountry()->getId(),
                    'companyTax' => ['amount' => 0, 'enabled' => true, 'currencyId' => Context::createDefaultContext()->getCurrencyId()],
                ]], Context::createDefaultContext());

                $operation->assign([
                    'config' => [
                        'displayLineItems' => true,
                        'displayHeader' => true,
                        'displayCustomerVatId' => true,
                        'displayAdditionalNoteDelivery' => false,
                    ],
                ]);
            },
            static function (RenderedDocument $rendered, OrderEntity $order): void {
                static::assertNotNull($order->getAddresses());
                static::assertNotNull($order->getOrderCustomer());

                $rendered = $rendered->getContent();

                $vatIds = $order->getOrderCustomer()->getVatIds();
                static::assertNotNull($vatIds);

                $vatId = $vatIds[0];

                static::assertStringContainsString("VAT Reg.No: $vatId", $rendered);
            },
        ];

        yield 'render customer VAT-ID with displayCustomerVatId unchecked' => [
            [7],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container): void {
                $orderId = $operation->getOrderId();
                $criteria = OrderDocumentCriteriaFactory::create([$orderId]);

                $order = $container->get('order.repository')
                    ->search($criteria, Context::createDefaultContext())->getEntities()->get($orderId);
                static::assertInstanceOf(OrderEntity::class, $order);

                static::assertNotNull($order->getOrderCustomer());
                $container->get('order.repository')->update([[
                    'id' => $orderId,
                    'orderCustomer' => [
                        'id' => $order->getOrderCustomer()->getId(),
                        'vatIds' => ['VAT-123123'],
                    ],
                ]], Context::createDefaultContext());

                $orderAddress = $order->getDeliveries()?->first()?->getShippingOrderAddress();

                static::assertNotNull($orderAddress);
                static::assertNotNull($orderAddress->getCountry());

                $container->get('country.repository')->upsert([[
                    'id' => $orderAddress->getCountry()->getId(),
                    'companyTax' => ['amount' => 0, 'enabled' => true, 'currencyId' => Context::createDefaultContext()->getCurrencyId()],
                ]], Context::createDefaultContext());

                $operation->assign([
                    'config' => [
                        'displayLineItems' => true,
                        'displayHeader' => true,
                        'displayFooter' => false,
                        'displayCustomerVatId' => false,
                        'displayAdditionalNoteDelivery' => false,
                    ],
                ]);
            },
            static function (RenderedDocument $rendered, OrderEntity $order): void {
                static::assertNotNull($order->getAddresses());
                static::assertNotNull($order->getOrderCustomer());

                $rendered = $rendered->getContent();

                static::assertNotNull($order->getOrderCustomer()->getVatIds());

                static::assertStringNotContainsString('VAT Reg.No:', $rendered);
            },
        ];

        yield 'render with customer VAT-ID is null' => [
            [7],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container): void {
                $orderId = $operation->getOrderId();
                $criteria = OrderDocumentCriteriaFactory::create([$orderId]);

                $order = $container->get('order.repository')
                    ->search($criteria, Context::createDefaultContext())->getEntities()->get($orderId);
                static::assertInstanceOf(OrderEntity::class, $order);

                static::assertNotNull($order->getOrderCustomer());
                $container->get('order.repository')->update([[
                    'id' => $orderId,
                    'orderCustomer' => [
                        'id' => $order->getOrderCustomer()->getId(),
                        'vatIds' => [],
                    ],
                ]], Context::createDefaultContext());

                $orderAddress = $order->getDeliveries()?->first()?->getShippingOrderAddress();

                static::assertNotNull($orderAddress);
                static::assertNotNull($orderAddress->getCountry());

                $container->get('country.repository')->upsert([[
                    'id' => $orderAddress->getCountry()->getId(),
                    'companyTax' => ['amount' => 0, 'enabled' => true, 'currencyId' => Context::createDefaultContext()->getCurrencyId()],
                ]], Context::createDefaultContext());

                $operation->assign([
                    'config' => [
                        'displayLineItems' => true,
                        'displayFooter' => false,
                        'displayHeader' => true,
                        'displayCustomerVatId' => true,
                        'displayAdditionalNoteDelivery' => true,
                    ],
                ]);
            },
            static function (RenderedDocument $rendered, OrderEntity $order): void {
                static::assertNotNull($order->getAddresses());
                static::assertNotNull($order->getOrderCustomer());

                $rendered = $rendered->getContent();

                static::assertCount(0, $order->getOrderCustomer()->getVatIds() ?? []);

                static::assertStringNotContainsString('VAT Reg.No:', $rendered);
            },
        ];

        yield 'render with credit item' => [
            [7],
            static function (DocumentGenerateOperation $operation, ContainerInterface $container): void {
                $context = Context::createDefaultContext();
                $orderId = $operation->getOrderId();

                $versionId = $container->get('order.repository')->createVersion($orderId, $context, 'DRAFT');
                $versionContext = $context->createWithVersionId($versionId);

                // add credit line item to order
                $creditLineItemId = Uuid::randomHex();
                $creditLineItem = new LineItem(
                    $creditLineItemId,
                    LineItem::CREDIT_LINE_ITEM_TYPE,
                    null,
                    1
                );
                $creditLineItem->setLabel('credit-item-1');
                $creditLineItem->setPriceDefinition(new AbsolutePriceDefinition(-20.0));

                $container->get(RecalculationService::class)->addCustomLineItem(
                    $orderId,
                    $creditLineItem,
                    $versionContext,
                );

                // merge the version changes back into LIVE-ORDER-VERSION
                $container->get(VersionManager::class)
                    ->merge($versionId, WriteContext::createFromContext($context));

                $operation->assign([
                    'config' => [
                        'displayLineItems' => true,
                    ],
                ]);
            },
            static function (RenderedDocument $rendered): void {
                $rendered = $rendered->getContent();
                static::assertStringContainsString('credit-item-1', $rendered);
            },
        ];
    }

    public function testRenderKeepsTranslatedNamesWhenTheContentLanguageHasNoTranslations(): void
    {
        $orderId = $this->persistCart($this->generateDemoCartWithTaxes([7]));

        $localeId = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT LOWER(HEX(id)) FROM locale WHERE code = :code', ['code' => 'it-IT']);
        $contentLanguageId = Uuid::randomHex();
        static::getContainer()->get('language.repository')->create([
            ['id' => $contentLanguageId, 'name' => 'Content', 'localeId' => $localeId, 'translationCodeId' => $localeId],
        ], $this->context);

        $adminContext = clone $this->context;
        $adminContext->assign(['languageIdChain' => [$contentLanguageId, Defaults::LANGUAGE_SYSTEM]]);

        $orders = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(InvoiceOrdersEvent::class, static function (InvoiceOrdersEvent $event) use (&$orders): void {
            $orders = $event->getOrders();
        });

        $this->invoiceRenderer->render(
            [$orderId => new DocumentGenerateOperation($orderId, HtmlRenderer::FILE_EXTENSION)],
            $adminContext,
            new DocumentRendererConfig()
        );

        $order = $orders?->get($orderId);
        static::assertNotNull($order);
        static::assertSame(Defaults::LANGUAGE_SYSTEM, $order->getLanguageId());
        static::assertNotNull($order->getDeliveries()?->first()?->getShippingMethod()?->getTranslation('name'));
        static::assertNotNull($order->getPrimaryOrderTransaction()?->getPaymentMethod()?->getTranslation('name'));
        static::assertNotNull($order->getAddresses()?->first()?->getCountry()?->getTranslation('name'));
    }

    public function testRenderLoadsTheOrderInItsLanguageAndItsParentLanguageWhateverTheContentLanguage(): void
    {
        $orderId = $this->persistCart($this->generateDemoCartWithTaxes([7]));

        $localeId = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT LOWER(HEX(id)) FROM locale WHERE code = :code', ['code' => 'it-IT']);
        $parentLanguageId = Uuid::randomHex();
        $orderLanguageId = Uuid::randomHex();
        $contentLanguageId = Uuid::randomHex();
        $language = ['localeId' => $localeId, 'translationCodeId' => $localeId];
        static::getContainer()->get('language.repository')->create([
            ['id' => $parentLanguageId, 'name' => 'Parent', ...$language],
            ['id' => $orderLanguageId, 'name' => 'Order', 'parentId' => $parentLanguageId, ...$language],
            ['id' => $contentLanguageId, 'name' => 'Content', ...$language],
        ], $this->context);

        static::getContainer()->get('order.repository')->update([
            ['id' => $orderId, 'languageId' => $orderLanguageId],
        ], $this->context);

        $shippingMethodId = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT LOWER(HEX(shipping_method_id)) FROM order_delivery WHERE order_id = :id', ['id' => Uuid::fromHexToBytes($orderId)]);
        static::getContainer()->get('shipping_method.repository')->update([[
            'id' => $shippingMethodId,
            'translations' => [
                $parentLanguageId => ['name' => 'Parent express'],
                $contentLanguageId => ['name' => 'Content express'],
            ],
        ]], $this->context);

        $adminContext = clone $this->context;
        $adminContext->assign(['languageIdChain' => [$contentLanguageId, Defaults::LANGUAGE_SYSTEM]]);

        $orders = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(InvoiceOrdersEvent::class, static function (InvoiceOrdersEvent $event) use (&$orders): void {
            $orders = $event->getOrders();
        });

        $this->invoiceRenderer->render(
            [$orderId => new DocumentGenerateOperation($orderId, HtmlRenderer::FILE_EXTENSION)],
            $adminContext,
            new DocumentRendererConfig()
        );

        $order = $orders?->get($orderId);
        static::assertNotNull($order);
        static::assertSame('Parent express', $order->getDeliveries()?->first()?->getShippingMethod()?->getTranslation('name'));
    }

    public function testCreateNewOrderVersionId(): void
    {
        $cart = $this->generateDemoCartWithTaxes([7]);
        $orderId = $this->persistCart($cart);

        $operationInvoice = new DocumentGenerateOperation($orderId);

        static::assertSame($operationInvoice->getOrderVersionId(), Defaults::LIVE_VERSION);
        static::assertTrue($this->orderVersionExists($orderId, $operationInvoice->getOrderVersionId()));

        $this->invoiceRenderer->render(
            [$orderId => $operationInvoice],
            $this->context,
            new DocumentRendererConfig()
        );

        static::assertNotSame($operationInvoice->getOrderVersionId(), Defaults::LIVE_VERSION);
        static::assertTrue($this->orderVersionExists($orderId, $operationInvoice->getOrderVersionId()));
    }

    #[DataProvider('invoiceDataProviderTestAddressBasedVatDisplay')]
    public function testRenderDocumentUsesExpectedAddressForVatDisplay(
        bool $billingCompanyTaxEnabled,
        bool $billingCountryIsConfigured,
        bool $shippingCompanyTaxEnabled,
        bool $shippingCountryIsEu,
        string $expectedTaxState
    ): void {
        $customer = $this->salesChannelContext->getCustomer();
        static::assertNotNull($customer);
        $billingCountryId = $this->getCountryIdByIsoCode('DE');
        $shippingCountryId = $this->getCountryIdByIsoCode('NL');
        $this->addCountriesToSalesChannel([$shippingCountryId]);

        static::getContainer()->get('customer_address.repository')->update([
            [
                'id' => $customer->getDefaultBillingAddressId(),
                'countryId' => $billingCountryId,
            ],
            [
                'id' => $customer->getDefaultShippingAddressId(),
                'countryId' => $shippingCountryId,
            ],
        ], Context::createDefaultContext());

        static::getContainer()->get('country.repository')->update([
            [
                'id' => $billingCountryId,
                'companyTax' => [
                    'enabled' => $billingCompanyTaxEnabled,
                    'amount' => 0,
                    'currencyId' => Context::createDefaultContext()->getCurrencyId(),
                ],
            ],
            [
                'id' => $shippingCountryId,
                'active' => true,
                'shippingAvailable' => true,
                'isEu' => $shippingCountryIsEu,
                'checkVatIdPattern' => false,
                'customerTax' => ['enabled' => false, 'amount' => 0, 'currencyId' => Defaults::CURRENCY],
                'companyTax' => [
                    'enabled' => $shippingCompanyTaxEnabled,
                    'amount' => 0,
                    'currencyId' => Context::createDefaultContext()->getCurrencyId(),
                ],
            ],
        ], Context::createDefaultContext());

        $this->upsertBaseConfig([
            'displayAdditionalNoteDelivery' => true,
            'displayCustomerVatId' => false,
            'displayHeader' => true,
            'displayLineItems' => true,
            'displayPrices' => true,
            'deliveryCountries' => $billingCountryIsConfigured ? [$billingCountryId] : [],
            'fileTypes' => ['pdf', 'html'],
        ], InvoiceRenderer::TYPE);

        static::getContainer()->get('customer.repository')->update([[
            'id' => $customer->getId(),
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'vatIds' => ['NL123456789B01'],
        ]], Context::createDefaultContext());
        static::getContainer()->get(SystemConfigService::class)->set(
            IntraCommunityTaxResolver::SELLER_COUNTRY_CONFIG_KEY,
            $this->getAnotherEuCountryId('NL')
        );
        static::getContainer()->get(VatIdPatternProvider::class)->reset();
        static::getContainer()->get(IntraCommunityTaxResolver::class)->reset();

        $ruleIds = $this->salesChannelContext->getRuleIds();
        $this->salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [SalesChannelContextService::CUSTOMER_ID => $customer->getId()]
        );
        $this->salesChannelContext->setRuleIds($ruleIds);

        $cart = $this->generateDemoCartWithTaxes([7]);
        static::assertSame($expectedTaxState, $cart->getPrice()->getTaxStatus());
        $orderId = $this->persistCart($cart);
        $order = static::getContainer()->get('order.repository')->search(
            OrderDocumentCriteriaFactory::create([$orderId]),
            Context::createDefaultContext()
        )->getEntities()->get($orderId);
        static::assertInstanceOf(OrderEntity::class, $order);
        static::assertSame($expectedTaxState, $order->getPrice()->getTaxStatus());
        static::assertSame(['NL123456789B01'], $order->getOrderCustomer()?->getVatIds());
        $invoice = new DocumentGenerateOperation($orderId, HtmlRenderer::FILE_EXTENSION);

        $rendered = $this->invoiceRenderer->render(
            [$orderId => $invoice],
            $this->context,
            new DocumentRendererConfig()
        );

        $content = $rendered->getSuccess()[$orderId]->getContent();
        $isIntraCommunityDelivery = $shippingCompanyTaxEnabled && $shippingCountryIsEu;
        $shouldDisplayVatId = $isIntraCommunityDelivery
            || (!Feature::isActive('v6.8.0.0') && $billingCompanyTaxEnabled && $billingCountryIsConfigured);

        if ($shouldDisplayVatId) {
            static::assertStringContainsString('VAT Reg.No: NL123456789B01', $content);
        } else {
            static::assertStringNotContainsString('VAT Reg.No: NL123456789B01', $content);
        }

        if (!$shouldDisplayVatId && $expectedTaxState === CartPrice::TAX_STATE_GROSS) {
            static::assertStringContainsString('Incl. VAT', $content);
        } else {
            static::assertStringNotContainsString('Incl. VAT', $content);
        }
    }

    public static function invoiceDataProviderTestAddressBasedVatDisplay(): \Generator
    {
        yield 'billing address matches, shipping company tax is disabled' => [
            'billingCompanyTaxEnabled' => true,
            'billingCountryIsConfigured' => true,
            'shippingCompanyTaxEnabled' => false,
            'shippingCountryIsEu' => true,
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'billing address matches, shipping country is not in the EU' => [
            'billingCompanyTaxEnabled' => true,
            'billingCountryIsConfigured' => true,
            'shippingCompanyTaxEnabled' => true,
            'shippingCountryIsEu' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];

        yield 'billing country is not configured, shipping address matches' => [
            'billingCompanyTaxEnabled' => true,
            'billingCountryIsConfigured' => false,
            'shippingCompanyTaxEnabled' => true,
            'shippingCountryIsEu' => true,
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];

        yield 'billing company tax is disabled, shipping address matches' => [
            'billingCompanyTaxEnabled' => false,
            'billingCountryIsConfigured' => true,
            'shippingCompanyTaxEnabled' => true,
            'shippingCountryIsEu' => true,
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];
    }

    #[DataProvider('invoiceDataProviderTestIntraCommunityDeliveryLabel')]
    public function testRenderDocumentDisplayOfIntraCommunityDeliveryLabel(
        string $customerType,
        bool $enableIntraCommunityDeliveryLabel,
        bool $enableTaxFreeB2bOption,
        bool $isEuMember,
        bool $validateVat,
        string $vatNumber,
        bool $sellsFromTheDeliveryCountry,
        bool $shouldDisplay,
        string $expectedTaxState
    ): void {
        $customer = $this->salesChannelContext->getCustomer();
        static::assertNotNull($customer);
        $countryId = $this->getCountryIdByIsoCode('DE');
        static::getContainer()->get('customer.repository')->update([[
            'id' => $customer->getId(),
            'accountType' => $customerType,
            'vatIds' => [$vatNumber],
        ]], Context::createDefaultContext());
        static::getContainer()->get('customer_address.repository')->update([
            [
                'id' => $customer->getDefaultBillingAddressId(),
                'countryId' => $countryId,
            ],
            [
                'id' => $customer->getDefaultShippingAddressId(),
                'countryId' => $countryId,
            ],
        ], Context::createDefaultContext());

        $data = [
            'displayAdditionalNoteDelivery' => $enableIntraCommunityDeliveryLabel,
            'displayCustomerVatId' => false,
            'displayHeader' => true,
            'displayLineItems' => true,
            'displayPrices' => true,
            'fileTypes' => ['pdf', 'html'],
        ];

        $this->upsertBaseConfig($data, InvoiceRenderer::TYPE);

        static::getContainer()->get('country.repository')->update([[
            'id' => $countryId,
            'isEu' => $isEuMember,
            'checkVatIdPattern' => $validateVat,
            'vatIdPattern' => 'DE\d{9}',
            'customerTax' => ['amount' => 0, 'enabled' => false, 'currencyId' => Defaults::CURRENCY],
            'companyTax' => ['amount' => 0, 'enabled' => $enableTaxFreeB2bOption, 'currencyId' => Defaults::CURRENCY],
        ]], Context::createDefaultContext());

        // A supply that stays inside the shop's own member state is domestic and never carries the note,
        // so every cross-border case has to supply from another member state
        static::getContainer()->get(SystemConfigService::class)->set(
            IntraCommunityTaxResolver::SELLER_COUNTRY_CONFIG_KEY,
            $sellsFromTheDeliveryCountry ? $countryId : $this->getAnotherEuCountryId('DE')
        );

        static::getContainer()->get(VatIdPatternProvider::class)->reset();
        static::getContainer()->get(IntraCommunityTaxResolver::class)->reset();
        $ruleIds = $this->salesChannelContext->getRuleIds();
        $this->salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [SalesChannelContextService::CUSTOMER_ID => $customer->getId()]
        );
        $this->salesChannelContext->setRuleIds($ruleIds);

        $cart = $this->generateDemoCartWithTaxes([7]);
        static::assertSame($expectedTaxState, $cart->getPrice()->getTaxStatus());
        $orderId = $this->persistCart($cart);
        $order = static::getContainer()->get('order.repository')->search(
            OrderDocumentCriteriaFactory::create([$orderId]),
            Context::createDefaultContext()
        )->getEntities()->get($orderId);
        static::assertInstanceOf(OrderEntity::class, $order);
        static::assertSame($expectedTaxState, $order->getPrice()->getTaxStatus());
        static::assertSame([$vatNumber], $order->getOrderCustomer()?->getVatIds());
        $invoice = new DocumentGenerateOperation($orderId, HtmlRenderer::FILE_EXTENSION);

        $rendered = $this->invoiceRenderer->render(
            [$orderId => $invoice],
            $this->context,
            new DocumentRendererConfig()
        );

        $data = $rendered->getSuccess();
        static::assertNotCount(0, $data);

        if ($shouldDisplay) {
            static::assertStringContainsString('Intra-community delivery (EU)', $data[$orderId]->getContent());
            static::assertStringContainsString("VAT Reg.No: $vatNumber", $data[$orderId]->getContent());
            static::assertStringNotContainsString('Incl. VAT', $data[$orderId]->getContent());
        } else {
            static::assertStringNotContainsString('Intra-community delivery (EU)', $data[$orderId]->getContent());
            static::assertStringNotContainsString('VAT Reg.No:', $data[$orderId]->getContent());
            if ($expectedTaxState === CartPrice::TAX_STATE_GROSS) {
                static::assertStringContainsString('Incl. VAT', $data[$orderId]->getContent());
            } else {
                static::assertStringNotContainsString('Incl. VAT', $data[$orderId]->getContent());
            }
        }
    }

    public static function invoiceDataProviderTestIntraCommunityDeliveryLabel(): \Generator
    {
        yield 'should not be displayed because the option is disabled' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => false,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => false,
            'vatNumber' => 'DE123456789',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];

        yield 'should be displayed because all necessary options are set' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => false,
            'vatNumber' => 'DE123456789',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => true,
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];

        yield 'should not be displayed because customer account is no B2B account' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => false,
            'vatNumber' => 'DE123456789',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'shall not be displayed cause customer shipping country is not in "member country" list' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => false,
            'validateVat' => false,
            'vatNumber' => 'DE123456789',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];

        yield 'should be displayed because VAT number is valid' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => true,
            'vatNumber' => 'DE123456789',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => true,
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];

        yield 'should not be displayed because VAT number is invalid' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => true,
            'vatNumber' => 'invalid',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'should be displayed because the VAT ID belongs to another EU member state' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => true,
            'vatNumber' => 'NL123456789B01',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => true,
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];

        yield 'should not be displayed because the VAT ID belongs to no EU member state' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => true,
            'vatNumber' => 'CHE116281838',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'should not be displayed because the goods stay in the shop\'s own member state' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => true,
            'vatNumber' => 'NL123456789B01',
            'sellsFromTheDeliveryCountry' => true,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'should not be displayed for a domestic supply carrying the delivery country\'s own VAT ID' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => true,
            'vatNumber' => 'DE123456789',
            'sellsFromTheDeliveryCountry' => true,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'should not be displayed for a domestic supply while the VAT ID pattern check is off' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => true,
            'isEuMember' => true,
            'validateVat' => false,
            'vatNumber' => 'DE123456789',
            'sellsFromTheDeliveryCountry' => true,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'should not be displayed because B2B tax exemption is disabled' => [
            'customerType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'enableIntraCommunityDeliveryLabel' => true,
            'enableTaxFreeB2bOption' => false,
            'isEuMember' => true,
            'validateVat' => true,
            'vatNumber' => 'NL123456789B01',
            'sellsFromTheDeliveryCountry' => false,
            'shouldDisplay' => false,
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];
    }

    /**
     * @return string the id of an EU member state the goods are not delivered to
     */
    private function getAnotherEuCountryId(?string $deliveryCountryIso): string
    {
        return $this->getCountryIdByIsoCode($deliveryCountryIso === 'BE' ? 'NL' : 'BE');
    }
}
