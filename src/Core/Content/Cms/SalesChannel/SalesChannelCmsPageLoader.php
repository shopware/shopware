<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\SalesChannel;

use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\CmsPageCollection;
use Shopware\Core\Content\Cms\CmsPageDefinition;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Content\Cms\DataResolver\CmsSlotsDataResolver;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Cms\Events\CmsPageLoadedEvent;
use Shopware\Core\Content\Cms\Events\CmsPageLoaderCriteriaEvent;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductBoxStruct;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductSliderStruct;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Cache\CacheValueCompressor;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

#[Package('discovery')]
class SalesChannelCmsPageLoader implements SalesChannelCmsPageLoaderInterface
{
    private const CACHE_KEY_PREFIX = 'cms-page-layout-';

    private const CACHEABLE_ASSOCIATIONS = [
        'sections' => [
            'backgroundMedia' => [],
            'blocks' => [
                'backgroundMedia' => [],
                'slots' => [],
            ],
        ],
    ];

    /**
     * @internal
     *
     * @param EntityRepository<CmsPageCollection> $cmsPageRepository
     */
    public function __construct(
        private readonly EntityRepository $cmsPageRepository,
        private readonly CmsSlotsDataResolver $slotDataResolver,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly ?TagAwareCacheInterface $cache = null,
        private readonly EntityCacheKeyGenerator $cacheKeyGenerator = new EntityCacheKeyGenerator(),
    ) {
    }

    /**
     * @internal
     */
    public static function buildCacheTag(string $id): string
    {
        return self::CACHE_KEY_PREFIX . $id;
    }

    public function load(
        Request $request,
        Criteria $criteria,
        SalesChannelContext $context,
        ?array $config = null,
        ?ResolverContext $resolverContext = null
    ): EntitySearchResult {
        $this->dispatcher->dispatch(new CmsPageLoaderCriteriaEvent($request, $criteria, $context));
        $config ??= [];

        // ensure sections, blocks and slots are loaded, slots and blocks can be restricted by caller
        $criteria->addAssociation('sections.backgroundMedia');
        $criteria->addAssociation('sections.blocks.backgroundMedia');
        $criteria->addAssociation('sections.blocks.slots');

        // step 1 & 2, load cms pages with blocks and slots and sort them
        $result = $this->loadPages($criteria, $context);
        $pages = $result->getEntities();

        foreach ($pages as $page) {
            $sections = $page->getSections();

            if ($sections === null) {
                continue;
            }

            if (!$resolverContext) {
                $resolverContext = new ResolverContext($context, $request);
            }

            // step 3, find config overwrite
            $overwrite = $config[$page->getId()] ?? $config;

            // step 4, overwrite slot config
            $this->overwriteSlotConfig($sections, $overwrite);

            // step 5, resolve slot data
            $this->loadSlotData($sections, $resolverContext);
        }

        $this->dispatcher->dispatch(new CmsPageLoadedEvent($request, $pages, $context));

        $this->cacheTagCollector->addTag(...$this->extractProductIds($pages));

        return $result;
    }

    /**
     * @return EntitySearchResult<CmsPageCollection>
     */
    private function loadPages(Criteria $criteria, SalesChannelContext $context): EntitySearchResult
    {
        if ($this->cache === null || !$this->isCacheable($criteria, $context)) {
            return $this->searchAndSort($criteria, $context);
        }

        $fresh = null;

        $compressed = $this->cache->get(
            $this->buildCacheKey($criteria, $context),
            function (ItemInterface $item, bool &$save) use ($criteria, $context, &$fresh): string {
                $fresh = $this->searchAndSort($criteria, $context);
                $pages = $fresh->getEntities();

                if ($pages->count() === 0) {
                    $save = false;

                    return '';
                }

                $pageIds = array_values(array_unique(array_filter(
                    [...$criteria->getIds(), ...$pages->getIds()],
                    \is_string(...),
                )));

                $tags = [];
                foreach ($pageIds as $pageId) {
                    $tags[] = self::buildCacheTag($pageId);
                    $tags[] = EntityCacheKeyGenerator::buildCmsTag($pageId);
                }

                $item->tag($tags);

                return CacheValueCompressor::compress([
                    'total' => $fresh->getTotal(),
                    'entities' => $pages,
                ]);
            }
        );

        if ($fresh instanceof EntitySearchResult) {
            return $fresh;
        }

        /** @var array{total: int, entities: CmsPageCollection} $cached */
        $cached = CacheValueCompressor::uncompress($compressed);

        return new EntitySearchResult(
            CmsPageDefinition::ENTITY_NAME,
            $cached['total'],
            $cached['entities'],
            null,
            $criteria,
            $context->getContext(),
        );
    }

    /**
     * @return EntitySearchResult<CmsPageCollection>
     */
    private function searchAndSort(Criteria $criteria, SalesChannelContext $context): EntitySearchResult
    {
        $result = $this->cmsPageRepository->search($criteria, $context->getContext());

        foreach ($result->getEntities() as $page) {
            $sections = $page->getSections();

            if ($sections === null) {
                continue;
            }

            $sections->sort(static fn (CmsSectionEntity $a, CmsSectionEntity $b): int => $a->getPosition() <=> $b->getPosition());

            foreach ($sections as $section) {
                $blocks = $section->getBlocks();
                if ($blocks === null) {
                    continue;
                }
                $blocks->sort(static fn (CmsBlockEntity $a, CmsBlockEntity $b): int => $a->getPosition() <=> $b->getPosition());

                foreach ($blocks as $block) {
                    $slots = $block->getSlots();
                    if ($slots === null) {
                        continue;
                    }
                    $slots->sort(static fn (CmsSlotEntity $a, CmsSlotEntity $b): int => $a->getSlot() <=> $b->getSlot());
                }
            }
        }

        return $result;
    }

