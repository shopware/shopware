<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewCollection;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewEntity;
use Shopware\Core\Content\Product\Exception\VariantNotFoundException;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\ProductException;
use Shopware\Core\Content\Product\SalesChannel\FindVariant\FindProductVariantRoute;
use Shopware\Core\Content\Product\SalesChannel\FindVariant\FindProductVariantRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\FindVariant\FoundCombination;
use Shopware\Core\Content\Product\SalesChannel\Garan\AbstractGaranLabelRoute;
use Shopware\Core\Content\Product\SalesChannel\Garan\GaranLabelRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\PurchaseLimit\AbstractProductPurchaseLimitRoute;
use Shopware\Core\Content\Product\SalesChannel\PurchaseLimit\ProductPurchaseLimit;
use Shopware\Core\Content\Product\SalesChannel\PurchaseLimit\ProductPurchaseLimitCollection;
use Shopware\Core\Content\Product\SalesChannel\PurchaseLimit\ProductPurchaseLimitRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Review\AbstractProductReviewSaveRoute;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewLoader;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewResult;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewsWidgetLoadedHook;
use Shopware\Core\Content\Product\SalesChannel\Review\RatingMatrix;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\ContentSystem\LayoutReference;
use Shopware\Core\Framework\ContentSystem\Output\RenderResult;
use Shopware\Core\Framework\ContentSystem\Output\Struct\ContentPage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\SalesChannel\NoContentResponse;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Storefront\Controller\ProductController;
use Shopware\Storefront\Page\Product\ProductPage;
use Shopware\Storefront\Page\Product\ProductPageLoader;
use Shopware\Storefront\Page\Product\QuickView\MinimalQuickViewPage;
use Shopware\Storefront\Page\Product\QuickView\MinimalQuickViewPageLoader;
use Shopware\Storefront\Page\Product\QuickView\ProductQuickViewWidgetLoadedHook;
use Shopware\Tests\Unit\Storefront\Controller\Stub\ProductControllerStub;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductController::class)]
class ProductControllerTest extends TestCase
{
    private Stub&ProductPageLoader $productPageLoaderMock;

    private Stub&FindProductVariantRoute $findVariantRouteMock;

    private Stub&SeoUrlPlaceholderHandlerInterface $seoUrlPlaceholderHandlerMock;

    private Stub&MinimalQuickViewPageLoader $minimalQuickViewPageLoaderMock;

    private Stub&AbstractProductReviewSaveRoute $productReviewSaveRouteMock;

    private Stub&ProductReviewLoader $productReviewLoaderMock;

    private Stub&AbstractProductPurchaseLimitRoute $productPurchaseLimitRouteMock;

    private Stub&AbstractGaranLabelRoute $garanLabelRouteMock;

    private StaticSystemConfigService $systemConfigService;

    private ProductControllerStub $controller;

    protected function setUp(): void
    {
        $this->productPageLoaderMock = static::createStub(ProductPageLoader::class);
        $this->findVariantRouteMock = static::createStub(FindProductVariantRoute::class);
        $this->seoUrlPlaceholderHandlerMock = static::createStub(SeoUrlPlaceholderHandlerInterface::class);
        $this->minimalQuickViewPageLoaderMock = static::createStub(MinimalQuickViewPageLoader::class);
        $this->productReviewSaveRouteMock = static::createStub(AbstractProductReviewSaveRoute::class);
        $this->productReviewLoaderMock = static::createStub(ProductReviewLoader::class);
        $this->productPurchaseLimitRouteMock = static::createStub(AbstractProductPurchaseLimitRoute::class);
        $this->garanLabelRouteMock = static::createStub(AbstractGaranLabelRoute::class);
        $this->systemConfigService = new StaticSystemConfigService();

        $this->controller = new ProductControllerStub(
            $this->productPageLoaderMock,
            $this->findVariantRouteMock,
            $this->minimalQuickViewPageLoaderMock,
            $this->productReviewSaveRouteMock,
            $this->seoUrlPlaceholderHandlerMock,
            $this->productReviewLoaderMock,
            $this->productPurchaseLimitRouteMock,
            $this->garanLabelRouteMock,
            $this->systemConfigService,
        );
    }

