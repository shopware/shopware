<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MinAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MaxResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MinResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\StatsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregatorHydrator;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchEntityAggregatorHydrator::class)]
class ElasticsearchEntityAggregatorHydratorDateMetricTest extends TestCase
{
    /**
     * @param array<string, mixed> $response
     */
    #[DataProvider('dateMetricProvider')]
    public function testHydrateDateMetricAggregation(Aggregation $aggregation, array $response, AggregationResult $expected): void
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
    public static function dateMetricProvider(): iterable
    {
        yield 'max on a date field returns the date in storage format' => [
            new MaxAggregation('agg', 'createdAt'),
            ['value' => 1733961540000.0, 'value_as_string' => '2024-12-11 23:59:00.000'],
            new MaxResult('agg', '2024-12-11 23:59:00.000'),
        ];
        yield 'min on a date field returns the date in storage format' => [
            new MinAggregation('agg', 'createdAt'),
            ['value' => 1546337460000.0, 'value_as_string' => '2019-01-01 10:11:00.000'],
            new MinResult('agg', '2019-01-01 10:11:00.000'),
        ];
        yield 'stats on a date field returns min and max in storage format' => [
            new StatsAggregation('agg', 'createdAt'),
            [
                'count' => 2,
                'min' => 1546337460000.0,
                'max' => 1733961540000.0,
                'avg' => 1640149500000.0,
                'sum' => 3280299000000.0,
                'min_as_string' => '2019-01-01 10:11:00.000',
                'max_as_string' => '2024-12-11 23:59:00.000',
                'avg_as_string' => '2021-12-22 05:05:00.000',
                'sum_as_string' => '2073-12-12 10:10:00.000',
            ],
            new StatsResult('agg', '2019-01-01 10:11:00.000', '2024-12-11 23:59:00.000', 1640149500000.0, 3280299000000.0),
        ];
        yield 'max on a boolean field keeps the numeric value' => [
            new MaxAggregation('agg', 'shippingFree'),
            ['value' => 1.0, 'value_as_string' => 'true'],
            new MaxResult('agg', 1.0),
        ];
        yield 'min on a boolean field keeps the numeric value' => [
            new MinAggregation('agg', 'shippingFree'),
            ['value' => 0.0, 'value_as_string' => 'false'],
            new MinResult('agg', 0.0),
        ];
        yield 'stats on a boolean field keeps the numeric min and max' => [
            new StatsAggregation('agg', 'shippingFree'),
            [
                'count' => 2,
                'min' => 0.0,
                'max' => 1.0,
                'avg' => 0.5,
                'sum' => 1.0,
                'min_as_string' => false,
                'max_as_string' => true,
                'avg_as_string' => true,
                'sum_as_string' => true,
            ],
            new StatsResult('agg', 0.0, 1.0, 0.5, 1.0),
        ];
        yield 'max on a numeric field keeps the numeric value' => [
            new MaxAggregation('agg', 'stock'),
            ['value' => 30.0],
            new MaxResult('agg', 30.0),
        ];
        yield 'max on a date field without matches stays null' => [
            new MaxAggregation('agg', 'createdAt'),
            ['value' => null],
            new MaxResult('agg', null),
        ];
        yield 'stats on a date field without matches stays null' => [
            new StatsAggregation('agg', 'createdAt'),
            ['count' => 0, 'min' => null, 'max' => null, 'avg' => null, 'sum' => 0.0],
            new StatsResult('agg', null, null, null, 0.0),
        ];
    }
}
