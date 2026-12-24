<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\AvgAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MinAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\SumAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\DateHistogramResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\AvgResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\CountResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MaxResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MinResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\StatsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\SumResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregatorHydrator;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchEntityAggregatorHydrator::class)]
class ElasticsearchEntityAggregatorHydratorTest extends TestCase
{
    public function testHydrateTermsSortedByCount(): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(new TermsAggregation('manufacturers', 'manufacturerId', null, new FieldSorting('_count', FieldSorting::DESCENDING)));

        $hydrator = new ElasticsearchEntityAggregatorHydrator(static::createStub(DefinitionInstanceRegistry::class));
        $result = $hydrator->hydrate(new ProductDefinition(), $criteria, Context::createDefaultContext(), [
            'aggregations' => [
                'manufacturers' => ['buckets' => [
                    ['key' => 'm2', 'doc_count' => 3],
                    ['key' => 'm1', 'doc_count' => 1],
                ]],
            ],
        ]);

        static::assertEquals(
            new TermsResult('manufacturers', [new Bucket('m2', 3, null), new Bucket('m1', 1, null)]),
            $result->get('manufacturers')
        );
    }

    /**
     * @param list<Bucket> $expected
     */
    #[DataProvider('dateHistogramSortedByCountProvider')]
    public function testHydrateDateHistogramSortedByCount(string $direction, array $expected): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation(new DateHistogramAggregation('histogram', 'releaseDate', DateHistogramAggregation::PER_MONTH, new FieldSorting('_count', $direction)));

        $hydrator = new ElasticsearchEntityAggregatorHydrator(static::createStub(DefinitionInstanceRegistry::class));
        $result = $hydrator->hydrate(new ProductDefinition(), $criteria, Context::createDefaultContext(), [
            'aggregations' => [
                'histogram' => ['buckets' => [
                    ['key' => ['histogram.key' => '2019-01-01 00:00:00'], 'doc_count' => 2],
                    ['key' => ['histogram.key' => '2019-02-01 00:00:00'], 'doc_count' => 1],
                    ['key' => ['histogram.key' => '2019-03-01 00:00:00'], 'doc_count' => 3],
                ]],
            ],
        ]);

        static::assertEquals(new DateHistogramResult('histogram', $expected), $result->get('histogram'));
    }

    /**
     * @return iterable<string, array{string, list<Bucket>}>
     */
    public static function dateHistogramSortedByCountProvider(): iterable
    {
        yield 'fullest interval first' => [
            FieldSorting::DESCENDING,
            [new Bucket('2019-03-01 00:00:00', 3, null), new Bucket('2019-01-01 00:00:00', 2, null), new Bucket('2019-02-01 00:00:00', 1, null)],
        ];
        yield 'emptiest interval first' => [
            FieldSorting::ASCENDING,
            [new Bucket('2019-02-01 00:00:00', 1, null), new Bucket('2019-01-01 00:00:00', 2, null), new Bucket('2019-03-01 00:00:00', 3, null)],
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    #[DataProvider('metricAggregationProvider')]
    public function testHydrateMetricAggregation(Aggregation $aggregation, array $response, AggregationResult $expected): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation($aggregation);

        $hydrator = new ElasticsearchEntityAggregatorHydrator(static::createStub(DefinitionInstanceRegistry::class));
        $result = $hydrator->hydrate(new ProductDefinition(), $criteria, Context::createDefaultContext(), [
            'aggregations' => [$aggregation->getName() => $response],
        ]);

        static::assertEquals($expected, $result->get($aggregation->getName()));
    }

    /**
     * @return iterable<string, array{0: Aggregation, 1: array<string, mixed>, 2: AggregationResult}>
     */
    public static function metricAggregationProvider(): iterable
    {
        $stats = ['count' => 3, 'min' => 10.0, 'max' => 30.0, 'avg' => 20.0, 'sum' => 60.0];

        yield 'stats' => [
            new StatsAggregation('agg', 'stock'),
            $stats,
            new StatsResult('agg', 10.0, 30.0, 20.0, 60.0),
        ];
        yield 'stats on a nested field' => [
            new StatsAggregation('agg', 'visibilities.visibility'),
            ['doc_count' => 3, 'agg' => $stats],
            new StatsResult('agg', 10.0, 30.0, 20.0, 60.0),
        ];
        yield 'stats named like one of its values' => [
            new StatsAggregation('max', 'stock'),
            $stats,
            new StatsResult('max', 10.0, 30.0, 20.0, 60.0),
        ];
        yield 'avg' => [
            new AvgAggregation('agg', 'stock'),
            ['value' => 20.0],
            new AvgResult('agg', 20.0),
        ];
        yield 'avg on a nested field' => [
            new AvgAggregation('agg', 'visibilities.visibility'),
            ['doc_count' => 3, 'agg' => ['value' => 20.0]],
            new AvgResult('agg', 20.0),
        ];
        yield 'count' => [
            new CountAggregation('agg', 'stock'),
            ['value' => 3],
            new CountResult('agg', 3),
        ];
        yield 'count on a nested field' => [
            new CountAggregation('agg', 'visibilities.visibility'),
            ['doc_count' => 3, 'agg' => ['value' => 3]],
            new CountResult('agg', 3),
        ];
        yield 'count named like its value' => [
            new CountAggregation('value', 'stock'),
            ['value' => 3],
            new CountResult('value', 3),
        ];
        yield 'max' => [
            new MaxAggregation('agg', 'stock'),
            ['value' => 30.0],
            new MaxResult('agg', 30.0),
        ];
        yield 'max on a nested field' => [
            new MaxAggregation('agg', 'visibilities.visibility'),
            ['doc_count' => 3, 'agg' => ['value' => 30.0]],
            new MaxResult('agg', 30.0),
        ];
        yield 'min' => [
            new MinAggregation('agg', 'stock'),
            ['value' => 10.0],
            new MinResult('agg', 10.0),
        ];
        yield 'min on a nested field' => [
            new MinAggregation('agg', 'visibilities.visibility'),
            ['doc_count' => 3, 'agg' => ['value' => 10.0]],
            new MinResult('agg', 10.0),
        ];
        yield 'sum' => [
            new SumAggregation('agg', 'stock'),
            ['value' => 60.0],
            new SumResult('agg', 60.0),
        ];
        yield 'sum on a nested field' => [
            new SumAggregation('agg', 'visibilities.visibility'),
            ['doc_count' => 3, 'agg' => ['value' => 60.0]],
            new SumResult('agg', 60.0),
        ];
    }
}
