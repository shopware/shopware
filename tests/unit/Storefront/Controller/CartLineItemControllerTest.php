<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Error\GenericCartError;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\LineItemFactoryHandler\ProductLineItemFactory;
use Shopware\Core\Checkout\Cart\LineItemFactoryRegistry;
use Shopware\Core\Checkout\Cart\SalesChannel\CartReorderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartResponse;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Promotion\Cart\PromotionCartAddedInformationError;
use Shopware\Core\Checkout\Promotion\Cart\PromotionItemBuilder;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductListRoute;
use Shopware\Core\Content\Product\SalesChannel\ProductListResponse;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiterException;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Storefront\Controller\CartLineItemController;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CartLineItemController::class)]
class CartLineItemControllerTest extends TestCase
{
    private CartLineItemController $controller;

    private LineItemFactoryRegistry&Stub $lineItemRegistryMock;

    private CartService&Stub $cartService;

    private ContainerInterface&Stub $container;

    private AbstractProductListRoute&Stub $productListRouteMock;

    private ProductLineItemFactory&Stub $productLineItemFactoryMock;

    protected function setUp(): void
    {
        $this->lineItemRegistryMock = static::createStub(LineItemFactoryRegistry::class);
        $this->cartService = static::createStub(CartService::class);
        $this->productListRouteMock = static::createStub(AbstractProductListRoute::class);
        $this->productLineItemFactoryMock = static::createStub(ProductLineItemFactory::class);

        $this->controller = $this->getController();

        $this->container = static::createStub(ContainerInterface::class);

        $this->controller->setContainer($this->container);
    }

    public function testAddLineItemsCallsLineItemWithPayload(): void
    {
        $productId = Uuid::randomHex();
        $lineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'product',
            'stackable' => 1,
            'removable' => 1,
            'quantity' => 1,
            'payload' => '{"some": "value"}',
        ];

