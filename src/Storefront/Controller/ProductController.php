<?php declare(strict_types=1);

namespace Shopware\Storefront\Controller;

use Shopware\Core\Content\Product\Exception\ProductNotFoundException;
use Shopware\Core\Content\Product\Exception\ReviewNotActiveExeption;
use Shopware\Core\Content\Product\Exception\VariantNotFoundException;
use Shopware\Core\Content\Product\SalesChannel\Detail\AbstractProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\FindVariant\AbstractFindProductVariantRoute;
use Shopware\Core\Content\Product\SalesChannel\Garan\AbstractGaranLabelRoute;
use Shopware\Core\Content\Product\SalesChannel\PurchaseLimit\AbstractProductPurchaseLimitRoute;
use Shopware\Core\Content\Product\SalesChannel\Review\AbstractProductReviewLoader;
use Shopware\Core\Content\Product\SalesChannel\Review\AbstractProductReviewSaveRoute;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewsWidgetLoadedHook;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Controller\Exception\StorefrontException;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Storefront\Framework\Seo\SeoUrlRoute\ProductPageSeoUrlRoute;
use Shopware\Storefront\Page\Product\ProductPageLoadedHook;
use Shopware\Storefront\Page\Product\ProductPageLoader;
use Shopware\Storefront\Page\Product\QuickView\MinimalQuickViewPageLoader;
use Shopware\Storefront\Page\Product\QuickView\ProductQuickViewWidgetLoadedHook;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 * Do not use direct or indirect repository calls in a controller. Always use a store-api route to get or put data
 */