    public function testIndexCmsPage(): void
    {
        $productEntity = new SalesChannelProductEntity();
        $productEntity->setId('test');
        $productPage = new ProductPage();
        $productPage->setProduct($productEntity);
        $productPage->setCmsPage(new CmsPageEntity());

        $this->productPageLoaderMock->method('load')->willReturn($productPage);

        $response = $this->controller->index(static::createStub(SalesChannelContext::class), new Request());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertInstanceOf(ProductPage::class, $this->controller->recorder()->renderStorefrontParameters['page']);
        static::assertSame('test', $this->controller->recorder()->renderStorefrontParameters['page']->getProduct()->getId());
        static::assertSame('@Storefront/storefront/page/content/product-detail.html.twig', $this->controller->recorder()->renderStorefrontView);
    }

    public function testIndexRendersContentPageWhenLayoutAssigned(): void
    {
        $productEntity = new SalesChannelProductEntity();
        $productEntity->setId('test');
        $productPage = new ProductPage();
        $productPage->setProduct($productEntity);

        $this->productPageLoaderMock->method('load')->willReturn($productPage);

        $contentPage = ContentPage::fromRenderResult(
            new RenderResult([], LayoutReference::create('layout-id', 'PDP layout', null), null)
        );
        $this->controller->recorder()->contentPage = $contentPage;

        $response = $this->controller->index(static::createStub(SalesChannelContext::class), new Request());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('/product/test', $this->controller->recorder()->loadedContentPath);
        static::assertSame('@Storefront/storefront/page/content/page.html.twig', $this->controller->recorder()->renderStorefrontView);
        static::assertSame($contentPage, $this->controller->recorder()->renderStorefrontParameters['contentPage']);
        static::assertInstanceOf(ProductPage::class, $this->controller->recorder()->renderStorefrontParameters['page']);
    }

    #[DataProvider('displayedVariantUrlProvider')]
    public function testIndexPassesUrlOfVariantDisplayedByMainProduct(bool $settingEnabled, string $requestedProductId, ?string $expectedUrl): void
    {
        $context = Generator::generateSalesChannelContext();
        $this->systemConfigService->set('core.listing.showDisplayedVariantUrl', $settingEnabled, $context->getSalesChannelId());
        $this->productPageLoaderMock->method('load')->willReturn($this->createProductPage(id: 'variant', parentId: 'parent'));
        $this->seoUrlPlaceholderHandlerMock->method('generate')->willReturn('variant-placeholder');

        $this->controller->index($context, new Request(attributes: ['productId' => $requestedProductId]));

        static::assertSame($expectedUrl, $this->controller->recorder()->renderStorefrontParameters['displayedVariantUrl']);
    }

    public static function displayedVariantUrlProvider(): \Generator
    {
        yield 'main product URL displaying a variant passes the variant URL' => [true, 'parent', 'variant-placeholder'];
        yield 'setting disabled passes no variant URL' => [false, 'parent', null];
        yield 'variant URL passes no variant URL' => [true, 'variant', null];
    }

    public function testIndexPassesUrlOfVariantDisplayedByMainProductToContentPage(): void
    {
        $context = Generator::generateSalesChannelContext();
        $this->systemConfigService->set('core.listing.showDisplayedVariantUrl', true, $context->getSalesChannelId());
        $this->productPageLoaderMock->method('load')->willReturn($this->createProductPage(id: 'variant', parentId: 'parent'));
        $this->seoUrlPlaceholderHandlerMock->method('generate')->willReturn('variant-placeholder');
        $this->controller->recorder()->contentPage = ContentPage::fromRenderResult(
            new RenderResult([], LayoutReference::create('layout-id', 'PDP layout', null), null)
        );

        $this->controller->index($context, new Request(attributes: ['productId' => 'parent']));

        static::assertSame('@Storefront/storefront/page/content/page.html.twig', $this->controller->recorder()->renderStorefrontView);
        static::assertSame('variant-placeholder', $this->controller->recorder()->renderStorefrontParameters['displayedVariantUrl']);
    }

