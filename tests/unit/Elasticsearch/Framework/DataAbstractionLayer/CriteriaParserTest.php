<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearchDSL\Aggregation\Bucketing\CompositeAggregation;
use OpenSearchDSL\Aggregation\Metric\CardinalityAggregation;
use OpenSearchDSL\Query\Compound\BoolQuery;
use OpenSearchDSL\Query\Specialized\ScriptQuery;
use OpenSearchDSL\Query\TermLevel\TermQuery;
use OpenSearchDSL\Sort\FieldSort;
use OpenSearchDSL\Sort\NestedSort;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturerTranslation\ProductManufacturerTranslationDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SuffixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\System\Unit\Aggregate\UnitTranslation\UnitTranslationDefinition;
use Shopware\Core\System\Unit\UnitDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Shopware\Elasticsearch\ElasticsearchException;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;
use Shopware\Elasticsearch\Product\ElasticsearchOptimizeSwitch;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CriteriaParser::class)]
class CriteriaParserTest extends TestCase
{
    private const SECOND_LANGUAGE = 'd5da80fc94874ea988eac8abdea44e0a';

    public function testAggregationWithSorting(): void
    {
        $aggs = new TermsAggregation('foo', 'test', null, new FieldSorting('abc', FieldSorting::ASCENDING), new TermsAggregation('foo', 'foo2'));

        $definition = $this->getDefinition();

        $esAgg = (new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        ))->parseAggregation($aggs, $definition, Context::createDefaultContext());

