<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearch\Client;
use OpenSearch\Exception\BadRequestHttpException;
use OpenSearch\Exception\InternalServerErrorHttpException;
use OpenSearch\Exception\RuntimeException;
use OpenSearchDSL\Query\Compound\BoolQuery;
use OpenSearchDSL\Query\TermLevel\TermQuery;
use OpenSearchDSL\Search;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearcherInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Shopware\Elasticsearch\ElasticsearchException;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\AbstractElasticsearchSearchHydrator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntitySearcher;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntitySearcherSearchedEvent;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntitySearcherSearchEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchEntitySearcher::class)]
class ElasticsearchEntitySearcherTest extends TestCase
{
    public function testEmptyQueryExceptionIsCatched(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);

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

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            static::createStub(CriteriaParser::class),
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $result = $searcher->search(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertSame(0, $result->getTotal());
    }

    public function testWithCriteriaLimitOfZero(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(0);

        $client = $this->createMock(Client::class);
        // client should not be used if limit is 0
        $client->expects($this->never())
            ->method('search');

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            static::createStub(CriteriaParser::class),
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '5s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $result = $searcher->search(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertSame(0, $result->getTotal());
    }

    public function testSearchWithCount(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);

        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('search')->with([
                'index' => '',
                'body' => [
                    'timeout' => '10s',
                    'from' => 0,
                    'size' => 10,
                    'track_total_hits' => true,
                ],
                'search_type' => 'dfs_query_then_fetch',
            ])->willReturn([]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            static::createStub(CriteriaParser::class),
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);

