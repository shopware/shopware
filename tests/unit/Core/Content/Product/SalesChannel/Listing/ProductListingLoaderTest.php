<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SalesChannel\Listing;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Events\ProductListingResolvePreviewEvent;
use Shopware\Core\Content\Product\Extension\LoadPreviewExtension;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\Search\ResolvedCriteriaProductSearchRoute;
use Shopware\Core\Content\Product\SearchKeyword\ScoredMatchesMarker;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticSalesChannelRepository;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductListingLoader::class)]
class ProductListingLoaderTest extends TestCase
{
    private MockObject&SystemConfigService $systemConfigService;

    private Stub&Connection $connection;

    private EventDispatcher $eventDispatcher;

    private Stub&AbstractProductCloseoutFilterFactory $productCloseoutFilterFactory;

    private SalesChannelContext $salesChannelContext;

    protected function setUp(): void
    {
        $this->systemConfigService = $this->createMock(SystemConfigService::class);
        $this->connection = static::createStub(Connection::class);
        $this->eventDispatcher = new EventDispatcher();
        $this->productCloseoutFilterFactory = static::createStub(AbstractProductCloseoutFilterFactory::class);
        $this->salesChannelContext = Generator::generateSalesChannelContext();
    }

    public function testLoadAddsDisplayGroupGroupingByDefault(): void
    {
        $this->systemConfigService
            ->expects($this->exactly(2))
            ->method('getBool')
            ->willReturnCallback(function (string $key, string $salesChannelId): bool {
                static::assertSame($this->salesChannelContext->getSalesChannelId(), $salesChannelId);

                return match ($key) {
                    'core.listing.partialDataLoading' => false,
                    'core.listing.hideCloseoutProductsWhenOutOfStock' => false,
                    default => throw new \RuntimeException('Unexpected config key ' . $key),
                };
            });

        $searchIds = function (Criteria $criteria): IdSearchResult {
            static::assertCount(1, $criteria->getGroupFields());
            static::assertTrue(array_filter(
                $criteria->getFilters(),
                static fn (Filter $filter): bool => $filter instanceof NotEqualsFilter && $filter->getField() === 'displayGroup'
            ) !== []);

            return $this->createIdSearchResult($criteria, [
                'red-l' => ['score' => 10.0],
                'blue-m' => ['score' => 5.0],
            ]);
        };

        $this->eventDispatcher->addListener(
            ExtensionDispatcher::pre(LoadPreviewExtension::NAME),
            static function (LoadPreviewExtension $extension): void {
                $extension->result = array_combine($extension->ids, $extension->ids);
                $extension->stopPropagation();
            }
        );

        $search = function (Criteria $criteria): EntitySearchResult {
            static::assertSame(['red-l', 'blue-m'], $criteria->getIds());
            static::assertTrue($criteria->hasAssociation('options'));

            return $this->createProductSearchResult($criteria, ['red-l', 'blue-m']);
        };

        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [$searchIds, new AggregationResultCollection(), $search]);

        $result = $this->createLoader($repository)->load(new Criteria(), $this->salesChannelContext);

