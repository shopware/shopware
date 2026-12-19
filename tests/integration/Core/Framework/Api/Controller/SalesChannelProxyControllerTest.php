<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\CartPersister;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Content\Flow\Dispatching\BufferedFlowExecutor;
use Shopware\Core\Content\Flow\Events\FlowSendMailActionEvent;
use Shopware\Core\Content\Product\Cart\ProductCartProcessor;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\EventListener\Acl\CreditOrderLineItemListener;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Collector\RuleConditionRegistry;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\DeliveryTime\DeliveryTimeEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Integration\Helper\MailEventListener;
use Shopware\Core\Test\Integration\Traits\Promotion\PromotionTestFixtureBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\Rule\TrueRule;
use Shopware\Core\Test\TestDefaults;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class SalesChannelProxyControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    use PromotionTestFixtureBehaviour;

    /**
     * @var EntityRepository<PromotionCollection>
     */
    protected EntityRepository $promotionRepository;

    private Context $context;

    /**
     * @var EntityRepository<SalesChannelCollection>
     */
    private EntityRepository $salesChannelRepository;

    /**
     * @var EntityRepository<CustomerCollection>
     */
    private EntityRepository $customerRepository;

    private Connection $connection;

    private SalesChannelContextPersister $contextPersister;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->salesChannelRepository = static::getContainer()->get('sales_channel.repository');
        $this->promotionRepository = static::getContainer()->get('promotion.repository');
        $this->context = Context::createDefaultContext();
        $this->customerRepository = static::getContainer()->get('customer.repository');
        $this->connection = static::getContainer()->get(Connection::class);
        $eventDispatcher = new EventDispatcher();
        $this->contextPersister = new SalesChannelContextPersister($this->connection, $eventDispatcher, static::getContainer()->get(CartPersister::class), new NativeClock());
        $this->ids = new IdsCollection();
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('checkoutProxyRoutesProvider')]
    public function testCheckoutProxyRoutesRequirePrivileges(string $method, string $path, array $payload, string $requiredPrivilege): void
    {
        $browser = $this->getBrowser(true, [], []);
        $browser->jsonRequest($method, $path, $payload, [
            'HTTP_SW_CONTEXT_TOKEN' => Uuid::randomHex(),
        ]);

        $content = (string) $browser->getResponse()->getContent();
        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode(), $content);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $response['errors'][0]['code'] ?? null, $content);
        static::assertStringContainsString($requiredPrivilege, $response['errors'][0]['detail'] ?? '', $content);
    }

    /**
     * @return \Generator<string, array{string, string, array<string, mixed>, string}>
     */
    public static function checkoutProxyRoutesProvider(): \Generator
    {
        yield 'access Store API through proxy' => [
            'GET',
            '/api/_proxy/store-api/' . Uuid::randomHex() . '/product',
            [],
            'sales_channel:read',
        ];

        yield 'create order' => [
            'POST',
            '/api/_proxy-order/' . Uuid::randomHex(),
            [],
            'order:create',
        ];

        yield 'modify shipping costs' => [
            'PATCH',
            '/api/_proxy/modify-shipping-costs',
            [
                'salesChannelId' => Uuid::randomHex(),
                'shippingCosts' => [
                    'unitPrice' => 1,
                    'totalPrice' => 1,
                ],
            ],
            'order:update',
        ];

        yield 'disable automatic promotions' => [
            'PATCH',
            '/api/_proxy/disable-automatic-promotions',
            ['salesChannelId' => Uuid::randomHex()],
            'order:update',
        ];

        yield 'enable automatic promotions' => [
            'PATCH',
            '/api/_proxy/enable-automatic-promotions',
            ['salesChannelId' => Uuid::randomHex()],
            'order:update',
        ];
    }

    public function testProxyWithInvalidSalesChannelId(): void
    {
        $this->getBrowser()->request('GET', $this->getUrl(Uuid::randomHex(), '/product'));

        $response = $this->getBrowser()->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertSame('FRAMEWORK__INVALID_SALES_CHANNEL', $response['errors'][0]['code'] ?? null);
    }

    public function testProxyCallToSalesChannelApi(): void
    {
        $salesChannel = $this->createSalesChannel();

        $this->getBrowser()->request('GET', $this->getUrl($salesChannel['id'], '/product'));

        $response = $this->getBrowser()->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayNotHasKey('errors', $response);
    }

    public function testOnlyNonContextHeadersAreCopied(): void
    {
        $salesChannel = $this->createSalesChannel();
        $uuid = Uuid::randomHex();

        $this->getBrowser()->request(
            'GET',
            $this->getUrl($salesChannel['id'], '/product'),
            [],
            [],
            [
                'HTTP_SW_CONTEXT_TOKEN' => $uuid,
                'HTTP_SW_LANGUAGE_ID' => $uuid,
                'HTTP_SW_VERSION_ID' => $uuid,
            ]
        );

        static::assertSame($uuid, $this->getBrowser()->getRequest()->headers->get('sw-context-token'));
        static::assertSame($uuid, $this->getBrowser()->getRequest()->headers->get('sw-language-id'));
        static::assertSame($uuid, $this->getBrowser()->getRequest()->headers->get('sw-version-id'));
        self::assertImplicitContextTokenHeader($this->getBrowser()->getResponse(), $uuid);
        static::assertSame($uuid, $this->getBrowser()->getResponse()->headers->get('sw-language-id'));
        static::assertSame($uuid, $this->getBrowser()->getResponse()->headers->get('sw-version-id'));
    }

    public function testOnlyDefinedHeadersAreCopied(): void
    {
        $salesChannel = $this->createSalesChannel();

        $this->getBrowser()->request(
            'GET',
            $this->getUrl($salesChannel['id'], '/product'),
            [],
            [],
            [
                'HTTP_SW_CUSTOM_HEADER' => 'foo',
            ]
        );

        static::assertSame('foo', $this->getBrowser()->getRequest()->headers->get('sw-custom-header'));
        static::assertArrayNotHasKey('sw-custom-header', $this->getBrowser()->getResponse()->headers->all());
    }

    public function testDifferentLanguage(): void
    {
        $langId = Uuid::randomHex();
        $salesChannel = $this->createSalesChannel();
        $this->createLanguage($langId, $salesChannel['id']);

        $this->assertTranslation(
            ['name' => 'not translated', 'translated' => ['name' => 'not translated']],
            [
                'translations' => [
                    Defaults::LANGUAGE_SYSTEM => ['name' => 'not translated'],
                    $langId => ['name' => 'translated'],
                ],
            ],
            $salesChannel['id'],
            Defaults::LANGUAGE_SYSTEM
        );

        $this->assertTranslation(
            ['name' => 'translated', 'translated' => ['name' => 'translated']],
            [
                'translations' => [
                    Defaults::LANGUAGE_SYSTEM => ['name' => 'not translated'],
                    $langId => ['name' => 'translated'],
                ],
            ],
            $salesChannel['id'],
            $langId
        );

        $this->assertTranslation(
            ['name' => 'translated', 'translated' => ['name' => 'translated']],
            [
                'translations' => [
                    Defaults::LANGUAGE_SYSTEM => ['name' => 'not translated'],
                    $langId => ['name' => 'translated'],
                ],
            ],
            $salesChannel['id'],
            $langId
        );
    }

    public function testUpdatingPromotionAfterUpdateProductLineItem(): void
    {
        $salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        $productId = Uuid::randomHex();
        $promotionCode = 'BF99';

        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL);

        $this->addProduct($browser, TestDefaults::SALES_CHANNEL, $productId);

        // Save promotion to database
        $this->createTestFixturePercentagePromotion(Uuid::randomHex(), $promotionCode, 100, null, static::getContainer());

        // Add promotion code to our cart (not existing in DB)
        $this->addPromotionCodeByAPI($browser, TestDefaults::SALES_CHANNEL, $promotionCode);

        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

        $this->updateLineItemQuantity($browser, TestDefaults::SALES_CHANNEL, $cart['lineItems'][0]['id'], 3);

        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);
        static::assertCount(2, $cart['lineItems']);
    }

    public function testSwitchCustomerWithoutSalesChannelId(): void
    {
        $salesChannelContextFactory = static::getContainer()->get(SalesChannelContextFactory::class);
        $salesChannelContext = $salesChannelContextFactory->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
        $customerId = $this->createCustomer($salesChannelContext, 'info@example.com');

        $this->getBrowser()->request('PATCH', $this->getRootProxyUrl('/switch-customer'), [
            'customerId' => $customerId,
        ]);

        $response = $this->getBrowser()->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertCount(1, $response['errors']);
        static::assertSame('FRAMEWORK__API_SALES_CHANNEL_ID_PARAMETER_IS_MISSING', $response['errors'][0]['code'] ?? null);
    }

    public function testSwitchCustomerWithInvalidChannelId(): void
    {
        $salesChannelId = Uuid::randomHex();
        $salesChannelContextFactory = static::getContainer()->get(SalesChannelContextFactory::class);
        $salesChannelContext = $salesChannelContextFactory->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
        $customerId = $this->createCustomer($salesChannelContext, 'info@example.com');
        $this->getBrowser()->request('PATCH', $this->getRootProxyUrl('/switch-customer'), [
            'salesChannelId' => $salesChannelId,
            'customerId' => $customerId,
        ]);

        $response = $this->getBrowser()->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertCount(1, $response['errors']);
        static::assertSame('FRAMEWORK__INVALID_SALES_CHANNEL', $response['errors'][0]['code'] ?? null);
    }

    public function testSwitchCustomerWithoutCustomerId(): void
    {
        $salesChannel = $this->createSalesChannel();

        $this->getBrowser()->request('PATCH', $this->getRootProxyUrl('/switch-customer'), [
            'salesChannelId' => $salesChannel['id'],
        ]);

        $response = $this->getBrowser()->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertSame('FRAMEWORK__API_SALES_CHANNEL_ID_PARAMETER_IS_MISSING', $response['errors'][0]['code'] ?? null);
    }

    public function testSwitchCustomerWithInvalidCustomerId(): void
    {
        $salesChannel = $this->createSalesChannel();
        static::assertIsString($salesChannel['id']);

        $contextToken = Uuid::randomHex();
        $browser = $this->createCart($salesChannel['id'], $contextToken);

        $browser->request('PATCH', $this->getRootProxyUrl('/switch-customer'), [
            'salesChannelId' => $salesChannel['id'],
            'customerId' => Uuid::randomHex(),
            'permissions' => [CheckoutPermissions::SKIP_PRODUCT_STOCK_VALIDATION],
        ]);

        $response = $browser->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertCount(1, $response['errors']);
        static::assertSame('/customerId', $response['errors'][0]['source']['pointer']);

        $payload = $this->contextPersister->load($contextToken, $salesChannel['id']);
        static::assertArrayNotHasKey(
            CheckoutPermissions::SKIP_PRODUCT_STOCK_VALIDATION,
            $payload[SalesChannelContextService::PERMISSIONS] ?? []
        );
    }

    public function testSwitchCustomer(): void
    {
        $salesChannel = $this->createSalesChannel();

        $salesChannelContextFactory = static::getContainer()->get(SalesChannelContextFactory::class);
        $salesChannelContext = $salesChannelContextFactory->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
        $customerId = $this->createCustomer($salesChannelContext, 'info@example.com');

        $browser = $this->createCart($salesChannel['id']);

        $browser->request('PATCH', $this->getRootProxyUrl('/switch-customer'), [
            'salesChannelId' => $salesChannel['id'],
            'customerId' => $customerId,
        ]);

        $response = $this->getBrowser()->getResponse();

        $contextTokenHeaderName = $this->getContextTokenHeaderName();
        $contextToken = $browser->getServerParameter($contextTokenHeaderName);
        static::assertIsString($contextToken);
        self::assertImplicitContextTokenHeader($response, $contextToken);

        static::assertIsString($salesChannel['id']);
        // assert customer is updated in database
        $payload = $this->contextPersister->load($contextToken, $salesChannel['id']);
        static::assertArrayHasKey('customerId', $payload);
        static::assertSame($customerId, $payload['customerId']);
        static::assertArrayHasKey('permissions', $payload);
        static::assertArrayHasKey('allowProductPriceOverwrites', $payload['permissions']);
        static::assertTrue($payload['permissions']['allowProductPriceOverwrites']);
    }

    public function testSwitchCustomerOnlyPersistsAllowedPermissions(): void
    {
        $salesChannel = $this->createSalesChannel();
        static::assertIsString($salesChannel['id']);

        $salesChannelContextFactory = static::getContainer()->get(SalesChannelContextFactory::class);
        $salesChannelContext = $salesChannelContextFactory->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
        $customerId = $this->createCustomer($salesChannelContext, 'info@example.com');

        $permissions = [
            CheckoutPermissions::ALLOW_PRODUCT_PRICE_OVERWRITES,
            CheckoutPermissions::SKIP_PRODUCT_STOCK_VALIDATION,
        ];

        $browser = $this->createCart($salesChannel['id']);

        $browser->request('PATCH', $this->getRootProxyUrl('/switch-customer'), [
            'salesChannelId' => $salesChannel['id'],
            'customerId' => $customerId,
            'permissions' => $permissions,
        ]);

        // assert permissions exist in payload
        $contextToken = $browser->getServerParameter($this->getContextTokenHeaderName());
        static::assertIsString($contextToken);
        $payload = $this->contextPersister->load($contextToken, $salesChannel['id']);
        static::assertArrayHasKey('permissions', $payload);
        static::assertSame([
            CheckoutPermissions::ALLOW_PRODUCT_PRICE_OVERWRITES => true,
        ], $payload['permissions']);
    }

    public function testModifyShippingCostsWithoutChannelId(): void
    {
        $this->getBrowser()->request('PATCH', $this->getRootProxyUrl('/modify-shipping-costs'), [
            'shippingCosts' => [
                'unitPrice' => 20,
                'totalPrice' => 20,
            ],
        ]);

        $response = $this->getBrowser()->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertSame('FRAMEWORK__API_SALES_CHANNEL_ID_PARAMETER_IS_MISSING', $response['errors'][0]['code'] ?? null);
    }

    public function testModifyShippingCostsWithoutShippingCosts(): void
    {
        $salesChannel = $this->createSalesChannel();
        $browser = $this->getBrowser();
        $browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', Uuid::randomHex());
        $browser->request('PATCH', $this->getRootProxyUrl('/modify-shipping-costs'), [
            'shippingCosts' => [],
            'salesChannelId' => $salesChannel['id'],
        ]);

        $response = $browser->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertCount(2, $response['errors']);
        static::assertSame('/unitPrice', $response['errors'][0]['source']['pointer']);
        static::assertSame('/totalPrice', $response['errors'][1]['source']['pointer']);
    }

    public function testModifyShippingCostsWithInvalidShippingCosts(): void
    {
        $salesChannel = $this->createSalesChannel();
        $browser = $this->getBrowser();
        $browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', Uuid::randomHex());
        $browser->request('PATCH', $this->getRootProxyUrl('/modify-shipping-costs'), [
            'shippingCosts' => [
                'unitPrice' => 'not_numeric',
                'totalPrice' => -10,
            ],
            'salesChannelId' => $salesChannel['id'],
        ]);

        $response = $browser->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        // symfony/validator 7.4.26 also reports a non-numeric value as not greater than or equal to 0
        $pointers = array_column(array_column($response['errors'], 'source'), 'pointer');
        static::assertSame(['/unitPrice', '/totalPrice'], array_values(array_unique($pointers)));
    }

    public function testModifyShippingCosts(): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();
        $productId = Uuid::randomHex();
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());
        $this->addProduct($browser, TestDefaults::SALES_CHANNEL, $productId);

        $browser->jsonRequest(
            'PATCH',
            $this->getRootProxyUrl('/modify-shipping-costs'),
            [
                'shippingCosts' => [
                    'unitPrice' => 20,
                    'totalPrice' => 20,
                ],
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
            ],
        );

        $response = $this->getBrowser()->getResponse();
        $contextToken = $browser->getServerParameter($this->getContextTokenHeaderName());
        static::assertIsString($contextToken);

        // assert response format
        self::assertImplicitContextTokenHeader($response, $contextToken);

        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

        // assert shipping costs in cart
        static::assertArrayHasKey('unitPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(20, $cart['deliveries'][0]['shippingCosts']['unitPrice']);

        static::assertArrayHasKey('totalPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(20, $cart['deliveries'][0]['shippingCosts']['totalPrice']);

        // create a new shipping method and request to change
        $shippingMethodId = $this->createShippingMethod();

        $browser->jsonRequest(
            'PATCH',
            $this->getUrl(TestDefaults::SALES_CHANNEL, '/context'),
            [
                'shippingMethodId' => $shippingMethodId,
            ]
        );

        // assert response format
        $response = $this->getBrowser()->getResponse();
        $contextToken = $browser->getServerParameter($this->getContextTokenHeaderName());
        static::assertIsString($contextToken);
        self::assertImplicitContextTokenHeader($response, $contextToken);

        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

        // assert shipping method in cart is changed but shipping costs in cart is not changed
        static::assertArrayHasKey('name', $cart['deliveries'][0]['shippingMethod']);
        static::assertSame('Test shipping method', $cart['deliveries'][0]['shippingMethod']['name']);

        static::assertArrayHasKey('unitPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(20, $cart['deliveries'][0]['shippingCosts']['unitPrice']);

        static::assertArrayHasKey('totalPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(20, $cart['deliveries'][0]['shippingCosts']['totalPrice']);
    }

    public function testModifyShippingWith0Costs(): void
    {
        $shippingMethodId = Uuid::randomHex();

        static::getContainer()->get('shipping_method.repository')->create([
            [
                'id' => $shippingMethodId,
                'name' => 'Example shipping',
                'technicalName' => 'shipping_test',
                'availabilityRule' => ['name' => 'test', 'priority' => 1],
                'deliveryTime' => ['name' => 'test', 'min' => 1, 'max' => 1, 'unit' => 'day'],
                'taxType' => ShippingMethodEntity::TAX_TYPE_AUTO,
                'prices' => [
                    [
                        'currencyPrice' => [
                            [
                                'currencyId' => Defaults::CURRENCY,
                                'gross' => 5,
                                'linked' => false,
                                'net' => 5,
                            ],
                        ],
                        'quantityStart' => 1,
                        'shippingMethodId' => $shippingMethodId,
                    ],
                ],
                'active' => true,
            ],
        ], $this->context);

        $this->salesChannelRepository->update([
            [
                'id' => TestDefaults::SALES_CHANNEL,
                'shippingMethodId' => $shippingMethodId,
            ],
        ], $this->context);

        $salesChannelContext = $this->createDefaultSalesChannelContext();

        $productId = Uuid::randomHex();
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());
        $this->addProduct($browser, TestDefaults::SALES_CHANNEL, $productId);

        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

        // assert shipping method in cart is changed but shipping costs in cart is not changed
        static::assertArrayHasKey('name', $cart['deliveries'][0]['shippingMethod']);
        static::assertSame('Example shipping', $cart['deliveries'][0]['shippingMethod']['name']);

        static::assertArrayHasKey('unitPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(5, $cart['deliveries'][0]['shippingCosts']['unitPrice']);

        static::assertArrayHasKey('totalPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(5, $cart['deliveries'][0]['shippingCosts']['totalPrice']);

        $browser->jsonRequest(
            'PATCH',
            $this->getRootProxyUrl('/modify-shipping-costs'),
            [
                'shippingCosts' => [
                    'unitPrice' => 0,
                    'totalPrice' => 0,
                ],
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
            ]
        );

        $response = $this->getBrowser()->getResponse();
        $contextToken = $browser->getServerParameter($this->getContextTokenHeaderName());
        static::assertIsString($contextToken);

        // assert response format
        self::assertImplicitContextTokenHeader($response, $contextToken);

        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

        // assert shipping costs in cart
        static::assertArrayHasKey('unitPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(0, $cart['deliveries'][0]['shippingCosts']['unitPrice']);

        static::assertArrayHasKey('totalPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(0, $cart['deliveries'][0]['shippingCosts']['totalPrice']);
    }

    public function testModifyShippingCostsManuallyInCaseCartIsEmpty(): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();

        $payload = $this->contextPersister->load($salesChannelContext->getToken(), $salesChannelContext->getSalesChannelId());
        $payload[SalesChannelContextService::PERMISSIONS][ProductCartProcessor::ALLOW_PRODUCT_PRICE_OVERWRITES] = true;
        $this->contextPersister->save($salesChannelContext->getToken(), $payload, $salesChannelContext->getSalesChannelId());

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL);

        $firstProductId = $this->ids->get('p1');
        $secondProductId = $this->ids->get('p2');
        $this->createTestFixtureProduct($firstProductId, 119, 19, static::getContainer(), $salesChannelContext);
        $this->createTestFixtureProduct($secondProductId, 200, 10, static::getContainer(), $salesChannelContext);

        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $firstProductId,
            'label' => $firstProductId,
            'referencedId' => $firstProductId,
            'quantity' => 1,
            'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => 100,
                'taxRules' => [[
                    'taxRate' => 19,
                    'percentage' => 100,
                ]],
                'type' => 'quantity',
            ],
        ], $salesChannelContext->getToken());

        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $secondProductId,
            'label' => $secondProductId,
            'referencedId' => $firstProductId,
            'quantity' => 1,
            'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => 100,
                'taxRules' => [[
                    'taxRate' => 10,
                    'percentage' => 100,
                ]],
                'type' => 'quantity',
            ],
        ], $salesChannelContext->getToken());

        $this->modifyShippingCostsManually($browser, 20, $salesChannelContext->getToken());

        $cart = $this->getStoreApiCart($browser, TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

        $shippingCosts = $cart['deliveries'][0]['shippingCosts'];

        // shipping costs are now based on manual value, tax rate will be mixed
        static::assertArrayHasKey('unitPrice', $shippingCosts);
        static::assertSame(20, $shippingCosts['unitPrice']);

        static::assertArrayHasKey('totalPrice', $shippingCosts);
        static::assertSame(20, $shippingCosts['totalPrice']);

        static::assertCount(2, $shippingCosts['calculatedTaxes']);
        static::assertSame(19, $shippingCosts['calculatedTaxes'][0]['taxRate']);
        static::assertSame(10, $shippingCosts['calculatedTaxes'][1]['taxRate']);

        // using store-api through proxy to remove all items in cart
        $this->storeAPIRemoveLineItems($browser, [$firstProductId, $secondProductId], $salesChannelContext->getToken());

        $cart = $this->getStoreApiCart($browser, TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());
        static::assertSame([], $cart['deliveries']);

        // adding a new product item to cart.
        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $firstProductId,
            'label' => $firstProductId,
            'referencedId' => $firstProductId,
            'quantity' => 1,
            'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => 100,
                'taxRules' => [[
                    'taxRate' => 19,
                    'percentage' => 100,
                ]],
                'type' => 'quantity',
            ],
        ], $salesChannelContext->getToken());

        $cart = $this->getStoreApiCart($browser, TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

        // after re-adding a line item, there is one tax rate and the manual shipping costs are restored.
        $shippingCosts = $cart['deliveries'][0]['shippingCosts'];

        static::assertArrayHasKey('unitPrice', $shippingCosts);
        static::assertSame(20, $shippingCosts['unitPrice']);

        static::assertArrayHasKey('totalPrice', $shippingCosts);
        static::assertSame(20, $shippingCosts['totalPrice']);

        static::assertCount(1, $shippingCosts['calculatedTaxes']);
        static::assertSame(19, $shippingCosts['calculatedTaxes'][0]['taxRate']);
    }

    public function testModifyShippingCostsManuallyInCaseCartIsNotEmpty(): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();

        $payload = $this->contextPersister->load($salesChannelContext->getToken(), $salesChannelContext->getSalesChannelId());
        $payload[SalesChannelContextService::PERMISSIONS][ProductCartProcessor::ALLOW_PRODUCT_PRICE_OVERWRITES] = true;
        $this->contextPersister->save($salesChannelContext->getToken(), $payload, $salesChannelContext->getSalesChannelId());

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL);

        $firstProductId = $this->ids->get('p1');
        $secondProductId = $this->ids->get('p2');
        $this->createTestFixtureProduct($firstProductId, 119, 19, static::getContainer(), $salesChannelContext);
        $this->createTestFixtureProduct($secondProductId, 200, 10, static::getContainer(), $salesChannelContext);

        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $firstProductId,
            'label' => $firstProductId,
            'referencedId' => $firstProductId,
            'quantity' => 1,
            'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => 100,
                'taxRules' => [[
                    'taxRate' => 19,
                    'percentage' => 100,
                ]],
                'type' => 'quantity',
            ],
        ], $salesChannelContext->getToken());

        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $secondProductId,
            'label' => $secondProductId,
            'referencedId' => $firstProductId,
            'quantity' => 1,
            'type' => LineItem::CREDIT_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => -100,
                'type' => 'absolute',
            ],
        ], $salesChannelContext->getToken());

        $this->modifyShippingCostsManually($browser, 20, $salesChannelContext->getToken());

        $cart = $this->getStoreApiCart($browser, TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

        $shippingCosts = $cart['deliveries'][0]['shippingCosts'];

        // shipping costs are now based on manual value, there is one tax rate
        static::assertArrayHasKey('unitPrice', $shippingCosts);
        static::assertSame(20, $shippingCosts['unitPrice']);

        static::assertArrayHasKey('totalPrice', $shippingCosts);
        static::assertSame(20, $shippingCosts['totalPrice']);

        static::assertCount(1, $shippingCosts['calculatedTaxes']);
        static::assertSame(19, $shippingCosts['calculatedTaxes'][0]['taxRate']);

        // using store-api through proxy to remove Product item in cart, keep Credit item.
        $this->storeAPIRemoveLineItems($browser, [$firstProductId], $salesChannelContext->getToken());

        // adding a new product item to cart.
        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $firstProductId,
            'label' => $firstProductId,
            'referencedId' => $firstProductId,
            'quantity' => 1,
            'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => 100,
                'taxRules' => [[
                    'taxRate' => 19,
                    'percentage' => 100,
                ]],
                'type' => 'quantity',
            ],
        ], $salesChannelContext->getToken());

        $cart = $this->getStoreApiCart($browser, TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

        // shipping costs is still based on manual value
        $shippingCosts = $cart['deliveries'][0]['shippingCosts'];
        static::assertArrayHasKey('unitPrice', $shippingCosts);
        static::assertSame(20, $shippingCosts['unitPrice']);

        static::assertArrayHasKey('totalPrice', $shippingCosts);
        static::assertSame(20, $shippingCosts['totalPrice']);

        static::assertCount(1, $shippingCosts['calculatedTaxes']);
        static::assertSame(19, $shippingCosts['calculatedTaxes'][0]['taxRate']);
    }

    public function testSwitchDeliveryMethodAndPriceWillBeCalculated(): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();
        $productId = Uuid::randomHex();
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());
        $this->addProduct($browser, TestDefaults::SALES_CHANNEL, $productId);
        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

        // assert shipping cost in cart is default from sales channel
        static::assertArrayHasKey('totalPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(0, $cart['deliveries'][0]['shippingCosts']['totalPrice']);

        // create a new shipping method and request to change
        $shippingMethodId = $this->createShippingMethod();
        $browser->request('PATCH', $this->getUrl(TestDefaults::SALES_CHANNEL, '/context'), [
            'shippingMethodId' => $shippingMethodId,
        ]);

        // assert response format
        $response = $this->getBrowser()->getResponse();
        self::assertImplicitContextTokenHeader($response, $salesChannelContext->getToken());

        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

        // assert shipping method and cost are changed
        static::assertArrayHasKey('name', $cart['deliveries'][0]['shippingMethod']);
        static::assertSame('Test shipping method', $cart['deliveries'][0]['shippingMethod']['name']);

        static::assertArrayHasKey('totalPrice', $cart['deliveries'][0]['shippingCosts']);
        static::assertSame(30, $cart['deliveries'][0]['shippingCosts']['totalPrice']);
    }

    public function testCreditItemProcessorTakeCustomItemIntoAccount(): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();
        $productId = $this->ids->get('p1');
        $payload = $this->contextPersister->load($salesChannelContext->getToken(), $salesChannelContext->getSalesChannelId());
        $payload[SalesChannelContextService::PERMISSIONS][ProductCartProcessor::ALLOW_PRODUCT_PRICE_OVERWRITES] = true;
        $this->contextPersister->save($salesChannelContext->getToken(), $payload, $salesChannelContext->getSalesChannelId());

        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL);

        $taxForCustomItem = 20;
        $taxForProductItem = 10;

        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $productId,
            'label' => $productId,
            'referencedId' => $productId,
            'quantity' => 1,
            'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => 100,
                'taxRules' => [[
                    'taxRate' => $taxForProductItem,
                    'percentage' => 100,
                ]],
                'type' => 'quantity',
            ],
        ], $salesChannelContext->getToken());

        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $this->ids->get('p2'),
            'label' => $this->ids->get('p2'),
            'referencedId' => $this->ids->get('p2'),
            'quantity' => 1,
            'type' => LineItem::CUSTOM_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => 100,
                'taxRules' => [[
                    'taxRate' => $taxForCustomItem,
                    'percentage' => 100,
                ]],
                'type' => 'quantity',
            ],
        ], $salesChannelContext->getToken());

        $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
            'id' => $this->ids->get('p3'),
            'label' => $this->ids->get('p3'),
            'referencedId' => $this->ids->get('p3'),
            'quantity' => 1,
            'type' => LineItem::CREDIT_LINE_ITEM_TYPE,
            'priceDefinition' => [
                'price' => -100,
                'type' => 'absolute',
            ],
        ], $salesChannelContext->getToken());

        $cart = $this->getStoreApiCart($browser, TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

        // assert there are 3 items in cart
        static::assertArrayHasKey('lineItems', $cart);
        static::assertCount(3, $cart['lineItems']);

        $creditLineItems = array_filter($cart['lineItems'], static fn (array $lineItem): bool => $lineItem['type'] === LineItem::CREDIT_LINE_ITEM_TYPE);

        // assert there is credit item in cart
        static::assertNotCount(0, $creditLineItems);
        $creditLineItem = array_values($creditLineItems)[0];

        // assert there is calculated taxes for product and custom items in cart
        static::assertCount(2, $calculatedTaxes = $creditLineItem['price']['calculatedTaxes']);
        $calculatedTaxForCustomItem = array_filter($calculatedTaxes, static fn (array $tax): bool => $tax['taxRate'] === $taxForCustomItem);

        static::assertNotCount(0, $calculatedTaxForCustomItem);
        static::assertCount(1, $calculatedTaxForCustomItem);

        $calculatedTaxForProductItem = array_filter($calculatedTaxes, static fn (array $tax): bool => $tax['taxRate'] === $taxForProductItem);

        static::assertNotCount(0, $calculatedTaxForProductItem);
        static::assertCount(1, $calculatedTaxForProductItem);
    }

    public function testDisableAutomaticPromotions(): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();
        $this->createTestFixtureFixedDiscountPromotion(Uuid::randomHex(), 40, PromotionDiscountEntity::SCOPE_CART, null, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

        $productId = Uuid::randomHex();
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);
        $this->addProduct($browser, TestDefaults::SALES_CHANNEL, $productId);

        // There are 2 line items in cart including 1 product and 1 automatic promotion
        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);
        static::assertCount(2, $cart['lineItems']);
        static::assertSame('product', $cart['lineItems'][0]['type']);
        static::assertSame('promotion', $cart['lineItems'][1]['type']);

        // Call to disable automatic promotions
        $browser->request(
            'PATCH',
            $this->getRootProxyUrl('/disable-automatic-promotions'),
            ['salesChannelId' => $salesChannelContext->getSalesChannelId()]
        );
        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());

        // There is 1 line item in cart. It is product
        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);
        static::assertCount(1, $cart['lineItems']);
        static::assertNotSame('promotion', $cart['lineItems'][0]['type']);
    }

    public function testDisableAutomaticPromotionDoesNotAffectPromotionCodes(): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();
        $this->createTestFixtureFixedDiscountPromotion(Uuid::randomHex(), 40, PromotionDiscountEntity::SCOPE_CART, null, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

        $productId = Uuid::randomHex();
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);
        $this->addProduct($browser, TestDefaults::SALES_CHANNEL, $productId);

        // Add promotion code into cart
        $promotionCode = Random::getAlphanumericString(5);
        $this->createTestFixtureAbsolutePromotion(Uuid::randomHex(), $promotionCode, 100, static::getContainer());
        $this->addPromotionCodeByAPI($browser, TestDefaults::SALES_CHANNEL, $promotionCode);

        // Check there are automatic promotion and promotion code in cart
        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);
        static::assertCount(3, $cart['lineItems']);
        static::assertSame('product', $cart['lineItems'][0]['type']);
        static::assertSame('promotion', $cart['lineItems'][1]['type']);
        static::assertSame('promotion', $cart['lineItems'][2]['type']);
        static::assertSame($promotionCode, $cart['lineItems'][2]['referencedId']);

        // Call to disable automatic promotion
        $browser->request(
            'PATCH',
            $this->getRootProxyUrl('/disable-automatic-promotions'),
            ['salesChannelId' => $salesChannelContext->getSalesChannelId()]
        );

        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());

        // Check automatic promotion code is disabled and exist the promotion code in cart
        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);
        static::assertCount(2, $cart['lineItems']);
        static::assertSame($promotionCode, $cart['lineItems'][1]['referencedId']);
    }

    public function testEnableAutomaticPromotions(): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();
        $this->createTestFixtureFixedDiscountPromotion(Uuid::randomHex(), 40, PromotionDiscountEntity::SCOPE_CART, null, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

        $productId = Uuid::randomHex();
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);
        $this->addProduct($browser, TestDefaults::SALES_CHANNEL, $productId);

        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

        static::assertCount(2, $cart['lineItems']);
        static::assertSame('product', $cart['lineItems'][0]['type']);
        static::assertSame('promotion', $cart['lineItems'][1]['type']);

        // Call to disable automatic promotion
        $browser->request(
            'PATCH',
            $this->getRootProxyUrl('/disable-automatic-promotions'),
            ['salesChannelId' => $salesChannelContext->getSalesChannelId()]
        );

        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());

        // Check automatic promotion is disabled
        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);
        static::assertCount(1, $cart['lineItems']);
        static::assertNotSame('promotion', $cart['lineItems'][0]['type']);

        // Call to enable automatic promotion
        $browser->request(
            'PATCH',
            $this->getRootProxyUrl('/enable-automatic-promotions'),
            ['salesChannelId' => $salesChannelContext->getSalesChannelId()]
        );

        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());

        // Check automatic promotion is enabled
        $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);
        static::assertCount(2, $cart['lineItems']);
        static::assertSame('product', $cart['lineItems'][0]['type']);
        static::assertSame('promotion', $cart['lineItems'][1]['type']);
    }

    public function testProxyCreateOrderWithInvalidSalesChannelId(): void
    {
        $this->getBrowser()->request('POST', $this->getCreateOrderApiUrl(Uuid::randomHex()));

        $response = $this->getBrowser()->getResponse()->getContent();
        $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertSame('FRAMEWORK__INVALID_SALES_CHANNEL', $response['errors'][0]['code'] ?? null);
    }

    #[DataProvider('sendOrderConfirmationMailFlagProvider')]
    public function testProxyCreateOrderHonorsSendOrderConfirmationMailFlag(bool $sendOrderConfirmationMail, bool $mailExpected): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();
        $customerId = $this->createCustomer($salesChannelContext, Uuid::randomHex() . '@example.com');
        $browser = $this->createOrderableCart($salesChannelContext, $customerId);

        $this->mailListener(function (MailEventListener $listener) use ($browser, $salesChannelContext, $sendOrderConfirmationMail, $mailExpected): void {
            $browser->jsonRequest('POST', $this->getCreateOrderApiUrl($salesChannelContext->getSalesChannelId()), [
                'sendOrderConfirmationMail' => $sendOrderConfirmationMail,
            ]);

            static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());

            static::getContainer()->get(BufferedFlowExecutor::class)->executeBufferedFlows();

            static::assertSame($mailExpected, $listener->sent('order_confirmation_mail'));
        });
    }

    public function testProxyCreateOrderPrivileges(): void
    {
        try {
            $salesChannelContext = $this->createDefaultSalesChannelContext();
            $customerId = $this->createCustomer($salesChannelContext, 'info@example.com');
            $productId = $this->ids->get('p1');
            $payload = $this->contextPersister->load($salesChannelContext->getToken(), $salesChannelContext->getSalesChannelId());
            $payload[SalesChannelContextService::PERMISSIONS][ProductCartProcessor::ALLOW_PRODUCT_PRICE_OVERWRITES] = true;
            $payload = array_merge($payload, [
                'customerId' => $customerId,
                'paymentMethodId' => $this->getAvailablePaymentMethod()->getId(),
            ]);
            $this->contextPersister->save($salesChannelContext->getToken(), $payload, $salesChannelContext->getSalesChannelId());

            $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);

            $browser = $this->createCart(TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());

            $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
                'id' => $productId,
                'label' => $productId,
                'referencedId' => $productId,
                'quantity' => 1,
                'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
                'priceDefinition' => [
                    'price' => 100,
                    'taxRules' => [[
                        'taxRate' => 10,
                        'percentage' => 100,
                    ]],
                    'type' => 'quantity',
                ],
            ], $salesChannelContext->getToken());

            $this->addSingleLineItem($browser, TestDefaults::SALES_CHANNEL, [
                'id' => $this->ids->get('p2'),
                'label' => $this->ids->get('p2'),
                'referencedId' => $this->ids->get('p2'),
                'quantity' => 1,
                'type' => LineItem::CREDIT_LINE_ITEM_TYPE,
                'priceDefinition' => [
                    'price' => -100,
                    'type' => 'absolute',
                ],
            ], $salesChannelContext->getToken());

            $cart = $this->getCart($browser, TestDefaults::SALES_CHANNEL);

            static::assertCount(2, $cart['lineItems']);
            static::assertSame('product', $cart['lineItems'][0]['type']);
            static::assertSame('credit', $cart['lineItems'][1]['type']);

            $orderPrivileges = [
                'api_proxy_switch-customer',
                'order:create',
                'order_customer:create',
                'order_address:create',
                'order_delivery:create',
                'order_line_item:create',
                'order_transaction:create',
                'order_delivery_position:create',
                'mail_template_type:update',
                'customer:update',
            ];
            foreach ([true, false] as $testOrderOnly) {
                TestUser::createNewTestUser(
                    $browser->getContainer()->get(Connection::class),
                    $testOrderOnly ? $orderPrivileges : [
                        'api_proxy_switch-customer',
                        'order:create',
                        CreditOrderLineItemListener::ACL_ORDER_CREATE_DISCOUNT_PRIVILEGE,
                    ],
                )->authorizeBrowser($browser);
                $browser->request('POST', $this->getCreateOrderApiUrl($salesChannelContext->getSalesChannelId()));

                $response = $browser->getResponse()->getContent();
                $response = json_decode($response ?: '', true, 512, \JSON_THROW_ON_ERROR);

                static::assertArrayHasKey('errors', $response, print_r($response, true));
                static::assertSame('FRAMEWORK__MISSING_PRIVILEGE_ERROR', $response['errors'][0]['code'] ?? null);
                static::assertStringContainsString(
                    $testOrderOnly ? CreditOrderLineItemListener::ACL_ORDER_CREATE_DISCOUNT_PRIVILEGE : 'order_line_item:create',
                    $response['errors'][0]['detail'] ?? ''
                );
            }

            TestUser::createNewTestUser(
                $browser->getContainer()->get(Connection::class),
                array_merge($orderPrivileges, [CreditOrderLineItemListener::ACL_ORDER_CREATE_DISCOUNT_PRIVILEGE])
            )->authorizeBrowser($browser);
            $browser->request('POST', $this->getCreateOrderApiUrl($salesChannelContext->getSalesChannelId()));

            $response = $browser->getResponse();

            static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        } finally {
            $this->resetBrowser();
        }
    }

    #[DataProvider('orderToggleProvider')]
    public function testProxyCreateOrderStoresTheTestOrderToggle(bool $testOrder, int $isTest): void
    {
        $salesChannelContext = $this->createDefaultSalesChannelContext();
        $customerId = $this->createCustomer($salesChannelContext, Uuid::randomHex() . '@example.com');
        $browser = $this->createOrderableCart($salesChannelContext, $customerId);

        $browser->jsonRequest('POST', $this->getCreateOrderApiUrl(TestDefaults::SALES_CHANNEL), ['testOrder' => $testOrder]);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame([$isTest], $this->isTestOfOrdersOf($customerId));
    }

    public function testProxyCreateOrderRequiresThePrivilegeToCreateTestOrders(): void
    {
        try {
            $salesChannelContext = $this->createDefaultSalesChannelContext();
            $customerId = $this->createCustomer($salesChannelContext, Uuid::randomHex() . '@example.com');
            $browser = $this->createOrderableCart($salesChannelContext, $customerId);

            $orderPrivileges = [
                'order:create',
                'order_customer:create',
                'order_address:create',
                'order_delivery:create',
                'order_line_item:create',
                'order_transaction:create',
                'order_delivery_position:create',
                'mail_template_type:update',
                'customer:update',
            ];

            TestUser::createNewTestUser($this->connection, $orderPrivileges)->authorizeBrowser($browser);
            $browser->jsonRequest('POST', $this->getCreateOrderApiUrl(TestDefaults::SALES_CHANNEL), ['testOrder' => true]);

            $content = (string) $browser->getResponse()->getContent();
            static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode(), $content);
            static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, json_decode($content, true, 512, \JSON_THROW_ON_ERROR)['errors'][0]['code'] ?? null);
            static::assertStringContainsString('order:create:test', $content);
            static::assertSame([], $this->isTestOfOrdersOf($customerId));

            TestUser::createNewTestUser($this->connection, [...$orderPrivileges, 'order:create:test'])->authorizeBrowser($browser);
            $browser->jsonRequest('POST', $this->getCreateOrderApiUrl(TestDefaults::SALES_CHANNEL), ['testOrder' => true]);

            static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
            static::assertSame([1], $this->isTestOfOrdersOf($customerId));
        } finally {
            $this->resetBrowser();
        }
    }

    public function testProxyCreateOrderWithHeadersAreCopied(): void
    {
        $salesChannel = $this->createSalesChannel();
        $uuid = Uuid::randomHex();

        $this->getBrowser()->request(
            'GET',
            $this->getUrl($salesChannel['id'], '/product'),
            [],
            [],
            [
                'HTTP_SW_CONTEXT_TOKEN' => $uuid,
                'HTTP_SW_LANGUAGE_ID' => $uuid,
                'HTTP_SW_VERSION_ID' => $uuid,
            ]
        );

        static::assertSame($uuid, $this->getBrowser()->getRequest()->headers->get('sw-context-token'));
        static::assertSame($uuid, $this->getBrowser()->getRequest()->headers->get('sw-language-id'));
        static::assertSame($uuid, $this->getBrowser()->getRequest()->headers->get('sw-version-id'));
        self::assertImplicitContextTokenHeader($this->getBrowser()->getResponse(), $uuid);
        static::assertSame($uuid, $this->getBrowser()->getResponse()->headers->get('sw-language-id'));
        static::assertSame($uuid, $this->getBrowser()->getResponse()->headers->get('sw-version-id'));
    }

    /**
     * @return iterable<string, array{sendOrderConfirmationMail: bool, mailExpected: bool}>
     */
    public static function sendOrderConfirmationMailFlagProvider(): iterable
    {
        yield 'send order confirmation mail by default option' => [
            'sendOrderConfirmationMail' => true,
            'mailExpected' => true,
        ];

        yield 'suppress order confirmation mail when disabled' => [
            'sendOrderConfirmationMail' => false,
            'mailExpected' => false,
        ];
    }

    /**
     * @return iterable<string, array{testOrder: bool, isTest: int}>
     */
    public static function orderToggleProvider(): iterable
    {
        yield 'the toggle stores a test order' => [
            'testOrder' => true,
            'isTest' => 1,
        ];

        yield 'without the toggle the order is live' => [
            'testOrder' => false,
            'isTest' => 0,
        ];
    }

    private function getLangHeaderName(): string
    {
        return 'HTTP_' . mb_strtoupper(str_replace('-', '_', PlatformRequest::HEADER_LANGUAGE_ID));
    }

    /**
     * @param array<string, mixed> $expectedTranslations
     * @param array<string, mixed> $data
     */
    private function assertTranslation(
        array $expectedTranslations,
        array $data,
        string $salesChannelId,
        ?string $langOverride = null
    ): void {
        $baseResource = '/api/category';

        $categoryData = $data;
        $categoryData['active'] = true;
        if (!isset($categoryData['id'])) {
            $categoryData['id'] = Uuid::randomHex();
        }

        $this->getBrowser()->jsonRequest('POST', $baseResource, $categoryData);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(204, $response->getStatusCode());

        $this->assertEntityExists($this->getBrowser(), 'category', $categoryData['id']);

        $headers = ['HTTP_ACCEPT' => 'application/json'];
        if ($langOverride) {
            $headers[$this->getLangHeaderName()] = $langOverride;
        }

        $this->getBrowser()->request('GET', $this->getUrl($salesChannelId, '/category/' . $categoryData['id']), [], [], $headers);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $responseData = json_decode($response->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);

        foreach ($expectedTranslations as $key => $expectedTranslation) {
            if (!\is_array($expectedTranslations[$key])) {
                static::assertSame($expectedTranslations[$key], $responseData[$key]);
            } else {
                foreach ($expectedTranslations[$key] as $key2 => $expectedTranslation2) {
                    static::assertSame($expectedTranslation[$key2], $responseData[$key][$key2]);
                }
            }
        }
    }

    private function createLanguage(string $langId, string $salesChannelId, ?string $fallbackId = null): void
    {
        $baseUrl = '/api';

        if ($fallbackId) {
            $fallbackLocaleId = Uuid::randomHex();
            $parentLanguageData = [
                'id' => $fallbackId,
                'name' => 'test language ' . $fallbackId,
                'locale' => [
                    'id' => $fallbackLocaleId,
                    'code' => 'de-DE-' . $fallbackLocaleId,
                    'name' => 'Test locale ' . $fallbackLocaleId,
                    'territory' => 'Test territory ' . $fallbackLocaleId,
                ],
                'translationCodeId' => $fallbackLocaleId,
                'active' => true,
            ];
            $this->getBrowser()->jsonRequest('POST', $baseUrl . '/language', $parentLanguageData);
            static::assertSame(204, $this->getBrowser()->getResponse()->getStatusCode());
        }

        $localeId = Uuid::randomHex();
        $languageData = [
            'id' => $langId,
            'name' => 'test language ' . $langId,
            'parentId' => $fallbackId,
            'locale' => [
                'id' => $localeId,
                'code' => 'de-DE-' . $localeId,
                'name' => 'Test locale ' . $localeId,
                'territory' => 'Test territory ' . $localeId,
            ],
            'translationCodeId' => $localeId,
            'active' => true,
            'salesChannels' => [
                ['id' => $salesChannelId],
            ],
        ];

        $this->getBrowser()->jsonRequest('POST', $baseUrl . '/language', $languageData);
        static::assertSame(204, $this->getBrowser()->getResponse()->getStatusCode());

        $this->getBrowser()->request('GET', $baseUrl . '/language/' . $langId);
    }

    private function getUrl(string $salesChannelId, string $url): string
    {
        return \sprintf(
            '/api/_proxy/store-api/%s/%s',
            $salesChannelId,
            ltrim($url, '/')
        );
    }

    private function getStoreApiUrl(string $salesChannelId, string $url): string
    {
        return \sprintf(
            '/api/_proxy/store-api/%s/%s',
            $salesChannelId,
            ltrim($url, '/')
        );
    }

    private function getCreateOrderApiUrl(string $salesChannelId): string
    {
        return \sprintf(
            '/api/_proxy-order/%s',
            $salesChannelId
        );
    }

    private function getRootProxyUrl(string $url): string
    {
        return \sprintf(
            '/api/_proxy/%s',
            ltrim($url, '/')
        );
    }

    /**
     * @param array<string, mixed> $salesChannel
     *
     * @return array<string, mixed>
     */
    private function createSalesChannel(array $salesChannel = []): array
    {
        $defaults = [
            'id' => Uuid::randomHex(),
            'name' => 'unit test channel',
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
            'currencyId' => Defaults::CURRENCY,
            'currencyVersionId' => Defaults::LIVE_VERSION,
            'paymentMethodId' => $this->getValidPaymentMethodId(),
            'paymentMethodVersionId' => Defaults::LIVE_VERSION,
            'shippingMethodId' => $this->getValidShippingMethodId(),
            'shippingMethodVersionId' => Defaults::LIVE_VERSION,
            'navigationCategoryId' => $this->getValidCategoryId(),
            'navigationCategoryVersionId' => Defaults::LIVE_VERSION,
            'countryId' => $this->getValidCountryId(),
            'countryVersionId' => Defaults::LIVE_VERSION,
            'currencies' => [['id' => Defaults::CURRENCY]],
            'languages' => [['id' => Defaults::LANGUAGE_SYSTEM]],
            'paymentMethods' => [['id' => $this->getValidPaymentMethodId()]],
            'shippingMethods' => [['id' => $this->getValidShippingMethodId()]],
            'countries' => [['id' => $this->getValidCountryId()]],
            'customerGroupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
        ];

        $salesChannel = array_merge_recursive($defaults, $salesChannel);

        $this->salesChannelRepository->create([$salesChannel], Context::createDefaultContext());

        return $salesChannel;
    }

    private function createCart(string $saleChannelId, ?string $contextToken = null): KernelBrowser
    {
        $contextToken ??= Uuid::randomHex();
        $this->getBrowser()->setServerParameter('HTTP_SW_CONTEXT_TOKEN', $contextToken);

        $this->getBrowser()->request('POST', $this->getUrl($saleChannelId, 'checkout/cart'));

        $response = $this->getBrowser()->getResponse();

        static::assertSame(200, $response->getStatusCode());

        $browser = clone $this->getBrowser();
        $browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', $contextToken);

        return $browser;
    }

    private function addProduct(KernelBrowser $browser, string $salesChannelId, string $id, int $quantity = 1): void
    {
        $browser->jsonRequest(
            'POST',
            $this->getUrl($salesChannelId, 'checkout/cart/line-item'),
            [
                'items' => [
                    [
                        'type' => 'product',
                        'referencedId' => $id,
                        'quantity' => $quantity,
                    ],
                ],
            ]
        );
    }

    /**
     * @param array<mixed> $payload
     */
    private function addSingleLineItem(KernelBrowser $browser, string $salesChannelId, array $payload = [], ?string $contextToken = null): void
    {
        $browser->jsonRequest(
            'POST',
            $this->getStoreApiUrl($salesChannelId, 'checkout/cart/line-item'),
            ['items' => [$payload]],
            [
                'HTTP_SW_CONTEXT_TOKEN' => $contextToken,
            ]
        );
    }

    private function modifyShippingCostsManually(KernelBrowser $browser, float $price, ?string $contextToken = null): void
    {
        $browser->jsonRequest(
            'PATCH',
            $this->getRootProxyUrl('/modify-shipping-costs'),
            [
                'shippingCosts' => [
                    'unitPrice' => $price,
                    'totalPrice' => $price,
                ],
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
            ],
            [
                'HTTP_SW_CONTEXT_TOKEN' => $contextToken,
            ],
        );
    }

    /**
     * @param array<mixed> $ids
     */
    private function storeAPIRemoveLineItems(KernelBrowser $browser, array $ids, ?string $contextToken = null): void
    {
        $browser->jsonRequest(
            'DELETE',
            $this->getStoreApiUrl(TestDefaults::SALES_CHANNEL, '/checkout/cart/line-item'),
            [
                'ids' => $ids,
            ],
            [
                'HTTP_SW_CONTEXT_TOKEN' => $contextToken,
            ],
        );
    }

    private function updateLineItemQuantity(
        KernelBrowser $browser,
        string $salesChannelId,
        string $lineItemId,
        int $quantity
    ): void {
        $browser->jsonRequest(
            'PATCH',
            $this->getUrl($salesChannelId, 'checkout/cart/line-item'),
            [
                'items' => [
                    [
                        'id' => $lineItemId,
                        'quantity' => $quantity,
                    ],
                ],
            ]
        );
    }

    /**
     * @return array<mixed>
     */
    private function getCart(KernelBrowser $browser, string $salesChannelId): array
    {
        $browser->request('GET', $this->getUrl($salesChannelId, 'checkout/cart'));

        return json_decode($browser->getResponse()->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<mixed>
     */
    private function getStoreApiCart(KernelBrowser $browser, string $salesChannelId, string $contextToken): array
    {
        $browser->request('GET', $this->getStoreApiUrl($salesChannelId, 'checkout/cart'), [], [], [
            'HTTP_SW_CONTEXT_TOKEN' => $contextToken,
        ]);

        $cart = json_decode($browser->getResponse()->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);

        return $cart['data'] ?? $cart;
    }

    private function addPromotionCodeByAPI(KernelBrowser $browser, string $salesChannelId, string $code): void
    {
        $browser->jsonRequest(
            'POST',
            $this->getUrl($salesChannelId, 'checkout/cart/line-item'),
            [
                'items' => [
                    [
                        'type' => 'promotion',
                        'referencedId' => $code,
                    ],
                ],
            ]
        );
    }

    private function createCustomer(
        SalesChannelContext $salesChannelContext,
        string $email
    ): string {
        $customerId = Uuid::randomHex();
        $addressId = Uuid::randomHex();

        $customer = [
            'id' => $customerId,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'defaultShippingAddress' => [
                'id' => $addressId,
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Musterstraße 1',
                'city' => 'Schöppingen',
                'zipcode' => '12345',
                'salutationId' => $this->getValidSalutationId(),
                'countryId' => $this->getValidCountryId(),
            ],
            'defaultBillingAddressId' => $addressId,
            'groupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
            'email' => $email,
            'password' => TestDefaults::HASHED_PASSWORD,
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'salutationId' => $this->getValidSalutationId(),
            'customerNumber' => '12345',
        ];

        $this->customerRepository->create([$customer], $salesChannelContext->getContext());

        return $customerId;
    }

    private function getContextTokenHeaderName(): string
    {
        return 'HTTP_' . mb_strtoupper(str_replace('-', '_', PlatformRequest::HEADER_CONTEXT_TOKEN));
    }

    private static function assertImplicitContextTokenHeader(Response $response, string $contextToken): void
    {
        if (Feature::isActive('CACHE_REWORK')) {
            static::assertFalse($response->headers->has(PlatformRequest::HEADER_CONTEXT_TOKEN));

            return;
        }

        static::assertSame($contextToken, $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));
    }

    private function createDefaultSalesChannelContext(): SalesChannelContext
    {
        $salesChannelContextFactory = static::getContainer()->get(SalesChannelContextFactory::class);

        return $salesChannelContextFactory->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
    }

    private function createOrderableCart(SalesChannelContext $salesChannelContext, string $customerId): KernelBrowser
    {
        $payload = $this->contextPersister->load($salesChannelContext->getToken(), $salesChannelContext->getSalesChannelId());
        $payload = array_merge($payload, [
            'customerId' => $customerId,
            'paymentMethodId' => $this->getAvailablePaymentMethod()->getId(),
        ]);
        $this->contextPersister->save($salesChannelContext->getToken(), $payload, $salesChannelContext->getSalesChannelId());

        $productId = Uuid::randomHex();
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $salesChannelContext);

        $browser = $this->createCart(TestDefaults::SALES_CHANNEL, $salesChannelContext->getToken());
        $this->addProduct($browser, TestDefaults::SALES_CHANNEL, $productId);

        return $browser;
    }

    /**
     * @return list<int>
     */
    private function isTestOfOrdersOf(string $customerId): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT `order`.is_test FROM `order` INNER JOIN order_customer ON order_customer.order_id = `order`.id AND order_customer.order_version_id = `order`.version_id WHERE order_customer.customer_id = :customerId',
            ['customerId' => Uuid::fromHexToBytes($customerId)],
        ));
    }

    private function mailListener(\Closure $closure): mixed
    {
        $mapping = static::getContainer()->get(Connection::class)
            ->fetchAllKeyValue('SELECT LOWER(HEX(id)), technical_name FROM mail_template_type');

        $listener = new MailEventListener($mapping);
        EventHookDispatcher::fromContainer(static::getContainer())->on(FlowSendMailActionEvent::class, $listener);

        return $closure($listener);
    }

    private function createShippingMethod(): string
    {
        $shippingMethodId = Uuid::randomHex();
        $repository = static::getContainer()->get('shipping_method.repository');

        $ruleRegistry = static::getContainer()->get(RuleConditionRegistry::class);
        $prop = new \ReflectionProperty(RuleConditionRegistry::class, 'rules');
        $prop->setValue($ruleRegistry, array_merge($prop->getValue($ruleRegistry), ['true' => new TrueRule()]));

        $data = [
            'id' => $shippingMethodId,
            'type' => 0,
            'name' => 'Test shipping method',
            'technicalName' => 'shipping_test',
            'bindShippingfree' => false,
            'active' => true,
            'prices' => [
                [
                    'name' => 'Std',
                    'price' => '10.00',
                    'currencyId' => Defaults::CURRENCY,
                    'calculation' => 1,
                    'quantityStart' => 1,
                    'currencyPrice' => [
                        [
                            'currencyId' => Defaults::CURRENCY,
                            'net' => 20,
                            'gross' => 30,
                            'linked' => false,
                        ],
                    ],
                ],
            ],
            'deliveryTime' => $this->createDeliveryTime(),
            'availabilityRule' => [
                'id' => Uuid::randomHex(),
                'name' => 'true',
                'priority' => 1,
                'conditions' => [
                    [
                        'type' => (new TrueRule())->getName(),
                    ],
                ],
            ],
        ];

        $repository->create([$data], $this->context);

        $saleChannelShippingMethodRepository = static::getContainer()->get('sales_channel_shipping_method.repository');
        $saleChannelShippingMethodRepository->create([[
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'shippingMethodId' => $shippingMethodId,
        ]], $this->context);

        return $shippingMethodId;
    }

    /**
     * @return array<string, string|int>
     */
    private function createDeliveryTime(): array
    {
        return [
            'id' => Uuid::randomHex(),
            'name' => 'test',
            'min' => 1,
            'max' => 90,
            'unit' => DeliveryTimeEntity::DELIVERY_TIME_DAY,
        ];
    }
}