        $searcher->search(
            new ProductDefinition(),
            $criteria,
            $context
        );
    }

    public function testSearchWithNoCount(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);

        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('search')->with([
                'index' => '',
                'body' => [
                    'timeout' => '10s',
                    'from' => 0,
                    'size' => 10,
                    'track_total_hits' => false,
                ],
                'search_type' => 'dfs_query_then_fetch',
            ])->willReturn([]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            static::createStub(CriteriaParser::class),
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $searcher->search(
            new ProductDefinition(),
            $criteria,
            $context
        );
    }

    public function testSearchWithExplainMode(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);

        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('search')->with([
                'index' => '',
                'include_named_queries_score' => true,
                'track_scores' => true,
                'body' => [
                    'timeout' => '10s',
                    'from' => 0,
                    'size' => 10,
                    'explain' => true,
                    'track_total_hits' => false,
                ],
                'search_type' => 'dfs_query_then_fetch',
            ])->willReturn([]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            static::createStub(CriteriaParser::class),
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();
        $context->addState(Context::ELASTICSEARCH_EXPLAIN_MODE);

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $searcher->search(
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

        $context = Context::createDefaultContext();

        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('search')->with([
                'index' => '',
                'body' => [
                    'timeout' => '10s',
                    'from' => 0,
                    'size' => 10,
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

        $dispatcher->addListener(ElasticsearchEntitySearcherSearchEvent::class, static function (ElasticsearchEntitySearcherSearchEvent $event) use (&$searchEventDispatched): void {
            $searchEventDispatched = true;
        });

        $dispatcher->addListener(ElasticsearchEntitySearcherSearchedEvent::class, static function (ElasticsearchEntitySearcherSearchedEvent $event) use (&$searchedEventDispatched): void {
            $searchedEventDispatched = true;
        });

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            static::createStub(CriteriaParser::class),
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            $dispatcher,
            '10s',
            'dfs_query_then_fetch'
        );

        $searcher->search(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertTrue($searchEventDispatched);
        static::assertTrue($searchedEventDispatched);
    }

    public function testExceptionsGetLogged(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(1);

        $client = $this->createMock(Client::class);
        // client should not be used if limit is 0
        $client->expects($this->once())
            ->method('search')
            ->willThrowException(new RuntimeException());

        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->expects($this->once())->method('logAndThrowException');
        $helper->method('allowSearch')->willReturn(true);

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([])),
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '5s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $result = $searcher->search(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertSame(0, $result->getTotal());
    }

    public function testCheapestPriceSortingScoresByThePriceFields(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->addSorting(new FieldSorting('productNumber'), new FieldSorting('cheapestPrice', FieldSorting::DESCENDING));
        $context = Context::createDefaultContext();
        $context->setRuleIds(['vip']);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ElasticsearchEntitySearcherSearchEvent::class, static function (ElasticsearchEntitySearcherSearchEvent $event): void {
            $event->getSearch()->addQuery(new TermQuery('active', true), BoolQuery::FILTER);
            $event->getSearch()->addQuery(new TermQuery('boosted', true), BoolQuery::SHOULD);
        });

        $requests = [];
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('search')->willReturnCallback(static function (array $params) use (&$requests): array {
            $requests[] = $params;

            return ['hits' => ['hits' => [['_id' => 'a', '_score' => 20.0], ['_id' => 'b', '_score' => 10.0]]]];
        });

        $response = null;
        $hydrator = $this->createMock(AbstractElasticsearchSearchHydrator::class);
        $hydrator->expects($this->once())->method('hydrate')->willReturnCallback(static function (EntityDefinition $definition, Criteria $criteria, Context $context, array $result) use (&$response): IdSearchResult {
            $response = $result;

            return new IdSearchResult(0, [], $criteria, $context);
        });

        $this->createPriceSearcher($client, $hydrator, $dispatcher)->search($this->getProductDefinition(), $criteria, $context);

        static::assertCount(1, $requests);
        static::assertSame(['index', 'search_type', 'body'], array_keys($requests[0]));
        static::assertSame([
            ['productNumber' => ['order' => FieldSorting::ASCENDING]],
            ['_score' => ['order' => FieldSorting::DESCENDING]],
        ], $requests[0]['body']['sort']);

        $score = $requests[0]['body']['query']['function_score'];
        static::assertSame([
            'bool' => [
                'filter' => [['term' => ['active' => true]]],
                'should' => [['term' => ['boosted' => true]]],
            ],
        ], $score['query']);
        static::assertSame([
            'cheapest_price_rulevip_currency' . Defaults::CURRENCY . '_gross',
            'cheapest_price_ruledefault_currency' . Defaults::CURRENCY . '_gross',
            null,
        ], array_map(static fn (array $function): ?string => $function['field_value_factor']['field'] ?? null, $score['functions']));

        static::assertSame(['hits' => ['hits' => [['_id' => 'a', '_score' => null], ['_id' => 'b', '_score' => null]]]], $response);
    }

    public function testCheapestPriceSortingWithoutQueryScoresEveryDocument(): void
    {
        $criteria = new Criteria();
        $criteria->addSorting(new FieldSorting('cheapestPrice'));

        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('search')->with(static::callback(static function (array $params): bool {
            return json_encode($params['body']['query']['function_score']['query']) === '{"match_all":{}}'
                && $params['body']['sort'] === [['_score' => ['order' => FieldSorting::ASCENDING]]];
        }))->willReturn([]);

        $this->createPriceSearcher($client)->search($this->getProductDefinition(), $criteria, Context::createDefaultContext());
    }

    /**
     * @param list<FieldSorting> $sortings
     * @param list<string> $groupFields
     */
    #[DataProvider('cheapestPriceScriptSortingProvider')]
    public function testCheapestPriceSortingKeepsTheScript(array $sortings, Context $context, array $groupFields = [], ?float $minScore = null): void
    {
        $criteria = new Criteria();
        $criteria->addSorting(...$sortings);
        foreach ($groupFields as $field) {
            $criteria->addGroupField(new FieldGrouping($field));
        }

        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('search')->with(static::callback(static function (array $params): bool {
            return !isset($params['body']['query']['function_score'])
                && array_column($params['body']['sort'], '_script') !== [];
        }))->willReturn([]);

        $this->createPriceSearcher($client, minScore: $minScore)->search($this->getProductDefinition(), $criteria, $context);
    }

    /**
     * @return iterable<string, array{0: list<FieldSorting>, 1: Context, 2?: list<string>, 3?: float}>
     */
    public static function cheapestPriceScriptSortingProvider(): iterable
    {
        $price = new FieldSorting('cheapestPrice');

        yield 'minimum score' => [[$price], Context::createDefaultContext(), [], 0.5];

        $context = Context::createDefaultContext();
        $context->addState(Context::ELASTICSEARCH_EXPLAIN_MODE);

        yield 'explain mode' => [[$price], $context];

        yield 'score sorting' => [[$price, new FieldSorting('_score', FieldSorting::DESCENDING)], Context::createDefaultContext()];

        yield 'two price sortings' => [[$price, new FieldSorting('product.cheapestPrice', FieldSorting::DESCENDING)], Context::createDefaultContext()];

        yield 'inner hits of a second group field' => [[$price], Context::createDefaultContext(), ['displayGroup', 'manufacturerId']];

        $context = Context::createDefaultContext();
        $context->setRuleIds(array_map(static fn (int $rule): string => 'rule' . $rule, range(1, 100)));

        yield 'more than hundred price fields' => [[$price], $context];
    }

    /**
     * @param \Throwable|array<string, mixed> $rejected
     */
    #[DataProvider('rejectedCheapestPriceScoreSearchProvider')]
    public function testCheapestPriceSortingUsesTheScriptAfterARejectedSearch(\Throwable|array $rejected): void
    {
        $criteria = new Criteria();
        $criteria->addSorting(new FieldSorting('cheapestPrice'));

        $requests = [];
        $client = $this->createMock(Client::class);
        $client->expects($this->exactly(2))->method('search')->willReturnCallback(static function (array $params) use (&$requests, $rejected): array {
            $requests[] = $params;

            if (\count($requests) > 1) {
                return ['hits' => ['hits' => [['_id' => 'a', '_score' => 1.5]]]];
            }

            if ($rejected instanceof \Throwable) {
                throw $rejected;
            }

            return $rejected;
        });

        $hydrator = $this->createMock(AbstractElasticsearchSearchHydrator::class);
        $hydrator->expects($this->once())->method('hydrate')->with(
            static::anything(),
            static::anything(),
            static::anything(),
            ['hits' => ['hits' => [['_id' => 'a', '_score' => 1.5]]]]
        );

        $this->createPriceSearcher($client, $hydrator)->search($this->getProductDefinition(), $criteria, Context::createDefaultContext());

        static::assertArrayHasKey('function_score', $requests[0]['body']['query']);
        static::assertArrayNotHasKey('query', $requests[1]['body']);
        static::assertSame(['_script'], array_keys($requests[1]['body']['sort'][0]));
    }

    /**
     * @return iterable<string, array{\Throwable|array<string, mixed>}>
     */
    public static function rejectedCheapestPriceScoreSearchProvider(): iterable
    {
        yield 'every shard fails' => [new BadRequestHttpException('field value function must not produce negative scores')];

        yield 'one shard rejects the score' => [[
            '_shards' => ['total' => 3, 'successful' => 2, 'failed' => 1, 'failures' => [['shard' => 2, 'reason' => ['type' => 'illegal_argument_exception']]]],
            'hits' => ['hits' => [['_id' => 'b', '_score' => 2.0]]],
        ]];
    }

    public function testCheapestPriceSortingKeepsTheResultWhenAShardFailsForAnotherReason(): void
    {
        $criteria = new Criteria();
        $criteria->addSorting(new FieldSorting('cheapestPrice'));
        $shards = ['total' => 3, 'successful' => 2, 'failed' => 1, 'failures' => [['shard' => 2, 'reason' => ['type' => 'no_shard_available_action_exception']]]];

        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('search')->willReturn([
            '_shards' => $shards,
            'hits' => ['hits' => [['_id' => 'b', '_score' => 2.0]]],
        ]);

        $hydrator = $this->createMock(AbstractElasticsearchSearchHydrator::class);
        $hydrator->expects($this->once())->method('hydrate')->with(
            static::anything(),
            static::anything(),
            static::anything(),
            ['_shards' => $shards, 'hits' => ['hits' => [['_id' => 'b', '_score' => null]]]]
        );

        $this->createPriceSearcher($client, $hydrator)->search($this->getProductDefinition(), $criteria, Context::createDefaultContext());
    }

    public function testCheapestPriceSortingDoesNotRepeatOtherFailures(): void
    {
        $criteria = new Criteria();
        $criteria->addSorting(new FieldSorting('cheapestPrice'));

        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('search')->willThrowException(new InternalServerErrorHttpException());

        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->expects($this->once())->method('logAndThrowException');
        $this->configurePriceHelper($helper);

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([])),
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );

        $searcher->search($this->getProductDefinition(), $criteria, Context::createDefaultContext());
    }

    /**
     * @param list<string> $fields
     */
    #[DataProvider('groupingFieldsProvider')]
    public function testGroupingFieldsArePassedAsScriptParameters(array $fields, ?int $precisionThreshold): void
    {
        $criteria = new Criteria();
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
        foreach ($fields as $field) {
            $criteria->addGroupField(new FieldGrouping($field));
        }

        $request = null;
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('search')->willReturnCallback(static function (array $params) use (&$request): array {
            $request = $params;

            return [];
        });

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper->method('allowSearch')->willReturn(true);

        $criteriaParser = static::createStub(CriteriaParser::class);
        $criteriaParser->method('buildAccessor')->willReturnArgument(1);

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            $criteriaParser,
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch',
            $precisionThreshold
        );

        $searcher->search(new ProductDefinition(), $criteria, Context::createDefaultContext());

        static::assertNotNull($request);
        $cardinality = $request['body']['aggregations']['total-count']['cardinality'];
        static::assertIsArray($cardinality['script']);
        static::assertSame($fields, $cardinality['script']['params']['fields']);
        static::assertStringContainsString('for (def field : params.fields)', $cardinality['script']['source']);
        static::assertStringContainsString('doc[field]', $cardinality['script']['source']);
        foreach ($fields as $field) {
            static::assertStringNotContainsString($field, $cardinality['script']['source']);
        }
        if ($precisionThreshold === null) {
            static::assertArrayNotHasKey('precision_threshold', $cardinality);
        } else {
            static::assertSame($precisionThreshold, $cardinality['precision_threshold']);
        }
    }

    /**
     * @return \Generator<string, array{list<string>, int|null}>
     */
    public static function groupingFieldsProvider(): \Generator
    {
        yield 'multiple grouping fields' => [['manufacturerId', 'displayGroup'], null];
        yield 'configured precision with three grouping fields' => [['manufacturerId', 'displayGroup', 'active'], 40000];
        yield 'quotes and backslashes in field names remain data' => [['customFields.brand\'name', 'customFields.brand\\name'], null];
    }

    public function testSearchWithGroupingDoesNotSendPrecisionThresholdByDefault(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->addGroupField(new FieldGrouping('id'));
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);

        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('search')
            ->with(static::callback(static function (array $params): bool {
                $cardinality = $params['body']['aggregations']['total-count']['cardinality'] ?? null;

                return \is_array($cardinality)
                    && ($cardinality['field'] ?? null) === 'id'
                    && !\array_key_exists('precision_threshold', $cardinality);
            }))
            ->willReturn([]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper->method('allowSearch')->willReturn(true);
        $helper->method('getIndexName')->willReturn('');

        $criteriaParser = static::createStub(CriteriaParser::class);
        $criteriaParser->method('buildAccessor')->willReturn('id');

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            $criteriaParser,
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch',
            null
        );

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $searcher->search(new ProductDefinition(), $criteria, Context::createDefaultContext());
    }

    public function testSearchWithGroupingSendsConfiguredPrecisionThreshold(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->addGroupField(new FieldGrouping('id'));
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);

        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('search')
            ->with(static::callback(static function (array $params): bool {
                $cardinality = $params['body']['aggregations']['total-count']['cardinality'] ?? null;

                return \is_array($cardinality)
                    && ($cardinality['field'] ?? null) === 'id'
                    && ($cardinality['precision_threshold'] ?? null) === 40000;
            }))
            ->willReturn([]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper->method('allowSearch')->willReturn(true);
        $helper->method('getIndexName')->willReturn('');

        $criteriaParser = static::createStub(CriteriaParser::class);
        $criteriaParser->method('buildAccessor')->willReturn('id');

        $searcher = new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            $criteriaParser,
            static::createStub(AbstractElasticsearchSearchHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch',
            40000
        );

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $searcher->search(new ProductDefinition(), $criteria, Context::createDefaultContext());
    }

    private function createPriceSearcher(
        Client $client,
        ?AbstractElasticsearchSearchHydrator $hydrator = null,
        ?EventDispatcher $dispatcher = null,
        ?float $minScore = null,
    ): ElasticsearchEntitySearcher {
        $helper = static::createStub(ElasticsearchHelper::class);
        $this->configurePriceHelper($helper, $minScore);

        return new ElasticsearchEntitySearcher(
            $client,
            static::createStub(EntitySearcherInterface::class),
            $helper,
            new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([])),
            $hydrator ?? static::createStub(AbstractElasticsearchSearchHydrator::class),
            $dispatcher ?? new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );
    }

    private function configurePriceHelper(ElasticsearchHelper&Stub $helper, ?float $minScore = null): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));

        $helper->method('allowSearch')->willReturn(true);
        $helper->method('addSortings')->willReturnCallback(static function (EntityDefinition $definition, Criteria $criteria, Search $search, Context $context) use ($parser): void {
            foreach ($criteria->getSorting() as $sorting) {
                $search->addSort($parser->parseSorting($sorting, $definition, $context));
            }
        });
        $helper->method('addTerm')->willReturnCallback(static function (Criteria $criteria, Search $search) use ($minScore): void {
            if ($minScore !== null) {
                $search->setMinScore($minScore);
            }
        });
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