        static::assertInstanceOf(CompositeAggregation::class, $esAgg);
        static::assertSame([
            'composite' => [
                'sources' => [
                    [
                        'foo.sorting' => [
                            'terms' => [
                                'field' => 'abc',
                                'order' => 'ASC',
                            ],
                        ],
                    ],
                    [
                        'foo.key' => [
                            'terms' => [
                                'field' => 'test',
                            ],
                        ],
                    ],
                ],
                'size' => 10000,
            ],
            'aggregations' => [
                'foo' => [
                    'terms' => [
                        'field' => 'foo2',
                        'size' => 10000,
                    ],
                ],
            ],
        ], $esAgg->toArray());
    }

    public function testParseAggregationWithTranslatedField(): void
    {
        $aggs = new TermsAggregation('byName', 'name');

        $definition = $this->getDefinition();

        $parser = new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        );

        $esAgg = $parser->parseAggregation($aggs, $definition, Context::createDefaultContext());

        static::assertInstanceOf(\OpenSearchDSL\Aggregation\Bucketing\TermsAggregation::class, $esAgg);
        static::assertSame([
            'terms' => [
                'field' => 'name.' . Defaults::LANGUAGE_SYSTEM,
                'size' => 10000,
            ],
        ], $esAgg->toArray());
    }

    public function testParseCountAggregationCountsDistinctValues(): void
    {
        $parser = new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        );

        $esAgg = $parser->parseAggregation(new CountAggregation('manufacturers', 'manufacturerId'), $this->getDefinition(), Context::createDefaultContext());

        static::assertInstanceOf(CardinalityAggregation::class, $esAgg);
        static::assertSame(['cardinality' => ['field' => 'manufacturerId']], $esAgg->toArray());
    }

    public function testParseCountAggregationUsesTheConfiguredPrecisionThreshold(): void
    {
        $parser = new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
            40000,
        );

        $esAgg = $parser->parseAggregation(new CountAggregation('manufacturers', 'manufacturerId'), $this->getDefinition(), Context::createDefaultContext());

        static::assertInstanceOf(CardinalityAggregation::class, $esAgg);
        static::assertSame(['cardinality' => ['field' => 'manufacturerId', 'precision_threshold' => 40000]], $esAgg->toArray());
    }

    /**
     * @param list<Filter> $filters
     * @param array<string, mixed> $expected
     */
    #[DataProvider('filterAggregationProvider')]
    public function testParseFilterAggregation(Aggregation $aggregation, array $filters, array $expected): void
    {
        $parser = new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        );

        $esAgg = $parser->parseAggregation(
            new FilterAggregation('filter', $aggregation, $filters),
            $this->getDefinition(),
            Context::createDefaultContext()
        );

        static::assertNotNull($esAgg);
        static::assertEquals($expected, $esAgg->toArray());
    }

    /**
     * @return iterable<string, array{Aggregation, list<Filter>, array<string, mixed>}>
     */
    public static function filterAggregationProvider(): iterable
    {
        yield 'nested filter first: inner aggregation runs on the root documents that match it' => [
            new MaxAggregation('max-stock', 'stock'),
            [new EqualsFilter('manufacturer.id', 'm1')],
            [
                'filter' => ['nested' => ['path' => 'manufacturer', 'query' => ['term' => ['manufacturer.id' => 'm1']]]],
                'aggregations' => [
                    'max-stock' => ['max' => ['field' => 'stock']],
                ],
            ],
        ];

        yield 'plain filter before a nested filter' => [
            new MaxAggregation('max-stock', 'stock'),
            [new EqualsFilter('productNumber', 'SW-1'), new EqualsFilter('manufacturer.id', 'm1')],
            [
                'filter' => [
                    'bool' => [
                        'must' => [
                            ['term' => ['productNumber' => 'SW-1']],
                            ['nested' => ['path' => 'manufacturer', 'query' => ['term' => ['manufacturer.id' => 'm1']]]],
                        ],
                    ],
                ],
                'aggregations' => [
                    'max-stock' => ['max' => ['field' => 'stock']],
                ],
            ],
        ];

        yield 'two nested filters on different associations' => [
            new MaxAggregation('max-stock', 'stock'),
            [new EqualsFilter('manufacturer.id', 'm1'), new EqualsFilter('unit.id', 'u1')],
            [
                'filter' => [
                    'bool' => [
                        'must' => [
                            ['nested' => ['path' => 'manufacturer', 'query' => ['term' => ['manufacturer.id' => 'm1']]]],
                            ['nested' => ['path' => 'unit', 'query' => ['term' => ['unit.id' => 'u1']]]],
                        ],
                    ],
                ],
                'aggregations' => [
                    'max-stock' => ['max' => ['field' => 'stock']],
                ],
            ],
        ];

        yield 'two filters on one association select the same nested document' => [
            new MaxAggregation('max-stock', 'stock'),
            [new EqualsFilter('manufacturer.id', 'm1'), new EqualsFilter('manufacturer.mediaId', 'media-1')],
            [
                'filter' => [
                    'nested' => [
                        'path' => 'manufacturer',
                        'query' => [
                            'bool' => [
                                'must' => [
                                    ['term' => ['manufacturer.id' => 'm1']],
                                    ['term' => ['manufacturer.mediaId' => 'media-1']],
                                ],
                            ],
                        ],
                    ],
                ],
                'aggregations' => [
                    'max-stock' => ['max' => ['field' => 'stock']],
                ],
            ],
        ];

        yield 'nested filter first with a date histogram' => [
            new DateHistogramAggregation('release', 'releaseDate', DateHistogramAggregation::PER_MONTH),
            [new EqualsFilter('manufacturer.id', 'm1')],
            [
                'filter' => ['nested' => ['path' => 'manufacturer', 'query' => ['term' => ['manufacturer.id' => 'm1']]]],
                'aggregations' => [
                    'release' => [
                        'composite' => [
                            'sources' => [
                                [
                                    'release.key' => [
                                        'date_histogram' => [
                                            'field' => 'releaseDate',
                                            'calendar_interval' => 'month',
                                            'format' => 'yyyy-MM-dd HH:mm:ss',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'filter on the association of the inner aggregation shares its nesting' => [
            new TermsAggregation('units', 'unit.id'),
            [new EqualsFilter('unit.id', 'u1')],
            [
                'nested' => ['path' => 'unit'],
                'aggregations' => [
                    'filter' => [
                        'filter' => ['term' => ['unit.id' => 'u1']],
                        'aggregations' => [
                            'units' => ['terms' => ['field' => 'unit.id', 'size' => 10000]],
                        ],
                    ],
                ],
            ],
        ];

        yield 'nested filter first and a filter on the association of the inner aggregation' => [
            new TermsAggregation('units', 'unit.id'),
            [new EqualsFilter('manufacturer.id', 'm1'), new EqualsFilter('unit.id', 'u1')],
            [
                'filter' => ['nested' => ['path' => 'manufacturer', 'query' => ['term' => ['manufacturer.id' => 'm1']]]],
                'aggregations' => [
                    'filter' => [
                        'nested' => ['path' => 'unit'],
                        'aggregations' => [
                            'filter' => [
                                'filter' => ['term' => ['unit.id' => 'u1']],
                                'aggregations' => [
                                    'units' => ['terms' => ['field' => 'unit.id', 'size' => 10000]],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<mixed> $expectedEsStats
     */
    #[DataProvider('parseStatsDataProvider')]
    public function testParseStatsAggregation(string $fieldName, array $expectedEsStats): void
    {
        $aggs = new StatsAggregation('fooStats', $fieldName);

        $definition = $this->getDefinition();

        $parser = new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        );

        $esAgg = $parser->parseAggregation($aggs, $definition, Context::createDefaultContext());

        static::assertInstanceOf(\OpenSearchDSL\Aggregation\Metric\StatsAggregation::class, $esAgg);
        static::assertSame($expectedEsStats, $esAgg->toArray());
    }

    /**
     * @param array<mixed> $expectedEsFilter
     */
    #[DataProvider('parseFilterDataProvider')]
    public function testParseFilter(Filter $filter, array $expectedEsFilter): void
    {
        $definition = $this->getDefinition();

        $parser = new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([
                ElasticsearchOptimizeSwitch::FLAG => true,
            ]),
        );

        $context = new Context(
            new SystemSource(),
            [],
            Defaults::CURRENCY,
            [self::SECOND_LANGUAGE, Defaults::LANGUAGE_SYSTEM]
        );

        $esFilter = $parser->parseFilter($filter, $definition, ProductDefinition::ENTITY_NAME, $context);
        static::assertSame($expectedEsFilter, $esFilter->toArray());
    }

    public function testParseUnsupportedFilter(): void
    {
        $definition = $this->getDefinition();

        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));

        $this->expectExceptionObject(ElasticsearchException::unsupportedFilter(CustomFilter::class));
        $parser->parseFilter(new CustomFilter(), $definition, ProductDefinition::ENTITY_NAME, Context::createDefaultContext());
    }

    #[DataProvider('accessorContextProvider')]
    public function testBuildAccessor(string $field, Context $context, string $expectedAccessor): void
    {
        $definition = $this->getDefinition();

        $accessor = (new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([])))->buildAccessor($definition, $field, $context);

        static::assertSame($expectedAccessor, $accessor);
    }

    /**
     * @param array<mixed> $expected
     */
    #[DataProvider('cheapestPriceFilterProvider')]
    public function testCheapestPriceFilter(Filter $filter, Context $context, array $expected): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));

        $query = $parser->parseFilter($filter, $this->getDefinition(), ProductDefinition::ENTITY_NAME, $context)->toArray();

        static::assertEquals($expected, $query);
    }

    /**
     * @return iterable<string, array{Filter, Context, array<mixed>}>
     */
    public static function cheapestPriceFilterProvider(): iterable
    {
        $price = 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross';
        $context = Context::createDefaultContext();

        yield 'one price field' => [
            new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 10, RangeFilter::LTE => 20]),
            $context,
            [
                'bool' => [
                    'should' => [
                        ['bool' => ['filter' => [['range' => [$price => ['gte' => 9.995, 'lt' => 20.005]]]]]],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
        ];

        yield 'products without a price count as 0' => [
            new RangeFilter('product.cheapestPrice', [RangeFilter::LTE => 20]),
            $context,
            [
                'bool' => [
                    'should' => [
                        ['bool' => ['filter' => [['range' => [$price => ['lt' => 20.005]]]]]],
                        ['bool' => ['must_not' => [['exists' => ['field' => $price]]]]],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
        ];

        $fields = [
            'cheapest_price_rulevip_currencyfoo_gross',
            'cheapest_price_rulevip_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
            'cheapest_price_ruledefault_currencyfoo_gross',
            'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
        ];
        $exists = array_map(static fn (string $field): array => ['exists' => ['field' => $field]], $fields);
        $range = static fn (string $field): array => ['range' => [$field => ['lt' => 20.005]]];

        yield 'first price field that exists, by rule then currency' => [
            new RangeFilter('product.cheapestPrice', [RangeFilter::LTE => 20]),
            new Context(new SystemSource(), ['vip'], 'foo', currencyFactor: 1.0),
            [
                'bool' => [
                    'should' => [
                        ['bool' => ['filter' => [$range($fields[0])]]],
                        ['bool' => ['filter' => [$range($fields[1])], 'must_not' => \array_slice($exists, 0, 1)]],
                        ['bool' => ['filter' => [$range($fields[2])], 'must_not' => \array_slice($exists, 0, 2)]],
                        ['bool' => ['filter' => [$range($fields[3])], 'must_not' => \array_slice($exists, 0, 3)]],
                        ['bool' => ['must_not' => $exists]],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
        ];

        $operators = [
            'gte' => [[RangeFilter::GTE => 10], ['gte' => 9.995], false],
            'gt' => [[RangeFilter::GT => 10], ['gte' => 10.005], false],
            'lte' => [[RangeFilter::LTE => 10], ['lt' => 10.005], true],
            'lt' => [[RangeFilter::LT => 10], ['lt' => 9.995], true],
            'gte and lt' => [[RangeFilter::GTE => 10, RangeFilter::LT => 20], ['gte' => 9.995, 'lt' => 19.995], false],
            'gt and lte' => [[RangeFilter::GT => 10, RangeFilter::LTE => 20], ['gte' => 10.005, 'lt' => 20.005], false],
            'gte 0' => [[RangeFilter::GTE => 0], ['gte' => -0.005], true],
            'gte below 0' => [[RangeFilter::GTE => -5], ['gte' => -5.005], true],
            'gt below 0' => [[RangeFilter::GT => -0.01], ['gte' => -0.005], true],
            'gt 0' => [[RangeFilter::GT => 0], ['gte' => 0.005], false],
            'lt 0' => [[RangeFilter::LT => 0], ['lt' => -0.005], false],
            'lte below 0' => [[RangeFilter::LTE => -1], ['lt' => -0.995], false],
            'gte with float noise below a cent' => [[RangeFilter::GTE => 79.6], ['gte' => 79.595], false],
            'lte with float noise above a cent' => [[RangeFilter::LTE => 0.1 + 0.2], ['lt' => 0.305], true],
            'gte rounds up to a cent' => [[RangeFilter::GTE => 10.001], ['gte' => 10.005], false],
            'gt rounds up to a cent' => [[RangeFilter::GT => 10.009], ['gte' => 10.005], false],
            'lte rounds down to a cent' => [[RangeFilter::LTE => 10.009], ['lt' => 10.005], true],
            'lt rounds down to a cent' => [[RangeFilter::LT => 10.001], ['lt' => 10.005], true],
            'gt with float noise above a cent' => [[RangeFilter::GT => 0.1 + 0.2], ['gte' => 0.305], false],
            'string values' => [[RangeFilter::GTE => '10', RangeFilter::LTE => '20.5'], ['gte' => 9.995, 'lt' => 20.505], false],
        ];

        foreach ($operators as $name => [$parameters, $bounds, $withoutPrice]) {
            yield 'range filter: ' . $name => [
                new RangeFilter('product.cheapestPrice', $parameters),
                $context,
                self::cheapestPriceQuery($bounds, $withoutPrice),
            ];
        }

        yield 'equals filter' => [new EqualsFilter('product.cheapestPrice', 9.52), $context, self::cheapestPriceQuery(['gte' => 9.515, 'lt' => 9.525])];
        yield 'equals filter: 0' => [new EqualsFilter('product.cheapestPrice', 0), $context, self::cheapestPriceQuery(['gte' => -0.005, 'lt' => 0.005], true)];
        yield 'equals filter with float noise' => [new EqualsFilter('cheapestPrice', 79.6), $context, self::cheapestPriceQuery(['gte' => 79.595, 'lt' => 79.605])];

        $nothing = ['bool' => ['must_not' => [['match_all' => new \stdClass()]]]];

        yield 'equals filter: null matches nothing' => [new EqualsFilter('product.cheapestPrice', null), $context, $nothing];
        yield 'equals filter: not a whole cent matches nothing' => [new EqualsFilter('product.cheapestPrice', 9.525), $context, $nothing];
        yield 'range filter: empty range matches nothing' => [new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 10.001, RangeFilter::LTE => 10.009]), $context, $nothing];
        yield 'range filter: without bounds matches everything' => [new RangeFilter('product.cheapestPrice', []), $context, ['match_all' => new \stdClass()]];

        $context = Context::createDefaultContext();
        $context->assign(['taxState' => CartPrice::TAX_STATE_NET]);
        $context->getRounding()->setInterval(0.05);
        $context->getRounding()->setRoundForNet(false);

        yield 'net prices without cash rounding' => [
            new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 10]),
            $context,
            self::cheapestPriceQuery(['gte' => 9.995], false, 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_net'),
        ];
    }

    #[DataProvider('cheapestPriceScriptContextProvider')]
    public function testCheapestPriceFilterKeepsTheScriptWhenPricesNeedConversionOrRounding(Context $context): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));

        foreach ([new RangeFilter('cheapestPrice', [RangeFilter::GTE => 10]), new EqualsFilter('cheapestPrice', 10)] as $filter) {
            $query = $parser->parseFilter($filter, $this->getDefinition(), ProductDefinition::ENTITY_NAME, $context);

            static::assertInstanceOf(ScriptQuery::class, $query, $filter::class);
            $params = $query->getParameter('params');
            static::assertIsArray($params);
            static::assertSame(10.0, $params[$filter instanceof RangeFilter ? RangeFilter::GTE : 'eq']);
            static::assertArrayHasKey('accessors', $params);
        }
    }

    /**
     * @return iterable<string, array{Context}>
     */
    public static function cheapestPriceScriptContextProvider(): iterable
    {
        $context = Context::createDefaultContext();
        $context->getRounding()->setInterval(0.05);

        yield 'cash rounding to five cents' => [$context];

        yield 'currency factor' => [new Context(new SystemSource(), currencyId: 'foo', currencyFactor: 1.25)];

        $context = Context::createDefaultContext();
        $context->getRounding()->setDecimals(3);

        yield 'three decimals' => [$context];
    }

    public function testCheapestPriceFilterUsesTheScriptAboveSixteenPriceFields(): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));
        $filter = new RangeFilter('cheapestPrice', [RangeFilter::GTE => 10]);
        $rules = array_map(static fn (int $rule): string => 'rule' . $rule, range(1, 15));
        $context = Context::createDefaultContext();
        $context->setRuleIds($rules);

        $query = $parser->parseFilter($filter, $this->getDefinition(), ProductDefinition::ENTITY_NAME, $context);

        static::assertInstanceOf(BoolQuery::class, $query);
        static::assertCount(16, $query->getQueries(BoolQuery::SHOULD));

        $context->setRuleIds([...$rules, 'rule16']);

        $query = $parser->parseFilter($filter, $this->getDefinition(), ProductDefinition::ENTITY_NAME, $context);

        static::assertInstanceOf(ScriptQuery::class, $query);
        $params = $query->getParameter('params');
        static::assertIsArray($params);
        static::assertIsArray($params['fields']);
        static::assertCount(17, $params['fields']);
    }

    public function testCheapestPriceStatsUseTheSameRulePriorityAsSorting(): void
    {
        $context = Context::createDefaultContext();
        $context->setRuleIds(['vip', 'sale']);
        $definition = $this->getDefinition();
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));
        $stats = $parser->parseAggregation(new StatsAggregation('stats', 'cheapestPrice'), $definition, $context);
        $sort = $parser->parseSorting(new FieldSorting('cheapestPrice'), $definition, $context);

        static::assertInstanceOf(\OpenSearchDSL\Aggregation\Metric\StatsAggregation::class, $stats);
        $script = $stats->toArray()['stats']['script'];
        static::assertIsArray($script);
        static::assertSame($sort->getParameter('script'), $script);
        static::assertSame([
            'cheapest_price_rulevip_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
            'cheapest_price_rulesale_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
            'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
        ], $script['params']['fields']);
    }

    public function testCheapestPriceScoreQueryTakesTheFirstPriceFieldThatExists(): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));
        $context = new Context(new SystemSource(), ['vip'], 'foo', currencyFactor: 1.25);
        $function = static fn (string $field, int|float $factor): array => [
            'filter' => ['exists' => ['field' => $field]],
            'field_value_factor' => ['field' => $field, 'factor' => $factor, 'missing' => 0],
        ];

        $query = $parser->buildCheapestPriceScoreQuery(new TermQuery('active', true), $context);

        static::assertNotNull($query);
        static::assertSame([
            'function_score' => [
                'query' => ['term' => ['active' => true]],
                'functions' => [
                    $function('cheapest_price_rulevip_currencyfoo_gross', 1),
                    $function('cheapest_price_rulevip_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross', 1.25),
                    $function('cheapest_price_ruledefault_currencyfoo_gross', 1),
                    $function('cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross', 1.25),
                    ['weight' => 0.0],
                ],
                'score_mode' => 'first',
                'boost_mode' => 'replace',
            ],
        ], $query->toArray());
    }

    public function testCheapestPriceScoreQueryIsNotBuiltAboveHundredPriceFields(): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));
        $rules = array_map(static fn (int $rule): string => 'rule' . $rule, range(1, 99));
        $context = Context::createDefaultContext();
        $context->setRuleIds($rules);

        $query = $parser->buildCheapestPriceScoreQuery(new TermQuery('active', true), $context);

        static::assertNotNull($query);
        static::assertCount(101, $query->toArray()['function_score']['functions']);

        $context->setRuleIds([...$rules, 'rule100']);

        static::assertNull($parser->buildCheapestPriceScoreQuery(new TermQuery('active', true), $context));
    }

    public function testCheapestPriceSearchReturnsTheFirstHitWithItsPriceFields(): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));
        $query = new TermQuery('active', true);
        $context = Context::createDefaultContext();
        $context->setRuleIds(['vip']);

        $search = $parser->buildCheapestPriceSearch($query, FieldSort::DESC, $context);
        $score = $parser->buildCheapestPriceScoreQuery($query, $context);

        static::assertNotNull($search);
        static::assertNotNull($score);
        static::assertSame([
            'query' => $score->toArray(),
            'sort' => [['_score' => ['order' => 'desc']]],
            'size' => 1,
            '_source' => false,
            'docvalue_fields' => [
                'cheapest_price_rulevip_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
                'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
            ],
            'track_total_hits' => false,
        ], $search->toArray());

        $context->setRuleIds(array_map(static fn (int $rule): string => 'rule' . $rule, range(1, 100)));

        static::assertNull($parser->buildCheapestPriceSearch($query, FieldSort::DESC, $context));
    }

    public function testIsCheapestPriceScriptOnlyAcceptsTheScriptOfTheContext(): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));
        $definition = $this->getDefinition();
        $context = Context::createDefaultContext();
        $context->setRuleIds(['vip']);

        $script = $parser->parseSorting(new FieldSorting('cheapestPrice'), $definition, $context)->getParameter('script');
        $stats = $parser->parseAggregation(new StatsAggregation('price', 'cheapestPrice'), $definition, $context);
        static::assertInstanceOf(\OpenSearchDSL\Aggregation\Metric\StatsAggregation::class, $stats);

        static::assertTrue($parser->isCheapestPriceScript($script, $context));
        static::assertTrue($parser->isCheapestPriceScript($stats->toArray()['stats']['script'], $context));

        static::assertFalse($parser->isCheapestPriceScript($script, Context::createDefaultContext()));
        static::assertFalse($parser->isCheapestPriceScript(
            $parser->parseSorting(new FieldSorting('cheapestPrice.percentage'), $definition, $context)->getParameter('script'),
            $context
        ));
        static::assertIsArray($script);
        static::assertFalse($parser->isCheapestPriceScript(['source' => 'return 1;'] + $script, $context));
        static::assertFalse($parser->isCheapestPriceScript(null, $context));
    }

    public function testCheapestPriceScoreIsRejectedWhenAShardRefusesTheScoreValue(): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));
        $shards = static fn (string $type): array => ['_shards' => [
            'total' => 3,
            'successful' => 2,
            'failed' => 1,
            'failures' => [['shard' => 2, 'reason' => ['type' => $type, 'reason' => 'shard failure']]],
        ]];

        static::assertTrue($parser->isCheapestPriceScoreRejected($shards('illegal_argument_exception')));
        static::assertFalse($parser->isCheapestPriceScoreRejected($shards('no_shard_available_action_exception')));
        static::assertFalse($parser->isCheapestPriceScoreRejected(['_shards' => ['total' => 3, 'successful' => 3, 'failed' => 0]]));
        static::assertFalse($parser->isCheapestPriceScoreRejected([]));
    }

    /**
     * @param array<string, list<float>> $fields
     */
    #[DataProvider('cheapestPriceHitProvider')]
    public function testReadCheapestPriceRoundsLikeTheScript(Context $context, array $fields, float $expected): void
    {
        $parser = new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage([]));

        static::assertSame($expected, $parser->readCheapestPrice(['_id' => 'product', 'fields' => $fields], $context));
    }

    /**
     * @return iterable<string, array{Context, array<string, list<float>>, float}>
     */
    public static function cheapestPriceHitProvider(): iterable
    {
        $default = 'cheapest_price_ruledefault_currency' . Defaults::CURRENCY . '_gross';
        $vip = 'cheapest_price_rulevip_currency' . Defaults::CURRENCY . '_gross';

        $context = Context::createDefaultContext();
        $context->setRuleIds(['sale', 'vip']);

        yield 'first rule with a price before the default price' => [$context, [$default => [20.0], $vip => [12.344]], 12.34];

        yield 'rounds a half cent up' => [Context::createDefaultContext(), [$default => [2.675]], 2.68];

        yield 'float noise below the half cent rounds down' => [Context::createDefaultContext(), [$default => [1.005]], 1.0];

        yield 'product without a price field' => [Context::createDefaultContext(), [], 0.0];

        $context = new Context(new SystemSource(), currencyId: 'foo', currencyFactor: 1.137);

        yield 'price in the context currency before the converted price' => [
            $context,
            [$default => [70.0], 'cheapest_price_ruledefault_currencyfoo_gross' => [75.5]],
            75.5,
        ];

        yield 'converted price' => [$context, [$default => [70.0]], 79.59];

        $context = new Context(new SystemSource(), currencyId: 'foo', currencyFactor: 1.137);
        $context->getRounding()->setInterval(0.05);

        yield 'converted price with cash rounding' => [$context, [$default => [70.0]], 79.6];

        $context = new Context(new SystemSource(), taxState: CartPrice::TAX_STATE_NET);
        $context->getRounding()->setInterval(0.05);
        $context->getRounding()->setRoundForNet(false);

        yield 'net price without cash rounding' => [$context, ['cheapest_price_ruledefault_currency' . Defaults::CURRENCY . '_net' => [79.59]], 79.59];

        $context = Context::createDefaultContext();
        $context->getRounding()->setDecimals(3);
        $context->getRounding()->setInterval(0.05);

        yield 'three decimals without cash rounding' => [$context, [$default => [1.23456]], 1.235];
    }

    /**
     * @return iterable<string, array{string, array<mixed>}>
     */
    public static function parseStatsDataProvider(): iterable
    {
        yield 'cheapest_price_percentage stats aggregation' => [
            'cheapestPrice.percentage',
            [
                'stats' => [
                    'script' => [
                        'source' => <<<EOT
double getRatio(def accessors, def doc) {
    for (accessor in accessors) {
        def key = accessor['key'];
        if (!doc.containsKey(key) || doc[key].empty) {
            continue;
        }\n
        return 100 - (double) doc[key].value;
    }\n
    return 0;
}\n
return getRatio(params['accessors'], doc);\n
EOT,
                        'lang' => 'painless',
                        'params' => [
                            'accessors' => [
                                [
                                    'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross_percentage',
                                    'factor' => 1,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'other field stats aggregation' => [
            'name',
            [
                'stats' => [
                    'field' => 'name.2fbb5fe2e29a4d70aa5854ce7ce3e20b',
                ],
            ],
        ];
    }

    /**
     * @return iterable<string, Filter|array<mixed>>
     */
    public static function parseFilterDataProvider(): iterable
    {
        $now = '2023-06-12 05:36:22.000';

        yield 'NotFilter field' => [
            new NotFilter('AND', [
                new EqualsFilter('id', 'foo'),
                new EqualsFilter('productNumber', 'bar'),
            ]),
            [
                'bool' => [
                    'must_not' => [
                        [
                            'bool' => [
                                'must' => [
                                    [
                                        'term' => [
                                            'id' => 'foo',
                                        ],
                                    ],
                                    [
                                        'term' => [
                                            'productNumber' => 'bar',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        yield 'NotFilter translated field' => [
            new NotFilter('AND', [
                new EqualsFilter('name', 'foo'),
                new EqualsFilter('description', 'bar'),
            ]),
            [
                'bool' => [
                    'must_not' => [
                        [
                            'bool' => [
                                'must' => [
                                    [
                                        'term' => [
                                            'name.' . self::SECOND_LANGUAGE => 'foo',
                                        ],
                                    ],
                                    [
                                        'multi_match' => [
                                            'query' => 'bar',
                                            'fields' => [
                                                'description.' . self::SECOND_LANGUAGE,
                                                'description.' . Defaults::LANGUAGE_SYSTEM,
                                            ],
                                            'type' => 'best_fields',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        yield 'MultiFilter field' => [
            new MultiFilter('AND', [
                new EqualsFilter('id', 'foo'),
                new EqualsFilter('productNumber', 'bar'),
            ]),
            [
                'bool' => [
                    'must' => [
                        [
                            'term' => [
                                'id' => 'foo',
                            ],
                        ],
                        [
                            'term' => [
                                'productNumber' => 'bar',
                            ],
                        ],
                    ],
                ],
            ],
        ];
        yield 'MultiFilter translated field' => [
            new MultiFilter('AND', [
                new EqualsFilter('name', 'foo'),
                new EqualsFilter('description', 'bar'),
            ]),
            [
                'bool' => [
                    'must' => [
                        [
                            'term' => [
                                'name.' . self::SECOND_LANGUAGE => 'foo',
                            ],
                        ],
                        [
                            'multi_match' => [
                                'query' => 'bar',
                                'fields' => [
                                    'description.' . self::SECOND_LANGUAGE,
                                    'description.' . Defaults::LANGUAGE_SYSTEM,
                                ],
                                'type' => 'best_fields',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'EqualsFilter field' => [
            new EqualsFilter('productNumber', 'bar'),
            [
                'term' => [
                    'productNumber' => 'bar',
                ],
            ],
        ];
        yield 'EqualsFilter name translated field' => [
            new EqualsFilter('name', 'foo'),
            [
                'term' => [
                    'name.' . self::SECOND_LANGUAGE => 'foo',
                ],
            ],
        ];

        yield 'EqualsFilter description translated field' => [
            new EqualsFilter('description', 'foo'),
            [
                'multi_match' => [
                    'query' => 'foo',
                    'fields' => [
                        'description.' . self::SECOND_LANGUAGE,
                        'description.' . Defaults::LANGUAGE_SYSTEM,
                    ],
                    'type' => 'best_fields',
                ],
            ],
        ];

        yield 'EqualsAnyFilter field' => [
            new EqualsAnyFilter('productNumber', ['foo', 'bar']),
            [
                'terms' => [
                    'productNumber' => ['foo', 'bar'],
                ],
            ],
        ];

        yield 'EqualsAnyFilter name translated field' => [
            new EqualsAnyFilter('name', ['foo', 'bar']),
            [
                'terms' => [
                    'name.' . self::SECOND_LANGUAGE => ['foo', 'bar'],
                ],
            ],
        ];

        yield 'EqualsAnyFilter description translated field' => [
            new EqualsAnyFilter('description', ['foo', 'bar']),
            [
                'dis_max' => [
                    'queries' => [
                        [
                            'terms' => [
                                'description.' . self::SECOND_LANGUAGE => ['foo', 'bar'],
                            ],
                        ],
                        [
                            'terms' => [
                                'description.' . Defaults::LANGUAGE_SYSTEM => ['foo', 'bar'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        yield 'EqualsAnyFilter field with null' => [
            new EqualsAnyFilter('productNumber', ['foo', 'bar', null]),
            [
                'bool' => [
                    'should' => [
                        [
                            'terms' => [
                                'productNumber' => ['foo', 'bar'],
                            ],
                        ],
                        [
                            'bool' => [
                                'must_not' => [
                                    [
                                        'exists' => [
                                            'field' => 'productNumber',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        yield 'EqualsAnyFilter name translated field with null' => [
            new EqualsAnyFilter('name', ['foo', 'bar', null]),
            [
                'bool' => [
                    'should' => [
                        [
                            'terms' => [
                                'name.' . self::SECOND_LANGUAGE => ['foo', 'bar'],
                            ],
                        ],
                        [
                            'bool' => [
                                'must_not' => [
                                    [
                                        'exists' => [
                                            'field' => 'name.' . self::SECOND_LANGUAGE,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        yield 'ContainsFilter field' => [
            new ContainsFilter('productNumber', 'foo'),
            [
                'wildcard' => [
                    'productNumber' => [
                        'value' => '*foo*',
                    ],
                ],
            ],
        ];
        yield 'ContainsFilter name translated field' => [
            new ContainsFilter('name', 'foo'),
            [
                'wildcard' => [
                    'name.' . self::SECOND_LANGUAGE => [
                        'value' => '*foo*',
                    ],
                ],
            ],
        ];
        yield 'PrefixFilter field' => [
            new PrefixFilter('productNumber', 'foo'),
            [
                'prefix' => [
                    'productNumber' => [
                        'value' => 'foo',
                    ],
                ],
            ],
        ];
        yield 'PrefixFilter name translated field' => [
            new PrefixFilter('name', 'foo'),
            [
                'prefix' => [
                    'name.' . self::SECOND_LANGUAGE => [
                        'value' => 'foo',
                    ],
                ],
            ],
        ];
        yield 'SuffixFilter field' => [
            new SuffixFilter('productNumber', 'foo'),
            [
                'wildcard' => [
                    'productNumber' => [
                        'value' => '*foo',
                    ],
                ],
            ],
        ];
        yield 'SuffixFilter name translated field' => [
            new SuffixFilter('name', 'foo'),
            [
                'wildcard' => [
                    'name.' . self::SECOND_LANGUAGE => [
                        'value' => '*foo',
                    ],
                ],
            ],
        ];
        yield 'RangeFilter field' => [
            new RangeFilter('createdAt', [
                RangeFilter::GT => $now,
            ]),
            [
                'range' => [
                    'createdAt' => [
                        RangeFilter::GT => '2023-06-12T05:36:22.000+00:00',
                    ],
                ],
            ],
        ];
        yield 'RangeFilter name translated field' => [
            new RangeFilter('name', [
                RangeFilter::GT => $now,
            ]),
            [
                'range' => [
                    'name.' . self::SECOND_LANGUAGE => [
                        RangeFilter::GT => $now,
                    ],
                ],
            ],
        ];

        yield 'EqualsFilter translated custom field' => [
            new EqualsFilter('customFields.foo', null),
            [
                'bool' => [
                    'must_not' => [
                        [
                            'exists' => ['field' => 'customFields.' . self::SECOND_LANGUAGE . '.foo'],
                        ],
                        [
                            'exists' => ['field' => 'customFields.' . Defaults::LANGUAGE_SYSTEM . '.foo'],
                        ],
                    ],
                ],
            ],
        ];

        yield 'MultiFilter with translated custom field' => [
            new MultiFilter('AND', [
                new EqualsFilter('customFields.foo', 'fooValue'),
                new EqualsFilter('customFields.bar', 'barValue'),
            ]),
            [
                'bool' => [
                    'must' => [
                        [
                            'multi_match' => [
                                'query' => 'fooValue',
                                'fields' => [
                                    'customFields.' . self::SECOND_LANGUAGE . '.foo',
                                    'customFields.' . Defaults::LANGUAGE_SYSTEM . '.foo',
                                ],
                                'type' => 'best_fields',
                            ],
                        ],
                        [
                            'multi_match' => [
                                'query' => 'barValue',
                                'fields' => [
                                    'customFields.' . self::SECOND_LANGUAGE . '.bar',
                                    'customFields.' . Defaults::LANGUAGE_SYSTEM . '.bar',
                                ],
                                'type' => 'best_fields',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'EqualsFilter cheapestPrice.percentage field' => [
            new EqualsFilter('product.cheapestPrice.percentage', 10),
            [
                'script' => [
                    'script' => [
                        'source' => <<<EOT
String getPercentageKey(def accessors, def doc) {
    for (accessor in accessors) {
        def key = accessor['key'];
        if (!doc.containsKey(key) || doc[key].empty) {
            continue;
        }

        return key;
    }

    return '';
}

def percentageKey = getPercentageKey(params['accessors'], doc);

if (percentageKey == '') {
    if (params.containsKey('eq') && params['eq'] === null) {
        return true;
    }

    return false;
}

def ratio = 100 - (double) doc[percentageKey].value;

def match = true;
if (params.containsKey('eq')) {
    match = match && ratio == params['eq'];
}
if (params.containsKey('gte')) {
    match = match && ratio >= params['gte'];
}
if (params.containsKey('gt')) {
    match = match && ratio > params['gt'];
}
if (params.containsKey('lte')) {
    match = match && ratio <= params['lte'];
}
if (params.containsKey('lt')) {
    match = match && ratio < params['lt'];
}

return match;

EOT,
                        'params' => [
                            'eq' => 10.0,
                            'accessors' => [
                                [
                                    'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross_percentage',
                                    'factor' => 1,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return iterable<string, array{string, Context, string}>
     */
    public static function accessorContextProvider(): iterable
    {
        yield 'normal field' => [
            'foo',
            Context::createDefaultContext(),
            'foo',
        ];

        yield 'price, state from field: gross' => [
            'price.foo.gross',
            Context::createDefaultContext(),
            'price.foo.c_b7d2554b0ce847cd82f3ac9bd1c0dfca.gross',
        ];

        yield 'price, state from field: net' => [
            'price.foo.net',
            Context::createDefaultContext(),
            'price.foo.c_b7d2554b0ce847cd82f3ac9bd1c0dfca.net',
        ];

        yield 'price, state inherited from context: gross' => [
            'price.foo',
            Context::createDefaultContext(),
            'price.foo.c_b7d2554b0ce847cd82f3ac9bd1c0dfca.gross',
        ];

        $stateNet = Context::createDefaultContext();
        $stateNet->setTaxState(CartPrice::TAX_STATE_NET);

        yield 'price, state inherited from context: net' => [
            'price.foo',
            $stateNet,
            'price.foo.c_b7d2554b0ce847cd82f3ac9bd1c0dfca.net',
        ];
    }

    /**
     * @param array<mixed> $expectedQuery
     */
    #[DataProvider('providerCheapestPrice')]
    public function testCheapestPriceSorting(FieldSorting $sorting, array $expectedQuery, Context $context): void
    {
        $this->executeCheapestPriceTest($sorting, $expectedQuery, $context, true);
    }

    #[DataProvider('providerTranslatedField')]
    public function testTranslatedFieldSorting(FieldSorting $sorting, FieldSort $expectedFieldSort, ?Field $customField = null): void
    {
        $definition = $this->getDefinition(ProductManufacturerDefinition::ENTITY_NAME);

        $customFieldService = static::createStub(CustomFieldService::class);

        if ($customField instanceof Field) {
            $customFieldService->method('getCustomField')->willReturn($customField);
        }

        $context = Context::createDefaultContext();
        $context->assign([
            'languageIdChain' => [
                Defaults::LANGUAGE_SYSTEM,
                self::SECOND_LANGUAGE,
            ],
        ]);

        $fieldSort = (new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            $customFieldService,
            new ArrayKeyValueStorage([
                ElasticsearchOptimizeSwitch::FLAG => true,
            ]),
        ))->parseSorting($sorting, $definition, $context);

        static::assertSame($expectedFieldSort->getField(), $fieldSort->getField());
        static::assertNotNull($expectedFieldSort->getOrder());
        static::assertNotNull($fieldSort->getOrder());
        static::assertSame(strtolower($expectedFieldSort->getOrder()), strtolower($fieldSort->getOrder()));
        static::assertSame($expectedFieldSort->getParameters(), $fieldSort->getParameters());
    }

    /**
     * @return iterable<string, array{FieldSorting, array<mixed>, Context}>
     */
    public static function providerCheapestPrice(): iterable
    {
        yield 'default cheapest price' => [
            new FieldSorting('cheapestPrice', FieldSorting::ASCENDING),
            [
                'lang' => 'painless',
                'params' => [
                    'fields' => ['cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross'],
                ],
            ],
            Context::createDefaultContext(),
        ];

        yield 'default cheapest price/list price percentage' => [
            new FieldSorting('cheapestPrice.percentage', FieldSorting::ASCENDING),
            [
                'lang' => 'painless',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross_percentage',
                            'factor' => 1,
                        ],
                    ],
                ],
            ],
            Context::createDefaultContext(),
        ];

        $context = Context::createDefaultContext();
        $context->assign(['currencyId' => 'foo']);

        yield 'different currency cheapest price' => [
            new FieldSorting('cheapestPrice', FieldSorting::ASCENDING),
            [
                'lang' => 'painless',
                'params' => [
                    'fields' => [
                        'cheapest_price_ruledefault_currencyfoo_gross',
                        'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
                    ],
                ],
            ],
            $context,
        ];

        yield 'different currency cheapest price/list price percentage' => [
            new FieldSorting('cheapestPrice.percentage', FieldSorting::ASCENDING),
            [
                'lang' => 'painless',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyfoo_gross_percentage',
                            'factor' => 1,
                        ],
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross_percentage',
                            'factor' => 1.0,
                        ],
                    ],
                ],
            ],
            $context,
        ];

        yield 'currency fallback needs conversion' => [
            new FieldSorting('cheapestPrice'),
            [
                'lang' => 'painless',
                'params' => [
                    'accessors' => [
                        ['key' => 'cheapest_price_ruledefault_currencyfoo_gross', 'factor' => 1],
                        ['key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross', 'factor' => 1.25],
                    ],
                    'decimals' => 100,
                    'round' => true,
                    'multiplier' => 100.0,
                ],
            ],
            new Context(new SystemSource(), currencyId: 'foo', currencyFactor: 1.25),
        ];

        $context = Context::createDefaultContext();
        $context->getRounding()->setInterval(0.05);

        yield 'cash rounding to five cents' => [
            new FieldSorting('cheapestPrice'),
            [
                'lang' => 'painless',
                'params' => [
                    'accessors' => [
                        ['key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross', 'factor' => 1],
                    ],
                    'decimals' => 100,
                    'round' => true,
                    'multiplier' => 20.0,
                ],
            ],
            $context,
        ];

        $context = Context::createDefaultContext();
        $context->getRounding()->setDecimals(3);

        yield 'default cheapest price: rounding with 3 decimals' => [
            new FieldSorting('cheapestPrice', FieldSorting::ASCENDING),
            [
                'lang' => 'painless',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
                            'factor' => 1,
                        ],
                    ],
                    'decimals' => 1000,
                    'round' => false,
                    'multiplier' => 100.0,
                ],
            ],
            $context,
        ];

        $context = Context::createDefaultContext();
        $context->assign(['taxState' => CartPrice::TAX_STATE_NET]);
        $context->getRounding()->setRoundForNet(false);

        yield 'default cheapest price: net rounding disabled' => [
            new FieldSorting('cheapestPrice', FieldSorting::ASCENDING),
            [
                'lang' => 'painless',
                'params' => [
                    'fields' => ['cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_net'],
                ],
            ],
            $context,
        ];
    }

    /**
     * @return iterable<string, array{FieldSorting, FieldSort, ?Field}>
     */
    public static function providerTranslatedField(): iterable
    {
        yield 'non translated field' => [
            new FieldSorting('productNumber', FieldSorting::ASCENDING),
            new FieldSort('productNumber', FieldSorting::ASCENDING, null, []),
            null,
        ];

        yield 'customFields translated field' => [
            new FieldSorting('customFields.foo', FieldSorting::DESCENDING),
            new FieldSort('_script', FieldSorting::DESCENDING, null, [
                'type' => 'string',
                'script' => [
                    'source' => static::getScriptStringSortingSource(),
                    'lang' => 'painless',
                    'params' => [
                        'field' => 'customFields',
                        'languages' => [
                            Defaults::LANGUAGE_SYSTEM,
                            self::SECOND_LANGUAGE,
                        ],
                        'suffix' => 'foo',
                    ],
                ],
            ]),
            new StringField('foo', 'foo'),
        ];

        yield 'customFields int translated field' => [
            new FieldSorting('customFields.foo', FieldSorting::ASCENDING),
            new FieldSort('_script', FieldSorting::ASCENDING, null, [
                'type' => 'number',
                'script' => [
                    'source' => static::getScriptIntSortingSource(),
                    'lang' => 'painless',
                    'params' => [
                        'field' => 'customFields',
                        'languages' => [
                            Defaults::LANGUAGE_SYSTEM,
                            self::SECOND_LANGUAGE,
                        ],
                        'suffix' => 'foo',
                        'order' => FieldSort::ASC,
                    ],
                ],
            ]),
            new IntField('foo', 'foo'),
        ];

        yield 'customFields float translated field' => [
            new FieldSorting('customFields.foo', FieldSorting::ASCENDING),
            new FieldSort('_script', FieldSort::ASC, null, [
                'type' => 'number',
                'script' => [
                    'source' => static::getScriptIntSortingSource(),
                    'lang' => 'painless',
                    'params' => [
                        'field' => 'customFields',
                        'languages' => [
                            Defaults::LANGUAGE_SYSTEM,
                            self::SECOND_LANGUAGE,
                        ],
                        'suffix' => 'foo',
                        'order' => FieldSort::ASC,
                    ],
                ],
            ]),
            new FloatField('foo', 'foo'),
        ];

        yield 'non nested translated field' => [
            new FieldSorting('name', FieldSorting::ASCENDING),
            new FieldSort('_script', FieldSort::ASC, null, [
                'type' => 'string',
                'script' => [
                    'source' => static::getScriptStringSortingSource(),
                    'lang' => 'painless',
                    'params' => [
                        'field' => 'name',
                        'languages' => [
                            Defaults::LANGUAGE_SYSTEM,
                            self::SECOND_LANGUAGE,
                        ],
                    ],
                ],
            ]),
            null,
        ];

        yield 'non translated field with root prefix' => [
            new FieldSorting('product_manufacturer.name', FieldSorting::ASCENDING),
            new FieldSort('_script', FieldSort::ASC, null, [
                'type' => 'string',
                'script' => [
                    'source' => static::getScriptStringSortingSource(),
                    'lang' => 'painless',
                    'params' => [
                        'field' => 'name',
                        'languages' => [
                            Defaults::LANGUAGE_SYSTEM,
                            self::SECOND_LANGUAGE,
                        ],
                    ],
                ],
            ]),
            null,
        ];

        yield 'nested translated field' => [
            new FieldSorting('product_manufacturer.products.name', FieldSorting::ASCENDING),
            new FieldSort('products.name.' . Defaults::LANGUAGE_SYSTEM, FieldSorting::ASCENDING, new NestedSort('products')),
            null,
        ];

        yield 'nested translated field with root prefix' => [
            new FieldSorting('products.name', FieldSorting::ASCENDING),
            new FieldSort('products.name.' . Defaults::LANGUAGE_SYSTEM, FieldSorting::ASCENDING, new NestedSort('products')),
            null,
        ];

        yield 'customFields string translated field in descending order' => [
            new FieldSorting('customFields.bar', FieldSorting::DESCENDING),
            new FieldSort('_script', FieldSort::DESC, null, [
                'type' => 'string',
                'script' => [
                    'source' => static::getScriptStringSortingSource(),
                    'lang' => 'painless',
                    'params' => [
                        'field' => 'customFields',
                        'languages' => [
                            Defaults::LANGUAGE_SYSTEM,
                            self::SECOND_LANGUAGE,
                        ],
                        'suffix' => 'bar',
                    ],
                ],
            ]),
            new StringField('bar', 'bar'),
        ];

        yield 'customFields bool translated field' => [
            new FieldSorting('customFields.boolField', FieldSorting::DESCENDING),
            new FieldSort('_script', FieldSort::DESC, null, [
                'type' => 'string',
                'script' => [
                    'source' => static::getScriptStringSortingSource(),
                    'lang' => 'painless',
                    'params' => [
                        'field' => 'customFields',
                        'languages' => [
                            Defaults::LANGUAGE_SYSTEM,
                            self::SECOND_LANGUAGE,
                        ],
                        'suffix' => 'boolField',
                    ],
                ],
            ]),
            new BoolField('boolField', 'boolField'),
        ];
    }

    /**
     * @param array<mixed> $expectedFilter
     */
    #[DataProvider('providerFilter')]
    public function testFilterParsing(Filter $filter, array $expectedFilter): void
    {
        $context = Context::createDefaultContext();
        $definition = $this->getDefinition();

        $sortedFilter = (new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        ))->parseFilter($filter, $definition, '', $context);

        $sortedFilterArray = $sortedFilter->toArray();

        // Unset the 'source' key before comparison.
        unset($sortedFilterArray['script']['script']['source']);

        static::assertEquals($expectedFilter, $sortedFilterArray);
    }

    /**
     * @return iterable<string, array{Filter, array<mixed>}>
     */
    public static function providerFilter(): iterable
    {
        yield 'not filter: and' => [
            new NotFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('test', 'value'), new EqualsFilter('test2', 'value')]),
            [
                'bool' => [
                    'must_not' => [
                        [
                            'bool' => [
                                'must' => [
                                    [
                                        'term' => [
                                            'test' => 'value',
                                        ],
                                    ],
                                    [
                                        'term' => [
                                            'test2' => 'value',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'not filter: or' => [
            new NotFilter(MultiFilter::CONNECTION_OR, [new EqualsFilter('test', 'value'), new EqualsFilter('test2', 'value')]),
            [
                'bool' => [
                    'must_not' => [
                        [
                            'bool' => [
                                'should' => [
                                    [
                                        'term' => [
                                            'test' => 'value',
                                        ],
                                    ],
                                    [
                                        'term' => [
                                            'test2' => 'value',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'not filter: xor' => [
            new NotFilter(MultiFilter::CONNECTION_XOR, [new EqualsFilter('test', 'value'), new EqualsFilter('test2', 'value')]),
            [
                'bool' => [
                    'must_not' => [
                        [
                            'bool' => [
                                'should' => [
                                    [
                                        'bool' => [
                                            'must' => [
                                                [
                                                    'term' => [
                                                        'test' => 'value',
                                                    ],
                                                ],
                                            ],
                                            'must_not' => [
                                                [
                                                    'term' => [
                                                        'test2' => 'value',
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                    [
                                        'bool' => [
                                            'must_not' => [
                                                [
                                                    'term' => [
                                                        'test' => 'value',
                                                    ],
                                                ],
                                            ],
                                            'must' => [
                                                [
                                                    'term' => [
                                                        'test2' => 'value',
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'equals filter: cheapestPrice' => [
            new EqualsFilter('cheapestPrice', 9.52),
            self::cheapestPriceQuery(['gte' => 9.515, 'lt' => 9.525]),
        ];

        yield 'range filter: cheapestPrice' => [
            new RangeFilter('cheapestPrice', [RangeFilter::GTE => 10]),
            self::cheapestPriceQuery(['gte' => 9.995]),
        ];

        yield 'range filter: cheapestPrice price/list price percentage' => [
            new RangeFilter('cheapestPrice.percentage', [RangeFilter::GTE => 10]),
            [
                'script' => [
                    'script' => [
                        'params' => [
                            RangeFilter::GTE => 10,
                            'accessors' => [
                                [
                                    'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross_percentage',
                                    'factor' => 1,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'range filter: datetime' => [
            new RangeFilter('createdAt', [RangeFilter::GTE => '2023-06-01', RangeFilter::LT => '2023-06-03 13:47:42.759']),
            [
                'range' => [
                    'createdAt' => [
                        'gte' => '2023-06-01T00:00:00.000+00:00',
                        'lt' => '2023-06-03T13:47:42.759+00:00',
                    ],
                ],
            ],
        ];

        yield 'equals filter: datetime with milliseconds' => [
            new EqualsFilter('createdAt', '2023-06-03 13:47:42.759'),
            [
                'term' => [
                    'createdAt' => '2023-06-03T13:47:42.759+00:00',
                ],
            ],
        ];

        yield 'equals any filter: datetime with milliseconds' => [
            new EqualsAnyFilter('releaseDate', ['2023-06-03 13:47:42.759', '2023-06-03T13:47:42.123+02:00']),
            [
                'terms' => [
                    'releaseDate' => ['2023-06-03T13:47:42.759+00:00', '2023-06-03T13:47:42.123+02:00'],
                ],
            ],
        ];

        yield 'translated property of related entity with a name that doesn\'t exist in the product definition' => [
            new EqualsFilter('unit.shortCode', 'value'),
            [
                'nested' => [
                    'path' => 'unit',
                    'query' => [
                        'term' => [
                            'unit.shortCode.2fbb5fe2e29a4d70aa5854ce7ce3e20b' => 'value',
                        ],
                    ],
                ],
            ],
        ];

        yield 'EqualsFilter null on nested association field' => [
            new EqualsFilter('unit.id', null),
            [
                'bool' => [
                    'must_not' => [
                        [
                            'nested' => [
                                'path' => 'unit',
                                'query' => [
                                    'exists' => ['field' => 'unit.id'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'NotEqualsFilter null on nested association field' => [
            new NotEqualsFilter('unit.id', null),
            [
                'nested' => [
                    'path' => 'unit',
                    'query' => [
                        'exists' => ['field' => 'unit.id'],
                    ],
                ],
            ],
        ];

        yield 'NotEqualsFilter null on field' => [
            new NotEqualsFilter('test', null),
            [
                'exists' => ['field' => 'test'],
            ],
        ];
    }

    public function getDefinition(string $entityName = 'product'): EntityDefinition
    {
        $instanceRegistry = new StaticDefinitionInstanceRegistry(
            [
                ProductDefinition::class,
                ProductManufacturerDefinition::class,
                ProductManufacturerTranslationDefinition::class,
                UnitDefinition::class,
                ProductTranslationDefinition::class,
                UnitTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        return $instanceRegistry->getByEntityName($entityName);
    }

    public function testPriceSortingFallsBackForUnmappedCurrency(): void
    {
        $sorting = (new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        ))->parseSorting(new FieldSorting('product.price', FieldSorting::DESCENDING), $this->getDefinition(), Context::createDefaultContext());

        static::assertSame('price.c_' . Defaults::CURRENCY . '.gross', $sorting->getField());
        static::assertSame(['unmapped_type' => 'double'], $sorting->getParameters());
    }

    public function testPriceSortingOnNotIndexedPathKeepsFailing(): void
    {
        $sorting = (new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        ))->parseSorting(new FieldSorting('product.price.listPrice', FieldSorting::DESCENDING), $this->getDefinition(), Context::createDefaultContext());

        static::assertSame('price.listPrice.c_' . Defaults::CURRENCY . '.gross', $sorting->getField());
        static::assertSame([], $sorting->getParameters());
    }

    /**
     * @param array<mixed> $expectedQuery
     */
    #[DataProvider('providerCheapestPrice')]
    public function testCheapestPriceSortingSourceExists(
        FieldSorting $sorting,
        array $expectedQuery,
        Context $context
    ): void {
        $definition = $this->getDefinition();

        $sorting = (new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        ))->parseSorting($sorting, $definition, $context);

        $script = $sorting->getParameter('script');

        static::assertIsArray($script);
        static::assertArrayHasKey('source', $script);
        static::assertIsString($script['source']);
        static::assertNotSame('', $script['source']);
    }

    /**
     * @return iterable<string, array{FieldSorting, array<mixed>, Context}>
     */
    public static function providerOldFeatureVersion(): iterable
    {
        yield 'default cheapest price' => [
            new FieldSorting('cheapestPrice', FieldSorting::ASCENDING),
            [
                'id' => 'cheapest_price',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
                            'factor' => 1,
                        ],
                    ],
                    'decimals' => 100,
                    'round' => true,
                    'multiplier' => 100.0,
                ],
            ],
            Context::createDefaultContext(),
        ];

        yield 'default cheapest price/list price percentage' => [
            new FieldSorting('cheapestPrice.percentage', FieldSorting::ASCENDING),
            [
                'id' => 'cheapest_price_percentage',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross_percentage',
                            'factor' => 1,
                        ],
                    ],
                ],
            ],
            Context::createDefaultContext(),
        ];

        $context = Context::createDefaultContext();
        $context->assign(['currencyId' => 'foo']);

        yield 'different currency cheapest price' => [
            new FieldSorting('cheapestPrice', FieldSorting::ASCENDING),
            [
                'id' => 'cheapest_price',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyfoo_gross',
                            'factor' => 1,
                        ],
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
                            'factor' => 1.0,
                        ],
                    ],
                    'decimals' => 100,
                    'round' => true,
                    'multiplier' => 100.0,
                ],
            ],
            $context,
        ];

        yield 'different currency cheapest price/list price percentage' => [
            new FieldSorting('cheapestPrice.percentage', FieldSorting::ASCENDING),
            [
                'id' => 'cheapest_price_percentage',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyfoo_gross_percentage',
                            'factor' => 1,
                        ],
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross_percentage',
                            'factor' => 1.0,
                        ],
                    ],
                ],
            ],
            $context,
        ];

        $context = Context::createDefaultContext();
        $context->getRounding()->setDecimals(3);

        yield 'default cheapest price: rounding with 3 decimals' => [
            new FieldSorting('cheapestPrice', FieldSorting::ASCENDING),
            [
                'id' => 'cheapest_price',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross',
                            'factor' => 1,
                        ],
                    ],
                    'decimals' => 1000,
                    'round' => false,
                    'multiplier' => 100.0,
                ],
            ],
            $context,
        ];

        $context = Context::createDefaultContext();
        $context->assign(['taxState' => CartPrice::TAX_STATE_NET]);
        $context->getRounding()->setRoundForNet(false);

        yield 'default cheapest price: net rounding disabled' => [
            new FieldSorting('cheapestPrice', FieldSorting::ASCENDING),
            [
                'id' => 'cheapest_price',
                'params' => [
                    'accessors' => [
                        [
                            'key' => 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_net',
                            'factor' => 1,
                        ],
                    ],
                    'decimals' => 100,
                    'round' => false,
                    'multiplier' => 100.0,
                ],
            ],
            $context,
        ];
    }

    public static function getScriptStringSortingSource(): string
    {
        return 'def languages = params[\'languages\'];
def suffix = params.containsKey(\'suffix\') ? \'.\' + params[\'suffix\'] : \'\';

for (int i = 0; i < languages.length; i++) {
    def field_name = params[\'field\'] + \'.\' + languages[i] + suffix;

    if (doc[field_name].size() > 0 && doc[field_name].value != null && doc[field_name].value.toString().length() > 0) {
        def fieldValue = doc[field_name].value;

        return fieldValue.toString();
    }
}

return \'\';
';
    }

    public static function getScriptIntSortingSource(): string
    {
        return 'def languages = params[\'languages\'];
def suffix = params.containsKey(\'suffix\') ? \'.\' + params[\'suffix\'] : \'\';

for (int i = 0; i < languages.length; i++) {
    def field_name = params[\'field\'] + \'.\' + languages[i] + suffix;

    if (doc[field_name].size() > 0 && doc[field_name].value != null && doc[field_name].value.toString().length() > 0) {
        def fieldValue = doc[field_name].value;

        return fieldValue;
    }
}

if (params[\'order\'] == \'asc\') {
    return Double.MAX_VALUE;
}

return Double.MIN_VALUE;
';
    }

    /**
     * @param array<string, float> $bounds
     *
     * @return array<string, mixed>
     */
    private static function cheapestPriceQuery(
        array $bounds,
        bool $withoutPrice = false,
        string $field = 'cheapest_price_ruledefault_currencyb7d2554b0ce847cd82f3ac9bd1c0dfca_gross'
    ): array {
        $should = [['bool' => ['filter' => [['range' => [$field => $bounds]]]]]];

        if ($withoutPrice) {
            $should[] = ['bool' => ['must_not' => [['exists' => ['field' => $field]]]]];
        }

        return ['bool' => ['should' => $should, 'minimum_should_match' => 1]];
    }

    /**
     * @param array<string, mixed> $expectedQuery
     */
    private function executeCheapestPriceTest(FieldSorting $sorting, array $expectedQuery, Context $context, bool $unsetSource = false): void
    {
        $definition = $this->getDefinition();

        $parsedSorting = (new CriteriaParser(
            new EntityDefinitionQueryHelper(),
            static::createStub(CustomFieldService::class),
            new ArrayKeyValueStorage([]),
        ))->parseSorting($sorting, $definition, $context);

        $script = $parsedSorting->getParameter('script');
        static::assertIsArray($script);

        if ($unsetSource) {
            unset($script['source']);
        }

        static::assertSame($expectedQuery, $script);
    }
}

/**
 * @internal
 */
class CustomFilter extends Filter
{
    public function getFields(): array
    {
        return [];
    }
}
