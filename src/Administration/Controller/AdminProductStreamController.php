<?php declare(strict_types=1);

namespace Shopware\Administration\Controller;

use Shopware\Administration\Framework\Routing\AdministrationRouteScope;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [AdministrationRouteScope::ID]])]
class AdminProductStreamController extends AbstractController
{
    /**
     * @internal
     *
     * @param SalesChannelRepository<ProductCollection> $salesChannelProductRepository
     */
    public function __construct(
        private readonly ProductDefinition $productDefinition,
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly SalesChannelContextServiceInterface $salesChannelContextService,
        private readonly RequestCriteriaBuilder $criteriaBuilder,
        private readonly ProductListingLoader $productListingLoader
    ) {
    }

    #[Route(
        path: '/api/_admin/product-stream-preview/{salesChannelId}',
        name: 'api.admin.product-stream-preview',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['product:read']],
        methods: ['POST']
    )]
    public function productStreamPreview(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        $salesChannelContext = $this->salesChannelContextService->get(
            new SalesChannelContextServiceParameters(
                $salesChannelId,
                Random::getAlphanumericString(32),
                $request->headers->get(PlatformRequest::HEADER_LANGUAGE_ID),
                $context->getCurrencyId()
            )
        );

        if ($request->request->all('ids') === []) {
            $request->request->remove('ids');
        }

        $criteria = $this->criteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->productDefinition,
            $context
        );

        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
        $criteria->addAssociation('manufacturer');
        $criteria->addAssociation('options.group');

        $availableFilter = new ProductAvailableFilter($salesChannelId, ProductVisibilityDefinition::VISIBILITY_ALL);
        $queries = $availableFilter->getQueries();
        // remove query for active field as we also want to preview inactive products
        array_pop($queries);

        // The category preview shows the products of every sales channel
        if ($request->query->getBoolean('ignoreVisibility')) {
            $queries = [];
            // Products without a sales channel are not indexed in Elasticsearch, so they are never listed
            $criteria->addFilter(new RangeFilter('product.visibilities.visibility', [
                RangeFilter::GTE => ProductVisibilityDefinition::VISIBILITY_LINK,
            ]));
        }

        $availableFilter->assign(['queries' => $queries]);
        $criteria->addFilter($availableFilter);

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        // The "display as group" setting is read from the query string to keep the Criteria request body
        // (and therefore its schema) untouched. Grouped previews go through the listing loader, so each
        // group shows the variant configured in the storefront presentation.
        if ($request->query->getBoolean('displayAsGroup')) {
            $criteria->addState(ProductListingLoader::STATE_INCLUDE_INACTIVE);

            return new JsonResponse($this->productListingLoader->load($criteria, $salesChannelContext));
        }

        return new JsonResponse($this->salesChannelProductRepository->search($criteria, $salesChannelContext));
    }
}