    private function isCacheable(Criteria $criteria, SalesChannelContext $context): bool
    {
        if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
            return false;
        }

        if ($criteria->getIds() === []) {
            return false;
        }

        return $this->isCacheableCriteria($criteria, self::CACHEABLE_ASSOCIATIONS);
    }

    /**
     * @param array<string, mixed> $allowedAssociations
     */
    private function isCacheableCriteria(Criteria $criteria, array $allowedAssociations): bool
    {
        if (
            $criteria->getFilters() !== []
            || $criteria->getPostFilters() !== []
            || $criteria->getQueries() !== []
            || $criteria->getAggregations() !== []
            || $criteria->getGroupFields() !== []
            || $criteria->getTerm() !== null
            || $criteria->getExtensions() !== []
        ) {
            return false;
        }

        foreach ($criteria->getAssociations() as $name => $associationCriteria) {
            if (!\array_key_exists($name, $allowedAssociations) || !\is_array($allowedAssociations[$name])) {
                return false;
            }

            if (
                $associationCriteria->getIds() !== []
                || $associationCriteria->getSorting() !== []
                || $associationCriteria->getLimit() !== null
                || $associationCriteria->getOffset() !== null
                || $associationCriteria->getFields() !== []
                || $associationCriteria->getExcludedFields() !== []
                || !$this->isCacheableCriteria($associationCriteria, $allowedAssociations[$name])
            ) {
                return false;
            }
        }

        return true;
    }

    private function buildCacheKey(Criteria $criteria, SalesChannelContext $context): string
    {
        return self::CACHE_KEY_PREFIX . Hasher::hash([
            $this->cacheKeyGenerator->getCriteriaHash($criteria),
            $context->getContext()->getLanguageIdChain(),
            $context->getDomainId(),
        ]);
    }

    private function loadSlotData(CmsSectionCollection $sections, ResolverContext $resolverContext): void
    {
        $blocks = $sections->getBlocks();
        $slots = $this->slotDataResolver->resolve($blocks->getSlots(), $resolverContext);

        $blocks->setSlots($slots);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function overwriteSlotConfig(CmsSectionCollection $sections, array $config): void
    {
        foreach ($sections->getBlocks()->getSlots() as $slot) {
            if ($slot->getConfig() === null && $slot->getTranslation('config') !== null) {
                $slot->setConfig($slot->getTranslation('config'));
            }

            if ($config === []) {
                continue;
            }

            if (!isset($config[$slot->getId()])) {
                continue;
            }

            $defaultConfig = $slot->getConfig() ?? [];
            $merged = $this->overrideArray($defaultConfig, $config[$slot->getId()]);

            $slot->setConfig($merged);
            $slot->addTranslated('config', $merged);
        }
    }

    /**
     * @param EntityCollection<CmsPageEntity> $pages
     *
     * @return array<string>
     */
    private function extractProductIds(EntityCollection $pages): array
    {
        $ids = [];
        $streamIds = [];

        /** @var CmsPageEntity $page */
        foreach ($pages as $page) {
            $slots = $page->getElementsOfType('product-slider');

            /** @var CmsSlotEntity $slot */
            foreach ($slots as $slot) {
                $slider = $slot->getData();

                if (!$slider instanceof ProductSliderStruct) {
                    continue;
                }

                if ($slider->getStreamId() !== null) {
                    $streamIds[] = $slider->getStreamId();
                }

                if ($slider->getProducts() === null) {
                    continue;
                }
                foreach ($slider->getProducts() as $product) {
                    $ids[] = $product->getId();
                    $ids[] = $product->getParentId();
                }
            }

            $slots = $page->getElementsOfType('product-box');
            /** @var CmsSlotEntity $slot */
            foreach ($slots as $slot) {
                $box = $slot->getData();

                if (!$box instanceof ProductBoxStruct) {
                    continue;
                }
                if ($box->getProduct() === null) {
                    continue;
                }

                $ids[] = $box->getProduct()->getId();
                $ids[] = $box->getProduct()->getParentId();
            }

            $ids = array_values(array_unique(array_filter($ids)));
        }

        return [
            ...array_map(EntityCacheKeyGenerator::buildProductTag(...), $ids),
            ...array_map(EntityCacheKeyGenerator::buildStreamTag(...), $streamIds),
            ...array_map(EntityCacheKeyGenerator::buildCmsTag(...), $pages->getIds()),
        ];
    }

    /**
     * Recursively overrides the original array with values from the override array.
     * Merges recursively for associative arrays and replaces completely for index arrays.
     *
     * @param array<string, mixed> $original
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function overrideArray(array $original, array $override): array
    {
        foreach ($override as $key => $value) {
            $originalValue = $original[$key] ?? null;
            if (
                \is_array($originalValue)
                && \is_array($value)
                && !array_is_list($originalValue)
                && !array_is_list($value)
            ) {
                $original[$key] = $this->overrideArray($originalValue, $value);
                continue;
            }

            // Simple value override
            $original[$key] = $value;
        }

        return $original;
    }
}
