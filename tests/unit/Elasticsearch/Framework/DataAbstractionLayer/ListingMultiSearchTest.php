<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use OpenSearch\Exception\ForbiddenHttpException;
use OpenSearchDSL\Aggregation\Bucketing\TermsAggregation as TermsBucket;
use OpenSearchDSL\Aggregation\Metric\MaxAggregation as MaxMetric;
use OpenSearchDSL\Query\TermLevel\TermQuery;
use OpenSearchDSL\Search;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MaxResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearcherInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticSalesChannelRepository;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregatorHydrator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntitySearcher;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntitySearchHydrator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntitySearcherSearchEvent;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ListingAggregations;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchEntitySearcher::class)]
final class ListingMultiSearchTest extends TestCase
{
    private Client&MockObject $client;

    private ElasticsearchEntitySearcher $searcher;

    private ElasticsearchEntityAggregator $aggregator;

    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->client = $this->createMock(Client::class);
        $helper = static::createStub(ElasticsearchHelper::class);
        $helper->method('allowSearch')->willReturn(true);
        $helper->method('getIndexName')->willReturn('products');
        $helper->method('addAggregations')->willReturnCallback(static function (ProductDefinition $definition, Criteria $criteria, Search $search): void {
            foreach ($criteria->getAggregations() as $aggregation) {
                $search->addAggregation($aggregation instanceof MaxAggregation
                    ? new MaxMetric($aggregation->getName(), $aggregation->getField())
                    : new TermsBucket($aggregation->getName(), $aggregation->getField()));
            }
        });
        $parser = static::createStub(CriteriaParser::class);
        $parser->method('buildAccessor')->willReturn('displayGroup');
        $parser->method('parseFilter')->willReturn(new TermQuery('active', true));
        $this->dispatcher = new EventDispatcher();
        $this->searcher = new ElasticsearchEntitySearcher(
            $this->client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            $parser,
            new ElasticsearchEntitySearchHydrator(),
            $this->dispatcher,
            '5s',
            'query_then_fetch',
            3000
        );
        $this->aggregator = new ElasticsearchEntityAggregator(
            $helper,
            $this->client,
            static::createStub(EntityAggregatorInterface::class),
            new ElasticsearchEntityAggregatorHydrator(static::createStub(DefinitionInstanceRegistry::class)),
            $this->dispatcher,
            '5s',
            'query_then_fetch'
        );
    }

    public function testSearchListenerChangesApplyToPageAndCount(): void
    {
        $this->dispatcher->addListener(ElasticsearchEntitySearcherSearchEvent::class, static function (ElasticsearchEntitySearcherSearchEvent $event): void {
            $event->getSearch()->addQuery(new TermQuery('priority', true));
            $event->getSearch()->setSize(7);
        });
        $this->client->expects($this->never())->method('search');
        $body = [];
        $this->client->expects($this->once())->method('msearch')->willReturnCallback(static function (array $params) use (&$body): array {
            $body = $params['body'];

            return ['responses' => [
                ['hits' => ['hits' => []]],
                ['aggregations' => ['total-count' => ['value' => 12]]],
            ]];
        });

        $result = $this->searcher->search(new ProductDefinition(), $this->createListing(), Context::createDefaultContext());

        [, $page, , $count] = $body;
        static::assertSame(['term' => ['priority' => true]], $page['query']);
        static::assertSame($page['query'], $count['query']);
        static::assertSame(7, $page['size']);
        static::assertSame(0, $count['size']);
        static::assertSame(12, $result->getTotal());
    }

    public function testSearchListenerCanKeepHitsAndCountInOneSearch(): void
    {
        $this->dispatcher->addListener(ElasticsearchEntitySearcherSearchEvent::class, static function (ElasticsearchEntitySearcherSearchEvent $event): void {
            $event->getCriteria()->addState(Criteria::STATE_DISABLE_ELASTICSEARCH_MULTI_SEARCH);
        });
        $this->client->expects($this->never())->method('msearch');
        $this->client->expects($this->once())->method('search')->willReturn([
            'hits' => ['hits' => [['_id' => 'p1', '_score' => null]]],
            'aggregations' => ['total-count' => ['value' => 12]],
        ]);

        $result = $this->searcher->search(new ProductDefinition(), $this->createListing(), Context::createDefaultContext());

        static::assertSame(['p1'], $result->getIds());
        static::assertSame(12, $result->getTotal());
    }

    public function testFilterRefreshRespectsMultiSearchOptOut(): void
    {
        $criteria = $this->createListing();
        $criteria->setLimit(0);
        $criteria->addState(Criteria::STATE_DISABLE_ELASTICSEARCH_MULTI_SEARCH);
        $criteria->addAggregation(new TermsAggregation('properties', 'product.properties.id'));
        $criteria->addAggregation(new MaxAggregation('rating', 'ratingAverage'));
        $this->client->expects($this->never())->method('msearch');
        $this->client->expects($this->once())->method('search')->willReturn(['aggregations' => [
            'properties' => ['buckets' => []],
            'rating' => ['value' => 4],
        ]]);

        $result = $this->aggregator->aggregate(new ProductDefinition(), $criteria, Context::createDefaultContext());

        static::assertInstanceOf(TermsResult::class, $result->get('properties'));
        static::assertInstanceOf(MaxResult::class, $result->get('rating'));
    }

    public function testListingReusesFilterBucketsEvenOnAnEmptyPage(): void
    {
        $context = Generator::generateSalesChannelContext();
        $definition = new ProductDefinition();
        $this->client->expects($this->never())->method('search');
        $this->client->expects($this->once())->method('msearch')->willReturnCallback(static function (array $params): array {
            static::assertSame(4, $params['max_concurrent_searches']);
            [$pageHeader, $page, $countHeader, $count, $filterHeader, $filters, $propertyHeader, $properties] = $params['body'];
            static::assertSame($filterHeader, $propertyHeader);
            static::assertSame(['properties'], array_keys($properties['aggregations']));
            static::assertSame(['rating', 'options'], array_keys($filters['aggregations']));
            unset($properties['aggregations']);
            static::assertSame($properties, array_diff_key($filters, ['aggregations' => true]));
            static::assertFalse($pageHeader['request_cache']);
            static::assertTrue($filterHeader['request_cache']);
            static::assertTrue($countHeader['request_cache']);
            static::assertSame(24, $page['from']);
            static::assertArrayNotHasKey('from', $count);
            static::assertArrayNotHasKey('collapse', $count);
            static::assertSame(3000, $count['aggregations']['total-count']['cardinality']['precision_threshold']);
            static::assertSame('ratingAverage', $filters['aggregations']['rating']['max']['field']);

            return ['responses' => [
                ['hits' => ['hits' => []]],
                ['aggregations' => ['total-count' => ['value' => 12]]],
                ['aggregations' => ['rating' => ['value' => 4], 'options' => ['buckets' => []]]],
                ['aggregations' => ['properties' => ['buckets' => [['key' => 'red', 'doc_count' => 3]]]]],
            ]];
        });
        $loader = $this->createLoader($definition, $context->getContext());
        $criteria = new Criteria();
        $criteria->setOffset(24);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
        $criteria->addAggregation(new MaxAggregation('rating', 'ratingAverage'));
        $criteria->addAggregation(new TermsAggregation('properties', 'product.properties.id'));
        $criteria->addAggregation(new TermsAggregation('options', 'product.options.id'));

        $result = $loader->load($criteria, $context);

        $rating = $result->getAggregations()->get('rating');
        static::assertInstanceOf(MaxResult::class, $rating);
        static::assertSame(4, $rating->getMax());
        $properties = $result->getAggregations()->get('properties');
        static::assertInstanceOf(TermsResult::class, $properties);
        static::assertSame(['red'], $properties->getKeys());
        static::assertInstanceOf(TermsResult::class, $result->getAggregations()->get('options'));
        static::assertFalse($result->hasExtension(ProductListingLoader::LISTING_AGGREGATIONS));
    }

    public function testFilterRefreshReusesBothSearchBodies(): void
    {
        $context = Generator::generateSalesChannelContext();
        $definition = new ProductDefinition();
        $criteria = new Criteria();
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
        $criteria->addAggregation(new TermsAggregation('properties', 'product.properties.id'));
        $criteria->addAggregation(new MaxAggregation('rating', 'ratingAverage'));
        $requests = [];
        $filters = [
            ['aggregations' => ['rating' => ['value' => 4]]],
            ['aggregations' => ['properties' => ['buckets' => []]]],
        ];
        $this->client->expects($this->never())->method('search');
        $this->client->expects($this->exactly(2))->method('msearch')->willReturnCallback(static function (array $params) use (&$requests, $filters): array {
            $requests[] = $params['body'];

            return ['responses' => \count($requests) === 1 ? [
                ['hits' => ['hits' => []]],
                ['aggregations' => ['total-count' => ['value' => 12]]],
                ...$filters,
            ] : $filters];
        });

        $listing = $this->createLoader($definition, $context->getContext())->load($criteria, $context);
        $criteria->setLimit(0);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);
        $refresh = $this->createLoader($definition, $context->getContext())->load($criteria, $context);

        static::assertCount(4, $requests[1]);
        static::assertSame(\array_slice($requests[0], 4), $requests[1]);
        static::assertCount(2, $refresh->getAggregations());
        static::assertEquals($listing->getAggregations(), $refresh->getAggregations());
    }

    public function testPropertyOnlyListingOmitsEmptyFilterSearch(): void
    {
        $criteria = $this->createListing();
        $criteria->addAggregation(new TermsAggregation('properties', 'product.properties.id'));
        $this->client->expects($this->once())->method('msearch')->willReturnCallback(static function (array $params): array {
            static::assertCount(6, $params['body']);
            static::assertSame(3, $params['max_concurrent_searches']);

            return ['responses' => [
                ['hits' => ['hits' => []]],
                ['aggregations' => ['total-count' => ['value' => 12]]],
                ['aggregations' => ['properties' => ['buckets' => []]]],
            ]];
        });

        $result = $this->searcher->search(new ProductDefinition(), $criteria, Context::createDefaultContext());

        static::assertTrue($result->hasExtension(ProductListingLoader::LISTING_AGGREGATIONS));
    }

    public function testFailedPropertySearchDiscardsPartialFilters(): void
    {
        $criteria = $this->createListing();
        $criteria->addAggregation(new TermsAggregation('properties', 'product.properties.id'));
        $criteria->addAggregation(new MaxAggregation('rating', 'ratingAverage'));
        $this->client->expects($this->once())->method('msearch')->willReturn(['responses' => [
            ['hits' => ['hits' => []]],
            ['aggregations' => ['total-count' => ['value' => 12]]],
            ['aggregations' => ['rating' => ['value' => 4]]],
            ['timed_out' => true, 'aggregations' => ['properties' => ['buckets' => []]]],
        ]]);
        $this->client->expects($this->never())->method('search');

        $result = $this->searcher->search(new ProductDefinition(), $criteria, Context::createDefaultContext());

        static::assertSame(12, $result->getTotal());
        static::assertFalse($result->hasExtension(ProductListingLoader::LISTING_AGGREGATIONS));
    }

    public function testListingWithoutFacetsKeepsPostFilteredTotal(): void
    {
        $criteria = $this->createListing();
        $criteria->addPostFilter(new EqualsFilter('active', true));
        $this->client->expects($this->once())->method('msearch')->willReturnCallback(static function (array $params): array {
            static::assertCount(4, $params['body']);
            $count = $params['body'][3]['aggregations']['total-filtered-count'];
            static::assertSame(['term' => ['active' => true]], $count['filter']);
            static::assertSame('displayGroup', $count['aggregations']['total-count']['cardinality']['field']);

            return ['responses' => [
                ['hits' => ['hits' => [['_id' => 'p1', '_score' => null]]]],
                ['aggregations' => ['total-filtered-count' => ['total-count' => ['value' => 7]]]],
            ]];
        });

        $result = $this->searcher->search(new ProductDefinition(), $criteria, Context::createDefaultContext());

        static::assertSame(7, $result->getTotal());
        static::assertSame(['p1'], $result->getIds());
    }

    public function testFailedCountRetriesOriginalGroupedSearch(): void
    {
        $this->client->expects($this->once())->method('msearch')->willReturn(['responses' => [
            ['hits' => ['hits' => []]], ['error' => ['type' => 'search_phase_execution_exception']],
        ]]);
        $this->client->expects($this->once())->method('search')->willReturn([
            'hits' => ['hits' => []], 'aggregations' => ['total-count' => ['value' => 42]],
        ]);

        $result = $this->searcher->search(new ProductDefinition(), $this->createListing(), Context::createDefaultContext());

        static::assertSame(42, $result->getTotal());
    }

    public function testDeniedMultiSearchUsesTheIndexedSearch(): void
    {
        $this->client->expects($this->once())->method('msearch')->willThrowException(new ForbiddenHttpException());
        $this->client->expects($this->once())->method('search')->willReturn([
            'hits' => ['hits' => []], 'aggregations' => ['total-count' => ['value' => 42]],
        ]);

        $result = $this->searcher->search(new ProductDefinition(), $this->createListing(), Context::createDefaultContext());

        static::assertSame(42, $result->getTotal());
    }

    public function testChangedFilterRequestDiscardsPrefetchedBuckets(): void
    {
        $criteria = $this->createListing();
        $criteria->addAggregation(new MaxAggregation('rating', 'ratingAverage'));
        $criteria->addExtension(ProductListingLoader::LISTING_AGGREGATIONS, new ListingAggregations(
            ['index' => 'different'],
            ['aggregations' => ['rating' => ['value' => 1]]]
        ));
        $this->client->expects($this->once())->method('search')->willReturn(['aggregations' => ['rating' => ['value' => 5]]]);

        $result = $this->aggregator->aggregate(new ProductDefinition(), $criteria, Context::createDefaultContext());

        $rating = $result->get('rating');
        static::assertInstanceOf(MaxResult::class, $rating);
        static::assertSame(5, $rating->getMax());
    }

    private function createLoader(ProductDefinition $definition, Context $context): ProductListingLoader
    {
        $repository = StaticSalesChannelRepository::of(ProductCollection::class, [
            fn (Criteria $c) => $this->searcher->search($definition, clone $c, $context),
            fn (Criteria $c) => $this->aggregator->aggregate($definition, clone $c, $context),
        ]);
        $dispatcher = new EventDispatcher();

        return new ProductListingLoader(
            $repository,
            static::createStub(SystemConfigService::class),
            static::createStub(Connection::class),
            $dispatcher,
            static::createStub(AbstractProductCloseoutFilterFactory::class),
            new ExtensionDispatcher($dispatcher)
        );
    }

    private function createListing(): Criteria
    {
        $criteria = new Criteria();
        $criteria->addState(ProductListingLoader::LISTING_AGGREGATIONS);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
        $criteria->addGroupField(new FieldGrouping('displayGroup'));

        return $criteria;
    }
}
