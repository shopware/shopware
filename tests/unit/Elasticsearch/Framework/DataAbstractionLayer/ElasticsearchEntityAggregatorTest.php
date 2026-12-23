<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearch\Client;
use OpenSearch\Exception\BadRequestHttpException;
use OpenSearch\Exception\ForbiddenHttpException;
use OpenSearchDSL\Aggregation\Bucketing\FilterAggregation as DslFilterAggregation;
use OpenSearchDSL\Query\Compound\BoolQuery;
use OpenSearchDSL\Query\TermLevel\TermQuery;
use OpenSearchDSL\Search;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\StatsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Shopware\Elasticsearch\ElasticsearchException;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\AbstractElasticsearchAggregationHydrator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregatorHydrator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchedEvent;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchEntityAggregator::class)]
class ElasticsearchEntityAggregatorTest extends TestCase
{
    public function testNoAggregations(): void
    {
        $criteria = new Criteria();

        $client = $this->createMock(Client::class);
        // client should not be used if limit is 0
        $client->expects($this->never())
            ->method('search');

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);
        $helper
            ->method('addTerm')
            ->willThrowException(ElasticsearchException::emptyQuery());

        $searcher = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch',
            static::createStub(CriteriaParser::class)
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $result = $searcher->aggregate(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertCount(0, $result->getElements());
    }

    public function testEmptyQueryExceptionIsCatched(): void
    {
        $criteria = new Criteria();

        $client = $this->createMock(Client::class);
        // client should not be used if limit is 0
        $client->expects($this->never())
            ->method('search');

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);
        $helper
            ->method('addTerm')
            ->willThrowException(ElasticsearchException::emptyQuery());

        $searcher = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch',
            static::createStub(CriteriaParser::class)
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $result = $searcher->aggregate(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertCount(0, $result->getElements());
    }

    public function testAggregateWithTimeout(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->addAggregation(new TermsAggregation('test', 'test'));

        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('search')->with([
                'index' => '',
                'body' => [
                    'timeout' => '10s',
                    'size' => 0,
                    'track_total_hits' => false,
                ],
                'search_type' => 'dfs_query_then_fetch',
            ])->willReturn([]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);

        $searcher = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch',
            static::createStub(CriteriaParser::class)
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $searcher->aggregate(
            new ProductDefinition(),
            $criteria,
            $context
        );
    }

    public function testDispatchEvents(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addAggregation(new TermsAggregation('test', 'test'));

        $context = Context::createDefaultContext();

        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('search')->with([
                'index' => '',
                'body' => [
                    'timeout' => '10s',
                    'size' => 0,
                    'track_total_hits' => false,
                ],
                'search_type' => 'dfs_query_then_fetch',
            ])->willReturn([
                'hits' => [
                    'hits' => [],
                ],
            ]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);

        $dispatcher = new EventDispatcher();
        $searchEventDispatched = false;
        $searchedEventDispatched = false;

        $dispatcher->addListener(ElasticsearchEntityAggregatorSearchEvent::class, static function (ElasticsearchEntityAggregatorSearchEvent $event) use (&$searchEventDispatched): void {
            $searchEventDispatched = true;
        });

        $dispatcher->addListener(ElasticsearchEntityAggregatorSearchedEvent::class, static function (ElasticsearchEntityAggregatorSearchedEvent $event) use (&$searchedEventDispatched): void {
            $searchedEventDispatched = true;
        });

        $aggregator = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            $dispatcher,
            '10s',
            'dfs_query_then_fetch',
            static::createStub(CriteriaParser::class)
        );

        $aggregator->aggregate(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertTrue($searchEventDispatched);
        static::assertTrue($searchedEventDispatched);
    }

