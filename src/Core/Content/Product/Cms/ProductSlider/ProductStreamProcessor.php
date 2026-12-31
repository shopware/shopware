<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Cms\ProductSlider;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\CriteriaCollection;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductSliderStruct;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\Events\ProductSliderStreamCriteriaEvent;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\ProductStream\Exception\EmptyProductStreamException;
use Shopware\Core\Content\ProductStream\Exception\NoFilterException;
use Shopware\Core\Content\ProductStream\Service\AbstractProductStreamBuilder;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\EntityNotFoundException;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('discovery')]
class ProductStreamProcessor extends AbstractProductSliderProcessor
{
    private const FALLBACK_LIMIT = 50;

    /**
     * @internal
     *
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly ProductStreamBuilderInterface|AbstractProductStreamBuilder $productStreamBuilder,
        private readonly SalesChannelRepository $productRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly SystemConfigService $systemConfigService,
        private readonly AbstractProductCloseoutFilterFactory $productCloseoutFilterFactory,
    ) {
    }

    public function getDecorated(): AbstractProductSliderProcessor
    {
        throw new DecorationPatternException(self::class);
    }

    public function getSource(): string
    {
        return 'product_stream';
    }

    public function collect(CmsSlotEntity $slot, FieldConfigCollection $config, ResolverContext $resolverContext): ?CriteriaCollection
    {
        $products = $config->get('products');
        \assert($products instanceof FieldConfig);
        $criteria = $this->collectByProductStream($resolverContext, $products, $config);
        if ($criteria === null) {
            return null;
        }

        $this->eventDispatcher->dispatch(new ProductSliderStreamCriteriaEvent($slot, $criteria, $resolverContext->getSalesChannelContext()));

        $collection = new CriteriaCollection();
        $collection->add(self::PRODUCT_SLIDER_ENTITY_FALLBACK . '_' . $slot->getUniqueIdentifier(), ProductDefinition::class, $criteria);

        return $collection;
    }

    public function enrich(CmsSlotEntity $slot, ElementDataCollection $result, ResolverContext $resolverContext): void
    {
        $entitySearchResult = $result->get(self::PRODUCT_SLIDER_ENTITY_FALLBACK . '_' . $slot->getUniqueIdentifier());
        if (!$entitySearchResult) {
            return;
        }

        $streamResult = $entitySearchResult->getEntities();
        if (!$streamResult instanceof ProductCollection) {
            return;
        }

        $slider = new ProductSliderStruct();
        $slot->setData($slider);

        $context = $resolverContext->getSalesChannelContext();

        $products = $this->handleProductStream(
            $streamResult,
            $context,
            $entitySearchResult->getCriteria()
        );

        // Safety net: handleProductStream() can remap stream hits to their display
        // parent or main variant, which may itself be a hidden closeout product even
        // though the stream criteria already filtered unavailable closeout products.
        if ($this->hideUnavailableProducts($context)) {
            $products = $this->filterOutOutOfStockHiddenCloseoutProducts($products);
        }

        $slider->setProducts($products);

        $config = $slot->getFieldConfig();

        $productConfig = $config->get('products');
        \assert($productConfig instanceof FieldConfig);

        $slider->setStreamId($productConfig->getStringValue());
    }

    private function collectByProductStream(
        ResolverContext $resolverContext,
        FieldConfig $config,
        FieldConfigCollection $elementConfig
    ): ?Criteria {
        $limit = $elementConfig->get('productStreamLimit')?->getIntValue() ?? self::FALLBACK_LIMIT;

        $criteria = new Criteria();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addAssociation('options.group');

        try {
            $productStreamBuilder = $this->productStreamBuilder;
            if ($productStreamBuilder instanceof AbstractProductStreamBuilder) {
                $productStreamBuilder->enrichCriteria(
                    $criteria,
                    $config->getStringValue(),
                    $resolverContext->getSalesChannelContext()->getContext()
                );
            } else {
                $criteria->addFilter(...$productStreamBuilder->buildFilters(
                    $config->getStringValue(),
                    $resolverContext->getSalesChannelContext()->getContext()
                ));
            }
        } catch (EntityNotFoundException $exception) {
            $this->logger->warning(
                'Product stream configured for CMS product slider could not be found.',
                [
                    'productStreamId' => $config->getStringValue(),
                    'exception' => $exception,
                ]
            );

            return null;
        } catch (EmptyProductStreamException) {
            // An empty group selects all products, as in the product export
        } catch (NoFilterException $exception) {
            $this->logger->warning(
                'Product stream configured for CMS product slider has no usable filters.',
                [
                    'productStreamId' => $config->getStringValue(),
                    'exception' => $exception,
                ]
            );

            return null;
        }

        // Exclude unavailable closeout products before the limit is applied, so they
        // do not consume slider slots (same handling as listing and cross-selling).
        $context = $resolverContext->getSalesChannelContext();
        $criteria->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_ALL));
        if ($this->hideUnavailableProducts($context)) {
            $criteria->addFilter($this->productCloseoutFilterFactory->create($context));
        }

        $criteria->setLimit($limit);

        if (!$this->shouldSkipGrouping($criteria)) {
            $this->addGrouping($criteria);
        }
        $sorting = $elementConfig->get('productStreamSorting')?->getStringValue() ?? 'name:' . FieldSorting::ASCENDING;

        if ($sorting === 'random') {
            $this->addRandomSort($criteria);
        } else {
            $sorting = explode(':', $sorting);
            $field = $sorting[0];
            $direction = $sorting[1];

            $criteria->addSorting(new FieldSorting($field, $direction));
        }

        if (!$this->shouldSkipGrouping($criteria) && $this->ignoresMainVariantOnPriceSorting($criteria, $context)) {
            $criteria->addState(Criteria::STATE_SORTING_RANKED_GROUPING);
            $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('childCount', 0),
                new EqualsFilter('childCount', null),
            ]));
        }

        return $criteria;
    }

    private function ignoresMainVariantOnPriceSorting(Criteria $criteria, SalesChannelContext $context): bool
    {
        $sorting = array_values($criteria->getSorting())[0] ?? null;

        return $sorting !== null
            && \in_array($sorting->getField(), ['cheapestPrice', 'product.cheapestPrice'], true)
            && $this->systemConfigService->getBool('core.listing.ignoreMainVariantOnPriceSorting', $context->getSalesChannelId());
    }

    private function hideUnavailableProducts(SalesChannelContext $context): bool
    {
        return $this->systemConfigService->getBool(
            'core.listing.hideCloseoutProductsWhenOutOfStock',
            $context->getSalesChannelId()
        );
    }

    private function handleProductStream(
        ProductCollection $streamResult,
        SalesChannelContext $context,
        Criteria $originCriteria
    ): ProductCollection {
        if ($this->shouldSkipGrouping($originCriteria) || $originCriteria->hasState(Criteria::STATE_SORTING_RANKED_GROUPING)) {
            return $streamResult;
        }

        $finalProductIds = $this->collectFinalProductIds($streamResult);
        if ($finalProductIds === []) {
            return new ProductCollection();
        }

        $criteria = $originCriteria->cloneForRead($finalProductIds);

        $products = $this->productRepository->search($criteria, $context)->getEntities();
        $products->sortByIdArray($finalProductIds);

        return $products;
    }

    /**
     * @return list<string>
     */
    private function collectFinalProductIds(ProductCollection $streamResult): array
    {
        $finalProductIds = [];
        foreach ($streamResult as $product) {
            $variantConfig = $product->getVariantListingConfig();

            if (!$variantConfig) {
                $finalProductIds[] = $product->getId();
                continue;
            }

            $productId = $variantConfig->getDisplayParent()
                ? $product->getParentId() : $variantConfig->getMainVariantId();

            $finalProductIds[] = $productId ?? $product->getId();
        }

        return array_values(array_unique($finalProductIds));
    }

    private function addGrouping(Criteria $criteria): void
    {
        $criteria->addGroupField(new FieldGrouping('displayGroup'));
        $criteria->addFilter(new NotEqualsFilter('displayGroup', null));
    }

    private function addRandomSort(Criteria $criteria): void
    {
        // these fields should be compatible with Elasticsearch mapped fields for sorting, see: \Shopware\Elasticsearch\Product\ElasticsearchProductDefinition::getMapping
        $fields = [
            'id',
            'stock',
            'releaseDate',
            'manufacturerId',
            'deliveryTimeId',
            'taxId',
            'coverId',
        ];
        shuffle($fields);
        $fields = \array_slice($fields, 0, 2);
        $direction = [FieldSorting::ASCENDING, FieldSorting::DESCENDING];
        $direction = $direction[random_int(0, 1)];

        foreach ($fields as $field) {
            $criteria->addSorting(new FieldSorting($field, $direction));
        }
    }

    private function shouldSkipGrouping(Criteria $criteria): bool
    {
        return $criteria->hasState(ProductListingLoader::STATE_SKIP_ADD_GROUPING);
    }
}