    public function testSwitchNoVariantReturn(): void
    {
        $response = $this->controller->switch(Uuid::randomHex(), new Request(), static::createStub(SalesChannelContext::class));

        static::assertSame('{"url":"","productId":""}', $response->getContent());
    }

    public function testSwitchVariantReturn(): void
    {
        $ids = new IdsCollection();

        $options = [
            $ids->get('group1') => $ids->get('option1'),
            $ids->get('group2') => $ids->get('option2'),
        ];

        $request = new Request(
            [
                'switched' => $ids->get('element'),
                'options' => json_encode($options, \JSON_THROW_ON_ERROR),
            ]
        );

        $this->findVariantRouteMock->method('load')
            ->willReturn(
                new FindProductVariantRouteResponse(new FoundCombination($ids->get('variantId'), $options))
            );

        $this->seoUrlPlaceholderHandlerMock->method('generate')->willReturn('https://test.com/test');

        $this->seoUrlPlaceholderHandlerMock->method('replace')->willReturnArgument(0);

        $response = $this->controller->switch($ids->get('product'), $request, static::createStub(SalesChannelContext::class));

        static::assertSame('{"url":"https:\/\/test.com\/test","productId":"' . $ids->get('variantId') . '"}', $response->getContent());
    }

    public function testSwitchVariantException(): void
    {
        $ids = new IdsCollection();

        $options = [
            $ids->get('group1') => $ids->get('option1'),
            $ids->get('group2') => $ids->get('option2'),
        ];

        $this->findVariantRouteMock->method('load')->willThrowException(new VariantNotFoundException($ids->get('product'), $options));

        $response = $this->controller->switch($ids->get('product'), new Request(), static::createStub(SalesChannelContext::class));

        static::assertSame('{"url":"","productId":"' . $ids->get('product') . '"}', $response->getContent());
    }