        $expectedLineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'product',
            'stackable' => 1,
            'removable' => 1,
            'quantity' => 1,
            'payload' => ['some' => 'value'],
        ];

        $request = new Request([], ['lineItems' => [$productId => $lineItemData]]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);
        $expectedLineItem = new LineItem($productId, 'product');

        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $lineItemRegistry->expects($this->once())
            ->method('create')
            ->with($expectedLineItemData, static::createStub(SalesChannelContext::class))
            ->willReturn($expectedLineItem);

        $this->translatorCallback();

        $controller = $this->getController(lineItemRegistry: $lineItemRegistry);
        $controller->addLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);
    }

    public function testAddLineItemsCallsLineItemWithNestedArrayPayload(): void
    {
        $productId = Uuid::randomHex();
        $lineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'product',
            'stackable' => 1,
            'removable' => 1,
            'quantity' => 1,
            'payload' => ['some' => 'value', 'nested' => ['key' => 'data']],
        ];

        $expectedLineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'product',
            'stackable' => 1,
            'removable' => 1,
            'quantity' => 1,
            'payload' => ['some' => 'value', 'nested' => ['key' => 'data']],
        ];

        $request = new Request([], ['lineItems' => [$productId => $lineItemData]]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);
        $expectedLineItem = new LineItem($productId, 'product');

        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $lineItemRegistry->expects($this->once())
            ->method('create')
            ->with($expectedLineItemData, static::createStub(SalesChannelContext::class))
            ->willReturn($expectedLineItem);

        $this->translatorCallback();

        $controller = $this->getController(lineItemRegistry: $lineItemRegistry);
        $controller->addLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);
    }

    public function testAddLineItemsCallsLineItemSetDefaultValues(): void
    {
        $productId = Uuid::randomHex();
        $productId2 = Uuid::randomHex();
        $lineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'product',
            'priceDefinition' => [
                'quantity' => 5,
                'isCalculated' => 1,
            ],
        ];
        $lineItemData2 = [
            'id' => $productId2,
            'referencedId' => $productId2,
            'type' => 'product',
        ];

        $expectedLineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'product',
            'stackable' => true,
            'removable' => true,
            'quantity' => 1,
            'priceDefinition' => [
                'quantity' => 5,
                'isCalculated' => 1,
            ],
        ];

        $expectedLineItemData2 = [
            'id' => $productId2,
            'referencedId' => $productId2,
            'type' => 'product',
            'stackable' => true,
            'removable' => true,
            'quantity' => 1,
        ];

        $request = new Request(
            [],
            [
                'lineItems' => [
                    $productId => $lineItemData,
                    $productId2 => $lineItemData2,
                ],
            ]
        );

        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $matcher = $this->exactly(2);
        $lineItemRegistry->expects($matcher)->method('create')
            ->willReturnCallback(
                static function (array $lineItemDataPar, SalesChannelContext $contextPar) use (
                    $matcher,
                    $expectedLineItemData,
                    $expectedLineItemData2
                ): LineItem {
                    match ($matcher->numberOfInvocations()) {
                        default => static::fail('to many calls of create'),
                        2 => static::assertEquals($expectedLineItemData2, $lineItemDataPar),
                        1 => static::assertEquals($expectedLineItemData, $lineItemDataPar),
                    };

                    return new LineItem($lineItemDataPar['id'], 'product');
                }
            );

        $this->translatorCallback();

        $controller = $this->getController(lineItemRegistry: $lineItemRegistry);
        $controller->addLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);
    }

    public function testAddLineItemsCallsLineItemWithTooBigPayload(): void
    {
        $productId = Uuid::randomHex();
        $bigVal = '';

        for ($x = 0; $x < 9999; ++$x) {
            $bigVal .= 'dsadasdasdasfweat34wt4etgea';
        }

        $lineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'product',
            'stackable' => 1,
            'removable' => 1,
            'quantity' => 1,
            'payload' => $bigVal,
        ];

        $request = new Request([], ['lineItems' => [$productId => $lineItemData]]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $this->controller->addLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);

        static::assertCount(1, $session->getFlashBag()->all());
    }

    public function testAddLineItemsCallsLineItemFactory(): void
    {
        $productId = Uuid::randomHex();
        $lineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'product',
            'stackable' => 1,
            'removable' => 1,
            'quantity' => 1,
        ];

        $request = new Request([], ['lineItems' => [$productId => $lineItemData]]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);
        $expectedLineItem = new LineItem($productId, 'product');

        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $lineItemRegistry->expects($this->once())
            ->method('create')
            ->with($lineItemData, static::createStub(SalesChannelContext::class))
            ->willReturn($expectedLineItem);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('add')
            ->with($cart, [$expectedLineItem], $context)
            ->willReturn($cart);

        $this->translatorCallback();

        $controller = $this->getController(cartService: $cartService, lineItemRegistry: $lineItemRegistry);
        $controller->addLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);
    }

    public function testAddLineItemsCartExceptionWillBeThrown(): void
    {
        $productId = Uuid::randomHex();
        $lineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'nonexistenttype',
            'stackable' => 1,
            'removable' => 1,
            'quantity' => 1,
        ];

        $request = new Request([], ['lineItems' => [$productId => $lineItemData]]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $exception = CartException::invalidPriceDefinition();
        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $lineItemRegistry->expects($this->once())
            ->method('create')
            ->with($lineItemData, static::createStub(SalesChannelContext::class))
            ->willThrowException($exception);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('add');

        $this->expectExceptionObject($exception);
        $controller = $this->getController(cartService: $cartService, lineItemRegistry: $lineItemRegistry);
        $controller->addLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);
    }

    public function testAddLineItemsCartExceptionWillBeThrownQuantity(): void
    {
        $productId = Uuid::randomHex();
        $lineItemData = [
            'id' => $productId,
            'referencedId' => $productId,
            'type' => 'nonexistenttype',
            'stackable' => 1,
            'removable' => 1,
            'quantity' => 1,
        ];

        $request = new Request([], ['lineItems' => [$productId => $lineItemData]]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $exception = CartException::invalidQuantity(1);
        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $lineItemRegistry->expects($this->once())
            ->method('create')
            ->with($lineItemData, static::createStub(SalesChannelContext::class))
            ->willThrowException($exception);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('add');

        $this->translatorCallback();

        $controller = $this->getController(cartService: $cartService, lineItemRegistry: $lineItemRegistry);
        $controller->addLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);
    }

    public function testAddByProductNumber(): void
    {
        $productNumber = Uuid::randomHex();
        $id = Uuid::randomHex();
        $request = new Request([], ['number' => $productNumber]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);
        $product = new ProductEntity();
        $product->setUniqueIdentifier($id);
        $product->setId($id);
        $item = new LineItem($id, PromotionProcessor::LINE_ITEM_TYPE);

        $cart->add($item);
        $productListRoute = $this->createMock(AbstractProductListRoute::class);
        $productListRoute->expects($this->once())
            ->method('load')
            ->willReturn(
                new ProductListResponse(
                    new EntitySearchResult(
                        ProductDefinition::ENTITY_NAME,
                        1,
                        new ProductCollection([$product]),
                        null,
                        new Criteria(),
                        Context::createDefaultContext()
                    )
                )
            );

        $productLineItemFactory = $this->createMock(ProductLineItemFactory::class);
        $productLineItemFactory->expects($this->once())->method('create')->willReturn($item);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('getCart')->willReturn($cart);

        $cartService->expects($this->once())
            ->method('add')
            ->with($cart, $item, $context)
            ->willReturn($cart);

        $this->translatorCallback();

        $controller = $this->getController(
            cartService: $cartService,
            productLineItemFactory: $productLineItemFactory,
            productListRoute: $productListRoute
        );
        $controller->addProductByNumber($request, $context);
    }

    public function testAddByProductNumberNotFound(): void
    {
        $productNumber = Uuid::randomHex();
        $id = Uuid::randomHex();
        $request = new Request([], ['number' => $productNumber]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);
        $product = new ProductEntity();
        $product->setUniqueIdentifier($id);
        $product->setId($id);
        $item = new LineItem($id, PromotionProcessor::LINE_ITEM_TYPE);

        $cart->add($item);
        $productListRoute = $this->createMock(AbstractProductListRoute::class);
        $productListRoute->expects($this->once())
            ->method('load')
            ->willReturn(
                new ProductListResponse(
                    new EntitySearchResult(
                        ProductDefinition::ENTITY_NAME,
                        0,
                        new ProductCollection([]),
                        null,
                        new Criteria(),
                        Context::createDefaultContext()
                    )
                )
            );

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $controller = $this->getController(productListRoute: $productListRoute);
        $response = $controller->addProductByNumber($request, $context);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    public function testAddByProductNumberTrimsInputBeforeLookup(): void
    {
        $productNumber = \sprintf(' %s ', Uuid::randomHex());
        $id = Uuid::randomHex();
        $request = new Request([], ['number' => $productNumber]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);
        $product = new ProductEntity();
        $product->setUniqueIdentifier($id);
        $product->setId($id);
        $item = new LineItem($id, PromotionProcessor::LINE_ITEM_TYPE);

        $cart->add($item);
        $productListRoute = $this->createMock(AbstractProductListRoute::class);
        $productListRoute->expects($this->once())
            ->method('load')
            ->with(
                static::callback(static function (Criteria $criteria) use ($productNumber): bool {
                    foreach ($criteria->getFilters() as $filter) {
                        if ($filter instanceof EqualsFilter && $filter->getField() === 'productNumber' && $filter->getValue() === $productNumber) {
                            return true;
                        }
                    }

                    return false;
                }),
                $context
            )
            ->willReturn(
                new ProductListResponse(
                    new EntitySearchResult(
                        ProductDefinition::ENTITY_NAME,
                        1,
                        new ProductCollection([$product]),
                        null,
                        new Criteria(),
                        Context::createDefaultContext()
                    )
                )
            );

        $productLineItemFactory = $this->createMock(ProductLineItemFactory::class);
        $productLineItemFactory->expects($this->once())->method('create')->willReturn($item);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('getCart')->willReturn($cart);

        $cartService->expects($this->once())
            ->method('add')
            ->with($cart, $item, $context)
            ->willReturn($cart);

        $this->translatorCallback();

        $controller = $this->getController(
            cartService: $cartService,
            productLineItemFactory: $productLineItemFactory,
            productListRoute: $productListRoute
        );
        $controller->addProductByNumber($request, $context);
    }

    public function testAddByProductNumberWithBlankInput(): void
    {
        $request = new Request([], ['number' => '   ']);
        $context = static::createStub(SalesChannelContext::class);

        $productListRoute = $this->createMock(AbstractProductListRoute::class);
        $productListRoute->expects($this->never())->method('load');
        $productLineItemFactory = $this->createMock(ProductLineItemFactory::class);
        $productLineItemFactory->expects($this->never())->method('create');
        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('getCart');
        $cartService->expects($this->never())->method('add');

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $controller = $this->getController(
            cartService: $cartService,
            productLineItemFactory: $productLineItemFactory,
            productListRoute: $productListRoute
        );
        $response = $controller->addProductByNumber($request, $context);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    public function testAddPromotion(): void
    {
        $code = Uuid::randomHex();

        $request = new Request([], ['code' => $code]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);
        $uniqueKey = PromotionItemBuilder::PLACEHOLDER_PREFIX . $code;
        $item = new LineItem($uniqueKey, PromotionProcessor::LINE_ITEM_TYPE);
        $item->setLabel($code);
        $cart->addErrors(new PromotionCartAddedInformationError($item));

        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $lineItemRegistry->expects($this->once())
            ->method('create')
            ->with(['type' => LineItem::PROMOTION_LINE_ITEM_TYPE, 'referencedId' => $code], $context)
            ->willReturn($item);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('add')
            ->with($cart, $item, $context)
            ->willReturn($cart);

        $this->translatorCallback();

        $controller = $this->getController(cartService: $cartService, lineItemRegistry: $lineItemRegistry);
        $controller->addPromotion($cart, $request, $context);
    }

    public function testAddPromotionOtherExceptions(): void
    {
        $code = Uuid::randomHex();

        $request = new Request([], ['code' => $code]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);
        $uniqueKey = PromotionItemBuilder::PLACEHOLDER_PREFIX . $code;
        $item = new LineItem($uniqueKey, PromotionProcessor::LINE_ITEM_TYPE);
        $item->setLabel($code);
        $cart->addErrors(new GenericCartError('d', 's', [], 0, false, true, false));

        $this->lineItemRegistryMock->method('create')->willReturn($item);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('add')
            ->with($cart, $item, $context)
            ->willReturn($cart);

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $controller = $this->getController(cartService: $cartService);
        $controller->addPromotion($cart, $request, $context);
    }

    public function testAddPromotionRateLimitShowsWaitingTime(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $requestStack = new RequestStack();
        $request = new Request([], ['code' => 'example-code']);
        $request->setSession($session);
        $requestStack->push($request);
        $exception = RateLimiterException::limitExceeded(time() + 30);
        static::assertInstanceOf(RateLimitExceededException::class, $exception);
        $this->cartService->method('add')->willThrowException($exception);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects($this->once())->method('trans')
            ->with('error.rateLimitExceeded', ['%seconds%' => $exception->getWaitTime()], null)
            ->willReturn('Please wait before submitting another code.');
        $this->container->method('get')->willReturnMap([
            ['translator', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $translator],
            ['request_stack', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $requestStack],
        ]);

        $response = $this->controller->addPromotion(new Cart('test'), $request, static::createStub(SalesChannelContext::class));

        static::assertSame(200, $response->getStatusCode());
        static::assertSame(['info' => ['Please wait before submitting another code.']], $session->getFlashBag()->all());
    }

    public function testAddPromotionNoCode(): void
    {
        $code = '';

        $request = new Request([], ['code' => $code]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())
            ->method('add');

        $this->translatorCallback();

        $controller = $this->getController(cartService: $cartService);
        $controller->addPromotion($cart, $request, $context);
    }

    public function testChangeQuantity(): void
    {
        $id = Uuid::randomHex();

        $request = new Request([], ['quantity' => 3]);
        $cart = new Cart(Uuid::randomHex());
        $cart->addLineItems(new LineItemCollection([new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE)]));
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('changeQuantity')
            ->with($cart, $id, 3, $context)
            ->willReturn($cart);

        $this->translatorCallback();

        $controller = $this->getController(cartService: $cartService);
        $controller->changeQuantity($cart, $id, $request, $context);
    }

    public function testChangeQuantityNoParam(): void
    {
        $id = Uuid::randomHex();

        $request = new Request([]);
        $cart = new Cart(Uuid::randomHex());
        $cart->addLineItems(new LineItemCollection([new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE)]));
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())
            ->method('changeQuantity');

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $controller = $this->getController(cartService: $cartService);
        $controller->changeQuantity($cart, $id, $request, $context);

        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    public function testChangeQuantityNoLineItem(): void
    {
        $id = Uuid::randomHex();

        $request = new Request(['quantity' => 3]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())
            ->method('changeQuantity');

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $controller = $this->getController(cartService: $cartService);
        $controller->changeQuantity($cart, $id, $request, $context);

        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    public function testDeleteLineItem(): void
    {
        $id = Uuid::randomHex();

        $request = new Request([]);
        $cart = new Cart(Uuid::randomHex());
        $cart->addLineItems(new LineItemCollection([new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE)]));
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('remove')
            ->with($cart, $id, $context)
            ->willReturn($cart);

        $this->translatorCallback();

        $controller = $this->getController(cartService: $cartService);
        $controller->deleteLineItem($cart, $id, $request, $context);
    }

    public function testDeleteLineItemNotInCart(): void
    {
        $id = Uuid::randomHex();

        $request = new Request([]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())
            ->method('remove');

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $controller = $this->getController(cartService: $cartService);
        $controller->deleteLineItem($cart, $id, $request, $context);

        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    public function testDeleteLineItems(): void
    {
        $id1 = Uuid::randomHex();
        $id2 = Uuid::randomHex();
        $ids = [$id1, $id2];

        $request = new Request([], ['ids' => $ids]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('removeItems')
            ->with($cart, $ids, $context)
            ->willReturn($cart);

        $this->translatorCallback();

        $controller = $this->getController(cartService: $cartService);
        $controller->deleteLineItems($cart, $request, $context);
    }

    public function testDeleteLineItemsMissingIdsParameter(): void
    {
        $request = new Request();
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('remove');

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $controller = $this->getController(cartService: $cartService);
        $controller->deleteLineItems($cart, $request, $context);

        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    public function testDeleteLineItemsWrongParameter(): void
    {
        $id1 = Uuid::randomHex();
        $id2 = 123;
        $ids = [$id1, $id2];

        $request = new Request([], ['ids' => $ids]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('remove');

        $stack = static::createStub(RequestStack::class);
        $session = new Session(new MockArraySessionStorage());
        $stack->method('getSession')->willReturn($session);
        $this->container->method('get')
            ->willReturnCallback(function ($id) use ($stack): ?Stub {
                if ($id === 'translator') {
                    return $this->createStub(TranslatorInterface::class);
                }

                if ($id === 'request_stack') {
                    return $stack;
                }

                return null;
            });

        $controller = $this->getController(cartService: $cartService);
        $controller->deleteLineItems($cart, $request, $context);

        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    public function testDeleteCart(): void
    {
        $request = new Request([], ['all' => true]);
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('deleteCart')
            ->with($context);

        $controller = $this->getController(cartService: $cartService);
        $controller->deleteCart($request, $context);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testReorderAddsThePostedLineItemsThatAreNoProduct(): void
    {
        $productId = Uuid::randomHex();
        $request = new Request([], ['lineItems' => [
            $productId => ['id' => $productId, 'referencedId' => $productId, 'type' => LineItem::PRODUCT_LINE_ITEM_TYPE, 'quantity' => 1],
            'engraving' => ['id' => 'engraving', 'type' => 'engraving', 'quantity' => 2],
        ]]);
        $cart = new Cart(Uuid::randomHex());
        $reorderedCart = new Cart($cart->getToken());
        $context = static::createStub(SalesChannelContext::class);
        $engraving = new LineItem('engraving', 'engraving', null, 2);

        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $lineItemRegistry->expects($this->once())
            ->method('create')
            ->with(['id' => 'engraving', 'type' => 'engraving', 'quantity' => 2, 'stackable' => true, 'removable' => true], $context)
            ->willReturn($engraving);

        $cartReorderRoute = $this->createMock(CartReorderRoute::class);
        $cartReorderRoute->expects($this->once())->method('reorder')->willReturn(new CartResponse($reorderedCart));

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('add')
            ->with($reorderedCart, [$engraving], $context)
            ->willReturn($reorderedCart);

        $this->translatorCallback();

        $this->getController(cartService: $cartService, lineItemRegistry: $lineItemRegistry, cartReorderRoute: $cartReorderRoute)
            ->reorder(Uuid::randomHex(), $cart, $request, new RequestDataBag($request->request->all()), $context);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testReorderAddsNothingWhenAPostedLineItemCannotBeBuilt(): void
    {
        $request = new Request([], ['lineItems' => ['engraving' => ['id' => 'engraving', 'type' => 'engraving']]]);

        $lineItemRegistry = static::createStub(LineItemFactoryRegistry::class);
        $lineItemRegistry->method('create')->willThrowException(CartException::lineItemTypeNotSupported('engraving'));

        $cartReorderRoute = $this->createMock(CartReorderRoute::class);
        $cartReorderRoute->expects($this->never())->method('reorder');

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $this->getController(lineItemRegistry: $lineItemRegistry, cartReorderRoute: $cartReorderRoute)
            ->reorder(Uuid::randomHex(), new Cart(Uuid::randomHex()), $request, new RequestDataBag($request->request->all()), static::createStub(SalesChannelContext::class));

        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    public function testReorderReportsAnErrorWhenNothingWasAdded(): void
    {
        $cart = new Cart(Uuid::randomHex());

        $cartReorderRoute = static::createStub(CartReorderRoute::class);
        $cartReorderRoute->method('reorder')->willReturn(new CartResponse($cart));

        $session = new Session(new MockArraySessionStorage());
        $this->translatorCallback($session);

        $this->getController(cartReorderRoute: $cartReorderRoute)
            ->reorder(Uuid::randomHex(), $cart, new Request(), new RequestDataBag(), static::createStub(SalesChannelContext::class));

        static::assertSame(['danger'], array_keys($session->getFlashBag()->peekAll()));
    }

    // unit tests run with every major flag active unless a test disables it
    public function testReorderIgnoresPostedLineItemsFromV68(): void
    {
        $request = new Request([], ['lineItems' => ['engraving' => ['id' => 'engraving', 'type' => 'engraving']]]);
        $cart = new Cart(Uuid::randomHex());

        $lineItemRegistry = $this->createMock(LineItemFactoryRegistry::class);
        $lineItemRegistry->expects($this->never())->method('create');

        $cartReorderRoute = static::createStub(CartReorderRoute::class);
        $cartReorderRoute->method('reorder')->willReturn(new CartResponse($cart));

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('add');

        $this->translatorCallback();

        $this->getController(cartService: $cartService, lineItemRegistry: $lineItemRegistry, cartReorderRoute: $cartReorderRoute)
            ->reorder(Uuid::randomHex(), $cart, $request, new RequestDataBag($request->request->all()), static::createStub(SalesChannelContext::class));
    }

    public function testUpdateLineItems(): void
    {
        $id1 = Uuid::randomHex();
        $id2 = Uuid::randomHex();
        // Raw request payload: browsers submit everything as strings.
        $lineItems = [
            ['id' => $id1, 'quantity' => '5', 'stackable' => '1', 'priceDefinition' => ['quantity' => '5', 'isCalculated' => '1']],
            ['id' => $id2, 'removable' => '0'],
        ];

        $request = new Request([], ['lineItems' => $lineItems]);
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        // The controller must normalize the raw strings to int/bool before handing them to update().
        // identicalTo() enforces the types strictly; the default with() uses == and would pass uncast.
        $expectedItems = [
            ['id' => $id1, 'quantity' => 5, 'stackable' => true, 'priceDefinition' => ['quantity' => 5, 'isCalculated' => 1]],
            ['id' => $id2, 'removable' => false],
        ];

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())
            ->method('update')
            ->with($cart, static::identicalTo($expectedItems), $context)
            ->willReturn($cart);

        $this->translatorCallback();

        $controller = $this->getController(cartService: $cartService);
        $controller->updateLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);
    }

    public function testDeleteLineItemsMissingParameter(): void
    {
        $request = new Request();
        $cart = new Cart(Uuid::randomHex());
        $context = static::createStub(SalesChannelContext::class);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->never())->method('update');

        $stack = static::createStub(RequestStack::class);
        $session = new Session(new MockArraySessionStorage());
        $stack->method('getSession')->willReturn($session);
        $this->container->method('get')
            ->willReturnCallback(function ($id) use ($stack): ?Stub {
                if ($id === 'translator') {
                    return $this->createStub(TranslatorInterface::class);
                }

                if ($id === 'request_stack') {
                    return $stack;
                }

                return null;
            });

        $controller = $this->getController(cartService: $cartService);
        $controller->updateLineItems($cart, new RequestDataBag($request->request->all()), $request, $context);

        static::assertArrayHasKey('danger', $session->getFlashBag()->peekAll());
    }

    private function getController(
        ?CartService $cartService = null,
        ?ProductLineItemFactory $productLineItemFactory = null,
        ?AbstractProductListRoute $productListRoute = null,
        ?LineItemFactoryRegistry $lineItemRegistry = null,
        ?CartReorderRoute $cartReorderRoute = null
    ): CartLineItemController {
        $controller = new CartLineItemController(
            $cartService ?? $this->cartService,
            $productLineItemFactory ?? $this->productLineItemFactoryMock,
            static::createStub(HtmlSanitizer::class),
            $productListRoute ?? $this->productListRouteMock,
            $lineItemRegistry ?? $this->lineItemRegistryMock,
            $cartReorderRoute ?? static::createStub(CartReorderRoute::class),
        );

        if (isset($this->container)) {
            $controller->setContainer($this->container);
        }

        return $controller;
    }

    private function translatorCallback(?Session $session = null): void
    {
        if (!$session instanceof Session) {
            $session = new Session(new MockArraySessionStorage());
        }
        $stack = static::createStub(RequestStack::class);
        $stack->method('getSession')->willReturn($session);
        $this->container->method('get')
            ->willReturnCallback(function ($id) use ($stack): ?Stub {
                if ($id === 'translator') {
                    return $this->createStub(TranslatorInterface::class);
                }

                if ($id === 'request_stack') {
                    return $stack;
                }

                return null;
            });
    }
}