#[Package('inventory')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class ProductController extends StorefrontController
{
    /**
     * @internal
     */
    public function __construct(
        private readonly ProductPageLoader $productPageLoader,
        private readonly AbstractFindProductVariantRoute $findVariantRoute,
        private readonly MinimalQuickViewPageLoader $minimalQuickViewPageLoader,
        private readonly AbstractProductReviewSaveRoute $productReviewSaveRoute,
        private readonly SeoUrlPlaceholderHandlerInterface $seoUrlPlaceholderHandler,
        private readonly AbstractProductReviewLoader $productReviewLoader,
        private readonly AbstractProductPurchaseLimitRoute $productPurchaseLimitRoute,
        private readonly AbstractGaranLabelRoute $garanLabelRoute,
        private readonly SystemConfigService $systemConfigService,
        private readonly AbstractProductDetailRoute $productDetailRoute,
    ) {
    }

    #[Route(
        path: '/detail/{productId}',
        name: ProductPageSeoUrlRoute::ROUTE_NAME,
        defaults: [PlatformRequest::ATTRIBUTE_HTTP_CACHE => true],
        methods: [Request::METHOD_GET]
    )]
    public function index(SalesChannelContext $context, Request $request): Response
    {
        $variantRedirect = $this->getDisplayedVariantRedirect($request, $context);
        if ($variantRedirect !== null) {
            return $variantRedirect;
        }

        $page = $this->productPageLoader->load($request, $context);

        $this->hook(new ProductPageLoadedHook($page, $context));

        return $this->renderStorefront(
            '@Storefront/storefront/page/content/product-detail.html.twig',
            [
                'page' => $page,
                'redirectTo' => ProductPageSeoUrlRoute::ROUTE_NAME,
            ]
        );
    }

    #[Route(
        path: '/detail/{productId}/switch',
        name: 'frontend.detail.switch',
        defaults: [
            'XmlHttpRequest' => true,
            PlatformRequest::ATTRIBUTE_HTTP_CACHE => true,
        ],
        methods: [Request::METHOD_GET]
    )]
    public function switch(string $productId, Request $request, SalesChannelContext $salesChannelContext): JsonResponse
    {
        $switchedGroup = $request->query->has('switched') ? (string) $request->query->get('switched') : null;

        try {
            $options = json_decode($request->query->get('options', '[]'), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $options = [];
        }

        $variantRequestData = [
            'switchedGroup' => $switchedGroup,
            'options' => $options,
        ];

        $variantRequest = $request->duplicate($variantRequestData);

        try {
            $variantResponse = $this->findVariantRoute->load(
                $productId,
                $variantRequest,
                $salesChannelContext
            );

            $productId = $variantResponse->getFoundCombination()->getVariantId();
        } catch (VariantNotFoundException|ProductNotFoundException) {
            // nth
        }

        return new JsonResponse([
            'url' => $this->generateProductUrl($productId, $request, $salesChannelContext),
            'productId' => $productId,
        ]);
    }

    #[Route(
        path: '/quickview/{productId}',
        name: 'widgets.quickview.minimal',
        defaults: ['XmlHttpRequest' => true],
        methods: [Request::METHOD_GET]
    )]
    public function quickviewMinimal(Request $request, SalesChannelContext $context): Response
    {
        $page = $this->minimalQuickViewPageLoader->load($request, $context);

        $this->hook(new ProductQuickViewWidgetLoadedHook($page, $context));

        return $this->renderStorefront('@Storefront/storefront/component/product/quickview/minimal.html.twig', ['page' => $page]);
    }

    #[Route(
        path: '/product/{productId}/rating',
        name: 'frontend.detail.review.save',
        defaults: [
            'XmlHttpRequest' => true,
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true,
        ],
        methods: [Request::METHOD_POST]
    )]
    public function saveReview(string $productId, RequestDataBag $data, SalesChannelContext $context): Response
    {
        if (!Feature::isActive('v6.8.0.0')) {
            try {
                $this->productReviewSaveRoute->save($productId, $data, $context);
            } catch (ConstraintViolationException $formViolations) {
                return $this->forwardToRoute('frontend.product.reviews', [
                    'productId' => $productId,
                    'success' => -1,
                    'formViolations' => $formViolations,
                    'data' => $data,
                ], ['productId' => $productId]);
            } catch (ReviewNotActiveExeption) {
                throw StorefrontException::reviewNotActive();
            }
        } else {
            try {
                $this->productReviewSaveRoute->save($productId, $data, $context);
            } catch (ConstraintViolationException $formViolations) {
                return $this->forwardToRoute('frontend.product.reviews', [
                    'productId' => $productId,
                    'success' => -1,
                    'formViolations' => $formViolations,
                    'data' => $data,
                ], ['productId' => $productId]);
            }
        }

        $forwardParams = [
            'productId' => $productId,
            'success' => 1,
            'data' => $data,
            'parentId' => $data->get('parentId'),
        ];

        if ($data->has('id')) {
            $forwardParams['success'] = 2;
        }

        return $this->forwardToRoute('frontend.product.reviews', $forwardParams, ['productId' => $productId]);
    }

    #[Route(
        path: '/product/{productId}/reviews',
        name: 'frontend.product.reviews',
        defaults: ['XmlHttpRequest' => true],
        methods: [Request::METHOD_GET, Request::METHOD_POST]
    )]
    public function loadReviews(string $productId, Request $request, SalesChannelContext $context): Response
    {
        $parentId = RequestParamHelper::get($request, 'parentId');
        if (!Feature::isActive('v6.8.0.0')) {
            try {
                $reviews = $this->productReviewLoader->load($request, $context, $productId, $parentId);
            } catch (ReviewNotActiveExeption) {
                throw StorefrontException::reviewNotActive();
            }
        } else {
            $reviews = $this->productReviewLoader->load($request, $context, $productId, $parentId);
        }

        $this->hook(new ProductReviewsWidgetLoadedHook($reviews, $context));

        return $this->renderStorefront(
            'storefront/component/review/review.html.twig',
            [
                'reviews' => $reviews,
                'ratingSuccess' => $request->attributes->get('success'),
                'redirectTo' => RequestParamHelper::get(
                    $request,
                    'redirectTo',
                    $request->attributes->get('_route')
                ),
            ]
        );
    }

    #[Route(
        path: '/product/{productId}/purchase-limit',
        name: 'frontend.product.purchase-limit',
        defaults: ['XmlHttpRequest' => true],
        methods: [Request::METHOD_GET]
    )]
    public function purchaseLimit(string $productId, Request $request, SalesChannelContext $context): JsonResponse
    {
        $purchaseLimitRequest = $request->duplicate(['ids' => [$productId]]);

        $result = $this->productPurchaseLimitRoute->readProductsPurchaseLimit($purchaseLimitRequest, $context)->getResult()->first();

        if ($result === null) {
            return new JsonResponse(null, Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse([
            'productId' => $result->getProductId(),
            'minPurchase' => $result->getMinPurchase(),
            'purchaseSteps' => $result->getPurchaseSteps(),
            'maxPurchase' => $result->getMaxPurchase(),
        ]);
    }

    #[Route(
        path: '/product/{productId}/garan-label',
        name: 'frontend.product.garan-label',
        defaults: ['XmlHttpRequest' => true],
        methods: [Request::METHOD_GET]
    )]
    public function garanLabel(string $productId, SalesChannelContext $context): Response
    {
        try {
            $garanLabel = $this->garanLabelRoute->load($productId, $context)->getObject()->get('svg');
        } catch (ProductNotFoundException) {
            $garanLabel = null;
        }

        return $this->renderStorefront('@Storefront/storefront/component/product/garan-label-modal.html.twig', ['garanLabel' => $garanLabel]);
    }

    private function getDisplayedVariantRedirect(Request $request, SalesChannelContext $context): ?RedirectResponse
    {
        if (!$this->systemConfigService->getBool('core.listing.redirectMainProductToVariant', $context->getSalesChannelId())) {
            return null;
        }

        $productId = $request->attributes->get('productId');
        if (!\is_string($productId)) {
            return null;
        }

        $routeRequest = $request->duplicate(query: [
            ...$request->query->all(),
            'skipCmsPage' => true,
            'skipConfigurator' => true,
        ]);

        $displayedProductId = $this->productDetailRoute->load($productId, $routeRequest, $context, new Criteria())->getProduct()->getId();
        if ($displayedProductId === $productId) {
            return null;
        }

        $url = $this->generateProductUrl($displayedProductId, $request, $context);

        $queryString = $request->getQueryString();
        if ($queryString !== null && parse_url($url, \PHP_URL_QUERY) === null) {
            $url .= '?' . $queryString;
        }

        return new RedirectResponse($url);
    }

    private function generateProductUrl(string $productId, Request $request, SalesChannelContext $context): string
    {
        $host = $request->attributes->get(RequestTransformer::SALES_CHANNEL_ABSOLUTE_BASE_URL)
            . $request->attributes->get(RequestTransformer::SALES_CHANNEL_BASE_URL);

        return $this->seoUrlPlaceholderHandler->replace(
            $this->seoUrlPlaceholderHandler->generate(
                ProductPageSeoUrlRoute::ROUTE_NAME,
                ['productId' => $productId]
            ),
            $host,
            $context
        );
    }
}
