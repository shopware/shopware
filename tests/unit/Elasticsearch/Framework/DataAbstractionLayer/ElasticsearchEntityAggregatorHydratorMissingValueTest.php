<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\SumAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\SumResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregatorHydrator;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchEntityAggregatorHydrator::class)]
class ElasticsearchEntityAggregatorHydratorMissingValueTest extends TestCase
{
    /**
     * @param array<string, mixed> $response
     */
    #[DataProvider('missingValueProvider')]
    public function testHydratesTheMissingValueBucketWithAnEmptyKey(Aggregation $aggregation, array $response, TermsResult $expected): void
    {
        $criteria = new Criteria();
        $criteria->addAggregation($aggregation);

        $hydrator = new ElasticsearchEntityAggregatorHydrator(static::createStub(DefinitionInstanceRegistry::class));
        $result = $hydrator->hydrate(new ProductDefinition(), $criteria, Context::createDefaultContext(), [
            'aggregations' => [$aggregation->getName() => $response],
        ]);

        static::assertEquals($expected, $result->get($expected->getName()));
    }

    /**
     * @return iterable<string, array{Aggregation, array<string, mixed>, TermsResult}>
     */
    public static function missingValueProvider(): iterable
    {
        $terms = ['buckets' => [['key' => 'a', 'doc_count' => 3], ['key' => 'b', 'doc_count' => 1]]];

        yield 'inserted by document count' => [
            new TermsAggregation('agg', 'field'),
            ['doc_count' => 6, 'agg' => $terms, 'agg.missing' => ['doc_count' => 2]],
            new TermsResult('agg', [new Bucket('a', 3, null), new Bucket('', 2, null), new Bucket('b', 1, null)]),
        ];

        yield 'inserted before buckets with the same document count' => [
            new TermsAggregation('agg', 'field'),
            ['doc_count' => 5, 'agg' => $terms, 'agg.missing' => ['doc_count' => 1]],
            new TermsResult('agg', [new Bucket('a', 3, null), new Bucket('', 1, null), new Bucket('b', 1, null)]),
        ];

        yield 'cut to the limit' => [
            new TermsAggregation('agg', 'field', 2),
            ['doc_count' => 6, 'agg' => $terms, 'agg.missing' => ['doc_count' => 2]],
            new TermsResult('agg', [new Bucket('a', 3, null), new Bucket('', 2, null)]),
        ];

        yield 'no bucket without documents' => [
            new TermsAggregation('agg', 'field'),
            ['doc_count' => 4, 'agg' => $terms, 'agg.missing' => ['doc_count' => 0]],
            new TermsResult('agg', [new Bucket('a', 3, null), new Bucket('b', 1, null)]),
        ];

        yield 'no bucket without a missing aggregation' => [
            new TermsAggregation('agg', 'properties.id'),
            ['doc_count' => 4, 'agg' => $terms],
            new TermsResult('agg', [new Bucket('a', 3, null), new Bucket('b', 1, null)]),
        ];

        yield 'sub-aggregation' => [
            new TermsAggregation('agg', 'field', null, null, new SumAggregation('sum', 'stock')),
            [
                'doc_count' => 3,
                'agg' => ['buckets' => [['key' => 'a', 'doc_count' => 2, 'sum' => ['value' => 4.0]]]],
                'agg.missing' => ['doc_count' => 1, 'sum' => ['value' => 5.0]],
            ],
            new TermsResult('agg', [
                new Bucket('a', 2, new SumResult('sum', 4.0)),
                new Bucket('', 1, new SumResult('sum', 5.0)),
            ]),
        ];

        $null = ['key' => ['agg.sorting' => null, 'agg.key' => null], 'doc_count' => 2];
        $a = ['key' => ['agg.sorting' => 'a', 'agg.key' => 'a'], 'doc_count' => 3];
        $b = ['key' => ['agg.sorting' => 'b', 'agg.key' => 'b'], 'doc_count' => 1];

        yield 'null key first when sorted ascending' => [
            new TermsAggregation('agg', 'field', null, new FieldSorting('field', FieldSorting::ASCENDING)),
            ['buckets' => [$null, $a, $b]],
            new TermsResult('agg', [new Bucket('', 2, null), new Bucket('a', 3, null), new Bucket('b', 1, null)]),
        ];

        yield 'null key last when sorted descending' => [
            new TermsAggregation('agg', 'field', null, new FieldSorting('field', FieldSorting::DESCENDING)),
            ['buckets' => [$a, $b, $null]],
            new TermsResult('agg', [new Bucket('a', 3, null), new Bucket('b', 1, null), new Bucket('', 2, null)]),
        ];

        yield 'inside a filter aggregation' => [
            new FilterAggregation('filter', new TermsAggregation('agg', 'field'), [new EqualsFilter('stock', 1)]),
            ['doc_count' => 6, 'agg' => ['doc_count' => 6, 'agg' => $terms, 'agg.missing' => ['doc_count' => 2]]],
            new TermsResult('agg', [new Bucket('a', 3, null), new Bucket('', 2, null), new Bucket('b', 1, null)]),
        ];

        yield 'inside a filter aggregation with the same name' => [
            new FilterAggregation('agg', new TermsAggregation('agg', 'field'), [new EqualsFilter('stock', 1)]),
            ['doc_count' => 6, 'agg' => ['doc_count' => 6, 'agg' => $terms, 'agg.missing' => ['doc_count' => 2]]],
            new TermsResult('agg', [new Bucket('a', 3, null), new Bucket('', 2, null), new Bucket('b', 1, null)]),
        ];
    }
}