    public function testQuickViewMinimal(): void
    {
        $ids = new IdsCollection();

        $request = new Request(['productId' => $ids->get('productId')]);
        $this->minimalQuickViewPageLoaderMock->method('load')->willReturn(new MinimalQuickViewPage(new ProductEntity()));

        $response = $this->controller->quickviewMinimal(
            $request,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertInstanceOf(MinimalQuickViewPage::class, $this->controller->recorder()->renderStorefrontParameters['page']);
        static::assertInstanceOf(ProductQuickViewWidgetLoadedHook::class, $this->controller->recorder()->calledHook);
    }

    public function testSaveReview(): void
    {
        $ids = new IdsCollection();

        $requestBag = new RequestDataBag(['test' => 'test']);

        $this->productReviewSaveRouteMock->method('save')->willReturn(new NoContentResponse());

        $response = $this->controller->saveReview(
            $ids->get('productId'),
            $requestBag,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('frontend.product.reviews', $this->controller->recorder()->forwardToRoute);
        static::assertSame(
            [
                'productId' => $ids->get('productId'),
                'success' => 1,
                'data' => $requestBag,
                'parentId' => null,
            ],
            $this->controller->recorder()->forwardToRouteAttributes
        );
        static::assertSame(['productId' => $ids->get('productId')], $this->controller->recorder()->forwardToRouteParameters);

        $requestBag->set('id', 'any');

        $response = $this->controller->saveReview(
            $ids->get('productId'),
            $requestBag,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('frontend.product.reviews', $this->controller->recorder()->forwardToRoute);
        static::assertSame(
            [
                'productId' => $ids->get('productId'),
                'success' => 2,
                'data' => $requestBag,
                'parentId' => null,
            ],
            $this->controller->recorder()->forwardToRouteAttributes
        );
    }

    public function testSaveReviewViolation(): void
    {
        $ids = new IdsCollection();

        $requestBag = new RequestDataBag(['test' => 'test']);

        $violations = new ConstraintViolationException(new ConstraintViolationList(), []);

        $this->productReviewSaveRouteMock->method('save')->willThrowException($violations);

        $response = $this->controller->saveReview(
            $ids->get('productId'),
            new RequestDataBag(['test' => 'test']),
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('frontend.product.reviews', $this->controller->recorder()->forwardToRoute);
        static::assertEquals(
            [
                'productId' => $ids->get('productId'),
                'success' => -1,
                'data' => $requestBag,
                'formViolations' => $violations,
            ],
            $this->controller->recorder()->forwardToRouteAttributes
        );
        static::assertSame(['productId' => $ids->get('productId')], $this->controller->recorder()->forwardToRouteParameters);
    }

    public function testLoadReviewResults(): void
    {
        $ids = new IdsCollection();

        $productId = Uuid::randomHex();
        $parentId = Uuid::randomHex();

        $request = new Request([
            'test' => 'test',
            'productId' => $productId,
            'parentId' => $parentId,
            'redirectTo' => 'frontend.product.reviews',
        ]);

        $productReview = new ProductReviewEntity();
        $productReview->setUniqueIdentifier($ids->get('productReview'));
        $reviewResult = ProductReviewResult::fromSearchResult(
            new EntitySearchResult(
                'product_review',
                1,
                new ProductReviewCollection([$productReview]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            ),
            new RatingMatrix([]),
            $productId,
            1,
            null,
            $parentId,
        );

        $this->productReviewLoaderMock->method('load')->willReturn($reviewResult);

        $response = $this->controller->loadReviews(
            $productId,
            $request,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('storefront/component/review/review.html.twig', $this->controller->recorder()->renderStorefrontView);
        static::assertSame(
            [
                'reviews' => $reviewResult,
                'ratingSuccess' => null,
                'redirectTo' => 'frontend.product.reviews',
            ],
            $this->controller->recorder()->renderStorefrontParameters
        );

        static::assertInstanceOf(ProductReviewsWidgetLoadedHook::class, $this->controller->recorder()->calledHook);
    }

    public function testPurchaseLimit(): void
    {
        $productId = Uuid::randomHex();
        $collection = new ProductPurchaseLimitCollection([
            new ProductPurchaseLimit(
                productId: $productId,
                minPurchase: 1,
                purchaseSteps: 1,
                maxPurchase: 10,
                stock: 100
            ),
        ]);

        $this->productPurchaseLimitRouteMock
            ->method('readProductsPurchaseLimit')
            ->willReturn(new ProductPurchaseLimitRouteResponse($collection));

        $response = $this->controller->purchaseLimit(
            $productId,
            new Request(),
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(
            json_encode([
                'productId' => $productId,
                'minPurchase' => 1,
                'purchaseSteps' => 1,
                'maxPurchase' => 10,
            ]),
            $response->getContent()
        );
    }

    public function testPurchaseLimit404WhenProductNotFound(): void
    {
        $this->productPurchaseLimitRouteMock
            ->method('readProductsPurchaseLimit')
            ->willReturn(new ProductPurchaseLimitRouteResponse(new ProductPurchaseLimitCollection()));

        $response = $this->controller->purchaseLimit(
            Uuid::randomHex(),
            new Request(),
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testGaranLabelRendersModalWithFullLabel(): void
    {
        $this->garanLabelRouteMock->method('load')->willReturn(new GaranLabelRouteResponse('<svg>full</svg>', '<svg>nested</svg>'));

        $response = $this->controller->garanLabel(Uuid::randomHex(), static::createStub(SalesChannelContext::class));

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('@Storefront/storefront/component/product/garan-label-modal.html.twig', $this->controller->recorder()->renderStorefrontView);
        static::assertSame(['garanLabel' => '<svg>full</svg>'], $this->controller->recorder()->renderStorefrontParameters);
    }

    public function testGaranLabelRendersModalWithoutLabelForUnavailableProduct(): void
    {
        $productId = Uuid::randomHex();
        $this->garanLabelRouteMock->method('load')->willThrowException(ProductException::productNotFound($productId));

        $response = $this->controller->garanLabel($productId, static::createStub(SalesChannelContext::class));

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(['garanLabel' => null], $this->controller->recorder()->renderStorefrontParameters);
    }

    private function createProductPage(string $id, string $parentId): ProductPage
    {
        $product = new SalesChannelProductEntity();
        $product->setId($id);
        $product->setParentId($parentId);

        $page = new ProductPage();
        $page->setProduct($product);

        return $page;
    }
}