        static::assertSame(['red-l', 'blue-m'], array_values($result->getEntities()->getIds()));
        static::assertSame(2, $result->getTotal());
    }

    public function testLoadSkipsGroupingAndPreviewWhenDirectVariantStateIsPresent(): void
    {
        $previewLoaded = false;
        $resolvePreviewEventSeen = false;

        $this->systemConfigService
            ->expects($this->exactly(2))
            ->method('getBool')
            ->willReturnCallback(function (string $key, string $salesChannelId): bool {
                static::assertSame($this->salesChannelContext->getSalesChannelId(), $salesChannelId);

                return match ($key) {
                    'core.listing.partialDataLoading' => false,
                    'core.listing.hideCloseoutProductsWhenOutOfStock' => false,
                    default => throw new \RuntimeException('Unexpected config key ' . $key),
                };
            });

        $searchIds = function (Criteria $criteria): IdSearchResult {
            static::assertCount(0, $criteria->getGroupFields());
            static::assertFalse(array_filter(
                $criteria->getFilters(),
                static fn (Filter $filter): bool => $filter instanceof NotEqualsFilter && $filter->getField() === 'displayGroup'
            ) !== []);

            return $this->createIdSearchResult($criteria, [
                'variant-a' => ['score' => 10.0],
                'variant-b' => ['score' => 5.0],
            ]);
        };

        $this->eventDispatcher->addListener(
            ExtensionDispatcher::pre(LoadPreviewExtension::NAME),
            static function () use (&$previewLoaded): void {
                $previewLoaded = true;
            }
        );

        $this->eventDispatcher->addListener(
            ProductListingResolvePreviewEvent::class,
            static function (ProductListingResolvePreviewEvent $event) use (&$resolvePreviewEventSeen): void {
                $resolvePreviewEventSeen = true;
                static::assertFalse($event->hasOptionFilter());
                static::assertSame([
                    'variant-a' => 'variant-a',
                    'variant-b' => 'variant-b',
                ], $event->getMapping());
            }
        );

        $search = function (Criteria $criteria): EntitySearchResult {
            static::assertSame(['variant-a', 'variant-b'], $criteria->getIds());
            static::assertTrue($criteria->hasAssociation('options'));

            return $this->createProductSearchResult($criteria, ['variant-a', 'variant-b']);
        };

        $criteria = new Criteria();
        $criteria->addState(ProductListingLoader::STATE_SKIP_ADD_GROUPING);

        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [$searchIds, new AggregationResultCollection(), $search]);

        $result = $this->createLoader($repository)->load($criteria, $this->salesChannelContext);

        static::assertFalse($previewLoaded);
        static::assertTrue($resolvePreviewEventSeen);
        static::assertSame(['variant-a', 'variant-b'], array_values($result->getEntities()->getIds()));
    }

    #[DataProvider('includeInactiveProvider')]
    public function testIncludeInactiveStateKeepsUnavailableProducts(bool $includeInactive): void
    {
        $closeoutFilter = new MultiFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('isCloseout', true)]);
        $this->productCloseoutFilterFactory->method('create')->willReturn($closeoutFilter);

        $this->systemConfigService
            ->expects($this->exactly($includeInactive ? 1 : 2))
            ->method('getBool')
            ->willReturnCallback(static fn (string $key): bool => match ($key) {
                'core.listing.partialDataLoading' => false,
                'core.listing.hideCloseoutProductsWhenOutOfStock' => true,
                default => throw new \RuntimeException('Unexpected config key ' . $key),
            });

        $searchIds = function (Criteria $criteria) use ($closeoutFilter, $includeInactive): IdSearchResult {
            if ($includeInactive) {
                static::assertNotContainsEquals($closeoutFilter, $criteria->getFilters());
            } else {
                static::assertContainsEquals($closeoutFilter, $criteria->getFilters());
            }

            return $this->createIdSearchResult($criteria, ['inactive' => ['score' => 1.0]]);
        };

        $this->eventDispatcher->addListener(
            ExtensionDispatcher::pre(LoadPreviewExtension::NAME),
            static function (LoadPreviewExtension $extension): void {
                $extension->result = array_combine($extension->ids, $extension->ids);
                $extension->stopPropagation();
            }
        );

        $availableFilter = new ProductAvailableFilter('sales-channel-id');

        $search = function (Criteria $criteria) use ($availableFilter, $includeInactive): EntitySearchResult {
            static::assertSame(['inactive'], $criteria->getIds());
            // without a ProductAvailableFilter the sales channel repository adds its default one, which requires active products
            static::assertEquals($includeInactive ? [$availableFilter] : [], $criteria->getFilters());

            return $this->createProductSearchResult($criteria, ['inactive']);
        };

        $criteria = new Criteria();
        $criteria->addFilter($availableFilter);
        if ($includeInactive) {
            $criteria->addState(ProductListingLoader::STATE_INCLUDE_INACTIVE);
        }

        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [$searchIds, new AggregationResultCollection(), $search]);

        $result = $this->createLoader($repository)->load($criteria, $this->salesChannelContext);

        static::assertSame(['inactive'], array_values($result->getEntities()->getIds()));
    }

    public static function includeInactiveProvider(): \Generator
    {
        yield 'storefront listing' => [false];
        yield 'include inactive' => [true];
    }

    public function testLoadResolvesPreviewOnSearchRouteWithOptionPostFilterWhenFindBestVariantIsDisabled(): void
    {
        $previewLoaded = false;
        $resolvePreviewEventSeen = false;
        $configKeys = [];

        $this->systemConfigService
            ->expects($this->exactly(4))
            ->method('getBool')
            ->willReturnCallback(function (string $key, string $salesChannelId) use (&$configKeys): bool {
                static::assertSame($this->salesChannelContext->getSalesChannelId(), $salesChannelId);
                $configKeys[] = $key;

                return match ($key) {
                    'core.listing.partialDataLoading' => false,
                    'core.listing.hideCloseoutProductsWhenOutOfStock' => false,
                    'core.listing.findBestVariant' => false,
                    default => throw new \RuntimeException('Unexpected config key ' . $key),
                };
            });

        $searchIds = function (Criteria $criteria): IdSearchResult {
            static::assertSame([], $criteria->getIds());

            return $this->createIdSearchResult($criteria, [
                'variant-id' => ['score' => 10.0],
            ]);
        };

        $this->eventDispatcher->addListener(
            ExtensionDispatcher::pre(LoadPreviewExtension::NAME),
            static function (LoadPreviewExtension $extension) use (&$previewLoaded): void {
                $previewLoaded = true;
                static::assertEquals([new EqualsFilter('product.options.id', 'option-id')], $extension->postFilters);
                $extension->result = [
                    'variant-id' => 'preview-id',
                ];
                $extension->stopPropagation();
            }
        );

        $this->eventDispatcher->addListener(
            ProductListingResolvePreviewEvent::class,
            static function (ProductListingResolvePreviewEvent $event) use (&$resolvePreviewEventSeen): void {
                $resolvePreviewEventSeen = true;
                static::assertTrue($event->hasOptionFilter());
                static::assertSame(['variant-id' => 'preview-id'], $event->getMapping());
            }
        );

        $search = function (Criteria $criteria): EntitySearchResult {
            static::assertSame(['preview-id'], $criteria->getIds());
            static::assertTrue($criteria->hasAssociation('options'));

            return $this->createProductSearchResult($criteria, ['preview-id']);
        };

        $criteria = new Criteria();
        $criteria->addState(ResolvedCriteriaProductSearchRoute::STATE);
        $criteria->addPostFilter(new EqualsFilter('product.options.id', 'option-id'));

        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [$searchIds, new AggregationResultCollection(), $search]);

        $result = $this->createLoader($repository)->load($criteria, $this->salesChannelContext);

        static::assertTrue($previewLoaded);
        static::assertTrue($resolvePreviewEventSeen);
        static::assertSame([
            'core.listing.partialDataLoading',
            'core.listing.findBestVariant',
            'core.listing.hideCloseoutProductsWhenOutOfStock',
            'core.listing.findBestVariant',
        ], $configKeys);
        static::assertSame(['preview-id'], array_values($result->getEntities()->getIds()));
    }

    public function testLoadSkipsPreviewOnSearchRouteWhenFindBestVariantIsEnabled(): void
    {
        $previewLoaded = false;

        $this->systemConfigService
            ->expects($this->exactly(4))
            ->method('getBool')
            ->willReturnCallback(function (string $key, string $salesChannelId): bool {
                static::assertSame($this->salesChannelContext->getSalesChannelId(), $salesChannelId);

                return match ($key) {
                    'core.listing.partialDataLoading' => false,
                    'core.listing.hideCloseoutProductsWhenOutOfStock' => false,
                    'core.listing.findBestVariant' => true,
                    default => throw new \RuntimeException('Unexpected config key ' . $key),
                };
            });

        $searchIds = function (Criteria $criteria): IdSearchResult {
            static::assertSame([], $criteria->getIds());
            static::assertContains(Criteria::STATE_SCORE_RANKED_GROUPING, $criteria->getStates());

            return $this->createIdSearchResult($criteria, [
                'variant-id' => ['score' => 10.0],
            ]);
        };

        $this->eventDispatcher->addListener(
            ExtensionDispatcher::pre(LoadPreviewExtension::NAME),
            static function () use (&$previewLoaded): void {
                $previewLoaded = true;
            }
        );

        $search = function (Criteria $criteria): EntitySearchResult {
            static::assertSame(['variant-id'], $criteria->getIds());
            static::assertTrue($criteria->hasAssociation('options'));

            return $this->createProductSearchResult($criteria, ['variant-id']);
        };

        $criteria = new Criteria();
        $criteria->addState(ResolvedCriteriaProductSearchRoute::STATE);

        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [$searchIds, new AggregationResultCollection(), $search]);

        $result = $this->createLoader($repository)->load($criteria, $this->salesChannelContext);

        static::assertFalse($previewLoaded);
        static::assertSame(['variant-id'], array_values($result->getEntities()->getIds()));
    }

    public function testScoreRankedGroupingExcludesProductsWithVariants(): void
    {
        $actual = $this->resolveSearchIds(findBestVariant: true);

        $expected = new Criteria();
        $expected->addState(ResolvedCriteriaProductSearchRoute::STATE);
        $expected->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $expected->addGroupField(new FieldGrouping('displayGroup'));
        $expected->addFilter(new NotEqualsFilter('displayGroup', null));
        $expected->addState(Criteria::STATE_SCORE_RANKED_GROUPING);
        $expected->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
            new EqualsFilter('childCount', 0),
            new EqualsFilter('childCount', null),
        ]));

        static::assertEquals($expected, $actual);
    }

    public function testNonBestVariantSearchDoesNotExcludeProductsWithVariants(): void
    {
        $criteria = $this->resolveSearchIds(findBestVariant: false);

        static::assertFalse($criteria->hasState(Criteria::STATE_SCORE_RANKED_GROUPING));
        static::assertNull($this->findChildCountFilter($criteria));
    }

    public function testLoadPreviewsChecksMainVariantAgainstPostFilters(): void
    {
        $ids = new IdsCollection();
        $postFilter = new EqualsFilter('product.options.id', $ids->get('green'));

        [$availabilityCriteria, $resultIds] = $this->loadWithPreviews(
            [$this->createPreviewConfigRow($ids, 'found-a', 'parent-a', ['mainVariantId' => $ids->get('main-a')])],
            [$postFilter],
            []
        );

        static::assertContainsEquals(new AndFilter([$postFilter]), $availabilityCriteria->getFilters());
        static::assertSame([$ids->get('found-a')], $resultIds);
    }

    public function testLoadPreviewsExemptsParentFromPostFilters(): void
    {
        $ids = new IdsCollection();
        $postFilter = new EqualsFilter('product.options.id', $ids->get('green'));

        [$availabilityCriteria, $resultIds] = $this->loadWithPreviews(
            [
                $this->createPreviewConfigRow($ids, 'found-a', 'parent-a', ['mainVariantId' => $ids->get('main-a')]),
                $this->createPreviewConfigRow($ids, 'found-b', 'parent-b', ['mainVariantId' => $ids->get('main-b'), 'displayParent' => true]),
            ],
            [$postFilter],
            [$ids->get('parent-b')]
        );

        static::assertContainsEquals(new OrFilter([
            new EqualsAnyFilter('id', [$ids->get('parent-b')]),
            new AndFilter([$postFilter]),
        ]), $availabilityCriteria->getFilters());
        static::assertSame([$ids->get('found-a'), $ids->get('parent-b')], $resultIds);
    }

    public function testLoadPreviewsWithoutPostFiltersUsesMainVariant(): void
    {
        $ids = new IdsCollection();

        [$availabilityCriteria, $resultIds] = $this->loadWithPreviews(
            [$this->createPreviewConfigRow($ids, 'found-a', 'parent-a', ['mainVariantId' => $ids->get('main-a')])],
            [],
            [$ids->get('main-a')]
        );

        static::assertCount(1, $availabilityCriteria->getFilters());
        static::assertSame([$ids->get('main-a')], $resultIds);
    }

    public function testLoadPreviewsKeepsConfiguredVariantWhenIncludingInactive(): void
    {
        $ids = new IdsCollection();

        $this->productCloseoutFilterFactory->method('create')
            ->willReturn(new MultiFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('isCloseout', true)]));

        $availableFilter = new ProductAvailableFilter('sales-channel-id');
        $criteria = new Criteria();
        $criteria->addFilter($availableFilter);
        $criteria->addState(ProductListingLoader::STATE_INCLUDE_INACTIVE);

        [$availabilityCriteria, $resultIds] = $this->loadWithPreviews(
            [$this->createPreviewConfigRow($ids, 'found-a', 'parent-a', ['mainVariantId' => $ids->get('main-a')])],
            [],
            [$ids->get('main-a')],
            $criteria,
            true
        );

        // the configured variant is checked like the listing itself: no default available filter and no closeout filter
        static::assertEquals([$availableFilter], $availabilityCriteria->getFilters());
        static::assertSame([$ids->get('main-a')], $resultIds);
    }

    public function testAggregatesWithoutScoreQueriesWhileTheMarkedKeywordFilterAndQueriesAreUsed(): void
    {
        $criteria = self::createKeywordSearchCriteria();
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.manufacturer.name', 'saphir'), 100));

        $queries = $criteria->getQueries();

        [$searchCriteria, $aggregationCriteria] = $this->loadWithoutProducts($criteria);

        static::assertEquals($queries, $searchCriteria->getQueries());
        static::assertSame([], $aggregationCriteria->getQueries());
        static::assertEquals($searchCriteria->getFilters(), $aggregationCriteria->getFilters());
    }

    #[DataProvider('scoreQueriesKeptForAggregationsProvider')]
    public function testAggregatesWithScoreQueries(Criteria $criteria): void
    {
        [, $aggregationCriteria] = $this->loadWithoutProducts($criteria);

        static::assertNotSame([], $aggregationCriteria->getQueries());
        static::assertEquals($criteria->getQueries(), $aggregationCriteria->getQueries());
    }

    public static function scoreQueriesKeptForAggregationsProvider(): \Generator
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('product.searchKeywords.keyword', ['saphir']));
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.searchKeywords.keyword', 'saphir'), 0.4, 'product.searchKeywords.ranking'));

        yield 'the search builder did not mark the keyword filter' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $criteria->resetFilters();
        $criteria->addFilter(new EqualsAnyFilter('product.searchKeywords.keyword', ['saphir', 'ruby']));

        yield 'an extension replaced the marked keyword filter' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $queries = $criteria->getQueries();
        $criteria->resetQueries();
        $criteria->addQuery($queries[0]);

        yield 'an extension removed one of the marked score queries' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.manufacturer.name', 'saphir'), -10));

        yield 'a non-positive score query can still drop a filtered product' => [$criteria];
    }

    private static function createKeywordSearchCriteria(): Criteria
    {
        $marker = new ScoredMatchesMarker(2);

        $keywordFilter = new AndFilter([
            new EqualsAnyFilter('product.searchKeywords.keyword', ['saphir', 'saphir ring']),
            new RangeFilter('product.searchKeywords.ranking', [RangeFilter::GTE => 1]),
        ]);
        $keywordFilter->addExtension(ScoredMatchesMarker::EXTENSION_NAME, $marker);

        $criteria = new Criteria();
        $criteria->addFilter($keywordFilter);
        foreach (['saphir', 'saphir ring'] as $keyword) {
            $query = new ScoreQuery(new EqualsFilter('product.searchKeywords.keyword', $keyword), 0.4, 'product.searchKeywords.ranking');
            $query->addExtension(ScoredMatchesMarker::EXTENSION_NAME, $marker);
            $criteria->addQuery($query);
        }

        return $criteria;
    }

    /**
     * @return array{Criteria, Criteria}
     */
    private function loadWithoutProducts(Criteria $criteria): array
    {
        $this->systemConfigService
            ->expects($this->atLeastOnce())
            ->method('getBool')
            ->willReturnCallback(static fn (string $key): bool => match ($key) {
                'core.listing.partialDataLoading', 'core.listing.hideCloseoutProductsWhenOutOfStock' => false,
                default => throw new \RuntimeException('Unexpected config key ' . $key),
            });

        $searchCriteria = null;
        $aggregationCriteria = null;
        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [
            function (Criteria $criteria) use (&$searchCriteria): IdSearchResult {
                $searchCriteria = $criteria;

                return $this->createIdSearchResult($criteria, []);
            },
            static function (Criteria $criteria) use (&$aggregationCriteria): AggregationResultCollection {
                $aggregationCriteria = clone $criteria;

                return new AggregationResultCollection();
            },
        ]);

        $this->createLoader($repository)->load($criteria, $this->salesChannelContext);

        static::assertInstanceOf(Criteria::class, $searchCriteria);
        static::assertInstanceOf(Criteria::class, $aggregationCriteria);

        return [$searchCriteria, $aggregationCriteria];
    }

    /**
     * @param list<array{variantListingConfig: string, id: string, parentId: string}> $configRows
     * @param list<Filter> $postFilters
     * @param list<string> $availableIds
     *
     * @return array{Criteria, list<string>}
     */
    private function loadWithPreviews(array $configRows, array $postFilters, array $availableIds, ?Criteria $criteria = null, bool $hideCloseout = false): array
    {
        $this->systemConfigService
            ->expects($this->atLeastOnce())
            ->method('getBool')
            ->willReturnCallback(static fn (string $key): bool => match ($key) {
                'core.listing.partialDataLoading' => false,
                'core.listing.hideCloseoutProductsWhenOutOfStock' => $hideCloseout,
                default => throw new \RuntimeException('Unexpected config key ' . $key),
            });

        $this->connection->method('fetchAllAssociative')->willReturn($configRows);

        $availabilityCriteria = null;
        $searchIds = function (Criteria $criteria) use ($configRows, $availableIds, &$availabilityCriteria): IdSearchResult {
            if ($criteria->getIds() === []) {
                return $this->createIdSearchResult($criteria, array_fill_keys(array_column($configRows, 'id'), []));
            }

            $availabilityCriteria = $criteria;

            return $this->createIdSearchResult($criteria, array_fill_keys($availableIds, []));
        };
        $search = fn (Criteria $criteria): EntitySearchResult => $this->createProductSearchResult($criteria, array_values(array_filter($criteria->getIds(), is_string(...))));

        $criteria ??= new Criteria();
        foreach ($postFilters as $postFilter) {
            $criteria->addPostFilter($postFilter);
        }

        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [$searchIds, new AggregationResultCollection(), $searchIds, $search]);

        $result = $this->createLoader($repository)->load($criteria, $this->salesChannelContext);

        static::assertInstanceOf(Criteria::class, $availabilityCriteria);

        return [$availabilityCriteria, array_values($result->getEntities()->getIds())];
    }

    /**
     * @param array<string, mixed> $variantListingConfig
     *
     * @return array{variantListingConfig: string, id: string, parentId: string}
     */
    private function createPreviewConfigRow(IdsCollection $ids, string $childKey, string $parentKey, array $variantListingConfig): array
    {
        return [
            'variantListingConfig' => json_encode($variantListingConfig, \JSON_THROW_ON_ERROR),
            'id' => $ids->get($childKey),
            'parentId' => $ids->get($parentKey),
        ];
    }

    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    private function createLoader(SalesChannelRepository $productRepository): ProductListingLoader
    {
        return new ProductListingLoader(
            $productRepository,
            $this->systemConfigService,
            $this->connection,
            $this->eventDispatcher,
            $this->productCloseoutFilterFactory,
            new ExtensionDispatcher($this->eventDispatcher)
        );
    }

    /**
     * @param array<string, array<string, mixed>> $ids
     */
    private function createIdSearchResult(Criteria $criteria, array $ids): IdSearchResult
    {
        $data = [];
        foreach ($ids as $id => $row) {
            $data[$id] = [
                'primaryKey' => $id,
                'data' => $row,
            ];
        }

        return new IdSearchResult(\count($data), $data, $criteria, $this->salesChannelContext->getContext());
    }

    /**
     * @param list<string> $ids
     *
     * @return EntitySearchResult<ProductCollection>
     */
    private function createProductSearchResult(Criteria $criteria, array $ids): EntitySearchResult
    {
        $products = new ProductCollection();
        foreach ($ids as $id) {
            $products->add((new ProductEntity())->assign(['id' => $id]));
        }

        return new EntitySearchResult('product', $products->count(), $products, new AggregationResultCollection(), $criteria, $this->salesChannelContext->getContext());
    }

    /**
     * Runs a search-route listing through the public loader and returns the criteria the
     * loader resolved the ids with.
     */
    private function resolveSearchIds(bool $findBestVariant): Criteria
    {
        $this->systemConfigService
            ->expects($this->atLeastOnce())
            ->method('getBool')
            ->willReturnCallback(function (string $key, string $salesChannelId) use ($findBestVariant): bool {
                static::assertSame($this->salesChannelContext->getSalesChannelId(), $salesChannelId);

                return match ($key) {
                    'core.listing.findBestVariant' => $findBestVariant,
                    'core.listing.partialDataLoading', 'core.listing.hideCloseoutProductsWhenOutOfStock' => false,
                    default => throw new \RuntimeException('Unexpected config key ' . $key),
                };
            });

        $resolved = null;
        $searchIds = function (Criteria $criteria) use (&$resolved): IdSearchResult {
            $resolved = $criteria;

            // no ids: the loader stops right after resolving them
            return $this->createIdSearchResult($criteria, []);
        };

        $criteria = new Criteria();
        $criteria->addState(ResolvedCriteriaProductSearchRoute::STATE);

        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [$searchIds, new AggregationResultCollection()]);

        $this->createLoader($repository)->load($criteria, $this->salesChannelContext);

        static::assertInstanceOf(Criteria::class, $resolved);

        return $resolved;
    }

    private function findChildCountFilter(Criteria $criteria): ?MultiFilter
    {
        foreach ($criteria->getFilters() as $filter) {
            if (!$filter instanceof MultiFilter) {
                continue;
            }

            if (\in_array('childCount', $filter->getFields(), true)) {
                return $filter;
            }
        }

        return null;
    }
}