    public function testCheapestPriceRangeIsReadFromTwoSearchesNextToTheOtherAggregations(): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(
            new FilterAggregation(
                'price-filter',
                new StatsAggregation('price', 'product.cheapestPrice', sum: false, avg: false),
                [new EqualsFilter('product.active', true), new RangeFilter('product.stock', [RangeFilter::GTE => 1])]
            ),
            new TermsAggregation('manufacturers', 'product.manufacturerId'),
        );
        $context = new Context(new SystemSource(), ['vip'], 'foo', currencyFactor: 1.137);
        $context->getRounding()->setInterval(0.05);
        $default = 'cheapest_price_ruledefault_currency' . Defaults::CURRENCY . '_gross';

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ElasticsearchEntityAggregatorSearchEvent::class, static function (ElasticsearchEntityAggregatorSearchEvent $event): void {
            $event->getSearch()->addQuery(new TermQuery('categoryTree', 'navigation'), BoolQuery::FILTER);
        });

        $request = [];
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('search');
        $client->expects($this->once())->method('msearch')->willReturnCallback(static function (array $params) use (&$request, $default): array {
            $request = $params['body'];

            return ['responses' => [
                ['hits' => ['hits' => [['_id' => 'cheap', '_score' => 79.59, 'fields' => [$default => [70.0]]]]]],
                ['hits' => ['hits' => [['_id' => 'expensive', '_score' => 250.0, 'fields' => ['cheapest_price_rulevip_currencyfoo_gross' => [250.0], $default => [10.0]]]]]],
                ['aggregations' => ['manufacturers' => ['buckets' => [['key' => 'm1', 'doc_count' => 2]]]]],
            ]];
        });

        $response = null;
        $hydrator = $this->createMock(AbstractElasticsearchAggregationHydrator::class);
        $hydrator->expects($this->once())->method('hydrate')->willReturnCallback(static function (EntityDefinition $definition, Criteria $criteria, Context $context, array $result) use (&$response): AggregationResultCollection {
            $response = $result;

            return new AggregationResultCollection();
        });

        $this->createPriceAggregator($client, $hydrator, $dispatcher)->aggregate($this->getProductDefinition(), $criteria, $context);

        static::assertCount(6, $request);

        $header = ['index' => 'sw_product', 'search_type' => 'dfs_query_then_fetch'];
        static::assertSame($header + ['request_cache' => true], $request[0]);
        static::assertSame($header + ['request_cache' => true], $request[2]);
        static::assertSame($header, $request[4]);

        foreach ([0 => 'asc', 1 => 'desc'] as $index => $order) {
            $search = $request[2 * $index + 1];
            $score = $search['query']['function_score'];
            unset($search['query']);

            static::assertSame([
                'sort' => [['_score' => ['order' => $order]]],
                'size' => 1,
                '_source' => false,
                'docvalue_fields' => [
                    'cheapest_price_rulevip_currencyfoo_gross',
                    'cheapest_price_rulevip_currency' . Defaults::CURRENCY . '_gross',
                    'cheapest_price_ruledefault_currencyfoo_gross',
                    $default,
                ],
                'track_total_hits' => false,
                'timeout' => '10s',
            ], $search);
            static::assertCount(5, $score['functions']);
            static::assertSame([
                'bool' => [
                    'must' => [['bool' => ['filter' => [['term' => ['categoryTree' => 'navigation']]]]]],
                    'filter' => [['term' => ['active' => true]], ['range' => ['stock' => ['gte' => 1]]]],
                ],
            ], $score['query']);
        }

        static::assertSame(['bool' => ['filter' => [['term' => ['categoryTree' => 'navigation']]]]], $request[5]['query']);
        static::assertSame(['manufacturers'], array_keys($request[5]['aggregations']));
        static::assertSame(0, $request[5]['size']);

        static::assertSame([
            'aggregations' => [
                'manufacturers' => ['buckets' => [['key' => 'm1', 'doc_count' => 2]]],
                'price-filter' => ['price-filter' => ['price' => ['avg' => null, 'sum' => null, 'min' => 79.6, 'max' => 250.0]]],
            ],
        ], $response);
    }

    public function testCheapestPriceRangeAloneNeedsNoAggregationSearch(): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(new StatsAggregation('price', 'cheapestPrice', sum: false, avg: false));

        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('search');
        $client->expects($this->once())->method('msearch')->with(static::callback(static function (array $params): bool {
            return \count($params['body']) === 4
                && json_encode($params['body'][1]['query']['function_score']['query']) === '{"bool":{}}'
                && $params['body'][3]['sort'] === [['_score' => ['order' => 'desc']]];
        }))->willReturn(['responses' => [['hits' => ['hits' => []]], ['hits' => ['hits' => []]]]]);

        $hydrator = $this->createMock(AbstractElasticsearchAggregationHydrator::class);
        $hydrator->expects($this->once())->method('hydrate')->with(
            static::anything(),
            static::anything(),
            static::anything(),
            ['aggregations' => ['price' => ['avg' => null, 'sum' => null, 'min' => null, 'max' => null]]]
        );

        $this->createPriceAggregator($client, $hydrator)->aggregate($this->getProductDefinition(), $criteria, Context::createDefaultContext());
    }

    #[DataProvider('cheapestPriceScriptStatsProvider')]
    public function testCheapestPriceStatsKeepTheScript(Aggregation $aggregation, Context $context, ?float $minScore = null): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation($aggregation);

        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('msearch');
        $client->expects($this->once())->method('search')->with(static::callback(static function (array $params) use ($aggregation): bool {
            return isset($params['body']['aggregations'][$aggregation->getName()]) && !isset($params['body']['query']['function_score']);
        }))->willReturn([]);

        $this->createPriceAggregator($client, minScore: $minScore)->aggregate($this->getProductDefinition(), $criteria, $context);
    }

    /**
     * @return iterable<string, array{0: Aggregation, 1: Context, 2?: float}>
     */
    public static function cheapestPriceScriptStatsProvider(): iterable
    {
        $range = new StatsAggregation('price', 'cheapestPrice', sum: false, avg: false);

        yield 'average' => [new StatsAggregation('price', 'cheapestPrice', sum: false), Context::createDefaultContext()];

        yield 'sum' => [new StatsAggregation('price', 'cheapestPrice', avg: false), Context::createDefaultContext()];

        yield 'range per bucket' => [new TermsAggregation('manufacturers', 'manufacturerId', aggregation: $range), Context::createDefaultContext()];

        yield 'percentage' => [new StatsAggregation('price', 'cheapestPrice.percentage', sum: false, avg: false), Context::createDefaultContext()];

        yield 'minimum score' => [$range, Context::createDefaultContext(), 0.5];

        $context = Context::createDefaultContext();
        $context->setRuleIds(array_map(static fn (int $rule): string => 'rule' . $rule, range(1, 100)));

        yield 'more than hundred price fields' => [$range, $context];
    }

    /**
     * @param array<string, mixed> $rejected
     */
    #[DataProvider('rejectedCheapestPriceSearchProvider')]
    public function testCheapestPriceRangeUsesTheScriptAfterARejectedSearch(array $rejected): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(
            new StatsAggregation('price', 'cheapestPrice', sum: false, avg: false),
            new TermsAggregation('manufacturers', 'manufacturerId'),
        );

        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('msearch')->willReturn(['responses' => [
            $rejected,
            ['hits' => ['hits' => []]],
            ['aggregations' => ['manufacturers' => ['buckets' => []]]],
        ]]);
        $client->expects($this->once())->method('search')->with(static::callback(static function (array $params): bool {
            return isset($params['body']['aggregations']['price']['stats']['script'], $params['body']['aggregations']['manufacturers'])
                && !isset($params['body']['query']);
        }))->willReturn(['aggregations' => ['price' => ['min' => -5.0, 'max' => 10.0, 'avg' => 2.5, 'sum' => 5.0]]]);

        $hydrator = $this->createMock(AbstractElasticsearchAggregationHydrator::class);
        $hydrator->expects($this->once())->method('hydrate')->with(
            static::anything(),
            static::anything(),
            static::anything(),
            ['aggregations' => ['price' => ['min' => -5.0, 'max' => 10.0, 'avg' => 2.5, 'sum' => 5.0]]]
        );

        $this->createPriceAggregator($client, $hydrator)->aggregate($this->getProductDefinition(), $criteria, Context::createDefaultContext());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function rejectedCheapestPriceSearchProvider(): iterable
    {
        yield 'every shard fails' => [['error' => ['type' => 'search_phase_execution_exception'], 'status' => 400]];

        yield 'one shard rejects the score' => [[
            '_shards' => ['total' => 3, 'successful' => 2, 'failed' => 1, 'failures' => [['shard' => 2, 'reason' => ['type' => 'illegal_argument_exception']]]],
            'hits' => ['hits' => [['_id' => 'b', 'fields' => []]]],
        ]];
    }

    #[DataProvider('rejectedMultiSearchProvider')]
    public function testCheapestPriceRangeUsesTheScriptWhenTheMultiSearchIsRejected(\Throwable $rejected): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(new StatsAggregation('price', 'cheapestPrice', sum: false, avg: false));

        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('msearch')->willThrowException($rejected);
        $client->expects($this->once())->method('search')->with(static::callback(static function (array $params): bool {
            return isset($params['body']['aggregations']['price']['stats']['script']);
        }))->willReturn(['aggregations' => ['price' => ['min' => 1.0, 'max' => 2.0, 'avg' => 1.5, 'sum' => 3.0]]]);

        $hydrator = $this->createMock(AbstractElasticsearchAggregationHydrator::class);
        $hydrator->expects($this->once())->method('hydrate')->with(
            static::anything(),
            static::anything(),
            static::anything(),
            ['aggregations' => ['price' => ['min' => 1.0, 'max' => 2.0, 'avg' => 1.5, 'sum' => 3.0]]]
        );

        $this->createPriceAggregator($client, $hydrator)->aggregate($this->getProductDefinition(), $criteria, Context::createDefaultContext());
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function rejectedMultiSearchProvider(): iterable
    {
        yield 'user without the permission for multi search' => [new ForbiddenHttpException('no permissions for [indices:data/read/msearch]')];

        yield 'multi search request not accepted' => [new BadRequestHttpException('key [request_cache] is not supported in the metadata section')];
    }

    public function testCheapestPriceRangeKeepsTheResultWhenAShardFailsForAnotherReason(): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(new StatsAggregation('price', 'cheapestPrice', sum: false, avg: false));
        $field = 'cheapest_price_ruledefault_currency' . Defaults::CURRENCY . '_gross';

        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('search');
        $client->expects($this->once())->method('msearch')->willReturn(['responses' => [
            [
                '_shards' => ['total' => 3, 'successful' => 2, 'failed' => 1, 'failures' => [['shard' => 2, 'reason' => ['type' => 'no_shard_available_action_exception']]]],
                'hits' => ['hits' => [['_id' => 'a', 'fields' => [$field => [10.0]]]]],
            ],
            ['hits' => ['hits' => [['_id' => 'b', 'fields' => [$field => [20.0]]]]]],
        ]]);

        $hydrator = $this->createMock(AbstractElasticsearchAggregationHydrator::class);
        $hydrator->expects($this->once())->method('hydrate')->with(
            static::anything(),
            static::anything(),
            static::anything(),
            ['aggregations' => ['price' => ['avg' => null, 'sum' => null, 'min' => 10.0, 'max' => 20.0]]]
        );

        $this->createPriceAggregator($client, $hydrator)->aggregate($this->getProductDefinition(), $criteria, Context::createDefaultContext());
    }

    public function testCheapestPriceRangeNamedLikeAStatsValueIsHydrated(): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(new FilterAggregation(
            'price-filter',
            new StatsAggregation('max', 'cheapestPrice', sum: false, avg: false),
            [new EqualsFilter('product.active', true)]
        ));
        $field = 'cheapest_price_ruledefault_currency' . Defaults::CURRENCY . '_gross';

        $client = static::createStub(Client::class);
        $client->method('msearch')->willReturn(['responses' => [
            ['hits' => ['hits' => [['_id' => 'a', 'fields' => [$field => [10.0]]]]]],
            ['hits' => ['hits' => [['_id' => 'b', 'fields' => [$field => [20.0]]]]]],
        ]]);

        $registry = new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $result = $this->createPriceAggregator($client, new ElasticsearchEntityAggregatorHydrator($registry))
            ->aggregate($registry->getByEntityName(ProductDefinition::ENTITY_NAME), $criteria, Context::createDefaultContext());

        $range = $result->get('max');
        static::assertInstanceOf(StatsResult::class, $range);
        static::assertSame(10.0, $range->getMin());
        static::assertSame(20.0, $range->getMax());
    }

    public function testCheapestPriceRangeKeepsTheScriptWhenAListenerChangedItsAggregation(): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(new FilterAggregation(
            'price-filter',
            new StatsAggregation('price', 'cheapestPrice', sum: false, avg: false),
            [new EqualsFilter('product.active', true)]
        ));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ElasticsearchEntityAggregatorSearchEvent::class, static function (ElasticsearchEntityAggregatorSearchEvent $event): void {
            $aggregation = $event->getSearch()->getAggregations()['price-filter'];
            static::assertInstanceOf(DslFilterAggregation::class, $aggregation);
            $aggregation->setFilter(new TermQuery('active', false));
        });

        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('msearch');
        $client->expects($this->once())->method('search')->with(static::callback(static function (array $params): bool {
            return $params['body']['aggregations']['price-filter']['filter'] === ['term' => ['active' => false]];
        }))->willReturn([]);

        $this->createPriceAggregator($client, dispatcher: $dispatcher)->aggregate($this->getProductDefinition(), $criteria, Context::createDefaultContext());
    }

    private function createPriceAggregator(
        Client $client,
        ?AbstractElasticsearchAggregationHydrator $hydrator = null,
        ?EventDispatcher $dispatcher = null,
        ?float $minScore = null,
    ): ElasticsearchEntityAggregator {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper->method('allowSearch')->willReturn(true);
        $helper->method('getIndexName')->willReturn('sw_product');
        $helper->method('addAggregations')->willReturnCallback(static function (EntityDefinition $definition, Criteria $criteria, Search $search, Context $context) use ($parser): void {
            foreach ($criteria->getAggregations() as $aggregation) {
                $parsed = $parser->parseAggregation($aggregation, $definition, $context);
                static::assertNotNull($parsed);
                $search->addAggregation($parsed);
            }
        });
        $helper->method('addTerm')->willReturnCallback(static function (Criteria $criteria, Search $search) use ($minScore): void {
            if ($minScore !== null) {
                $search->setMinScore($minScore);
            }
        });

        return new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            $hydrator ?? static::createStub(AbstractElasticsearchAggregationHydrator::class),
            $dispatcher ?? new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch',
            $parser
        );
    }

    private function getProductDefinition(): EntityDefinition
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        return $registry->getByEntityName(ProductDefinition::ENTITY_NAME);
    }
}
