<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Cms;

use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
#[Package('discovery')]
class UnavailableParentProductFilter
{
    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly AbstractProductCloseoutFilterFactory $productCloseoutFilterFactory,
        private readonly CacheTagCollector $cacheTagCollector,
    ) {
    }

    /**
     * Removes parents without any available variant, as they would link to a product detail page that is not found.
     * The stock of the parent itself is irrelevant, because only its variants can be bought.
     */
    public function filter(ProductCollection $products, SalesChannelContext $context): ProductCollection
    {
        $parentIds = array_values(
            $products
                ->filter(static fn (ProductEntity $product): bool => $product->getChildCount() > 0)
                ->map(static fn (ProductEntity $product): string => $product->getId())
        );

        if ($parentIds === []) {
            return $products;
        }

        $criteria = new Criteria();
        $criteria->setTitle('cms::parents-with-available-variant');
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addFilter(new EqualsAnyFilter('product.parentId', $parentIds));
        $criteria->addFilter($this->productCloseoutFilterFactory->create($context));
        $criteria->addAggregation(new TermsAggregation('parentIds', 'product.parentId'));

        $aggregation = $this->productRepository->aggregate($criteria, $context)->get('parentIds');
        $availableParentIds = $aggregation instanceof TermsResult ? $aggregation->getKeys() : [];
        $unavailableParentIds = array_diff($parentIds, $availableParentIds);

        // hidden parents are missing in the loaded cms page, but the page has to be invalidated when a variant is available again
        $this->cacheTagCollector->addTag(...array_values(array_map(EntityCacheKeyGenerator::buildProductTag(...), $unavailableParentIds)));

        return $products->filter(
            static fn (ProductEntity $product): bool => !\in_array($product->getId(), $unavailableParentIds, true)
        );
    }
}
