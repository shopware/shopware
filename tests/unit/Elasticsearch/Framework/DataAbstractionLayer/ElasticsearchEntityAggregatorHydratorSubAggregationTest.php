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
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\BucketResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MaxResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\StatsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregatorHydrator;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchEntityAggregatorHydrator::class)]
class ElasticsearchEntityAggregatorHydratorSubAggregationTest extends TestCase
{
    /**
     * @param array<string, mixed> $response
     */
    #[DataProvider('wrappedSubAggregationProvider')]
    public function testSubAggregationIsReadThroughItsNestingWrappers(Aggregation $aggregation, array $response, string $expectedKey): void
    {
        $result = $this->hydrate($aggregation, $response);

        static::assertInstanceOf(BucketResult::class, $result);
        static::assertCount(1, $result->getBuckets());

        $bucket = $result->getBuckets()[0];
        static::assertSame($expectedKey, $bucket->getKey());
        static::assertSame(2, $bucket->getCount());

        $max = $bucket->getResult();
        static::assertInstanceOf(MaxResult::class, $max);
        static::assertSame(30.0, $max->getMax());
    }

    /**
     * @return iterable<string, array{Aggregation, array<string, mixed>, string}>
     */
    public static function wrappedSubAggregationProvider(): iterable
    {
        yield 'terms with a sub-aggregation behind a nested wrapper' => [
            new TermsAggregation('t', 'manufacturerId', null, null, new MaxAggregation('m', 'visibilities.visibility')),
            ['aggregations' => ['t' => ['buckets' => [
                ['key' => 'a', 'doc_count' => 2, 'm' => ['doc_count' => 8, 'm' => ['value' => 30.0]]],
            ]]]],
            'a',
        ];

        yield 'nested terms with a sub-aggregation behind reverse_nested and nested wrappers' => [
            new TermsAggregation('t', 'properties.id', null, null, new MaxAggregation('m', 'visibilities.visibility')),
            ['aggregations' => ['t' => ['doc_count' => 9, 't' => ['buckets' => [
                ['key' => 'a', 'doc_count' => 2, 'm' => ['doc_count' => 2, 'm' => ['doc_count' => 8, 'm' => ['value' => 30.0]]]],
            ]]]]],
            'a',
        ];

        yield 'sorted terms with a sub-aggregation behind a reverse_nested wrapper' => [
            new TermsAggregation('t', 'properties.id', null, new FieldSorting('properties.groupId'), new MaxAggregation('m', 'stock')),
            ['aggregations' => ['t' => ['doc_count' => 9, 't' => ['buckets' => [
                ['key' => ['t.sorting' => 'g', 't.key' => 'a'], 'doc_count' => 2, 'm' => ['doc_count' => 2, 'm' => ['value' => 30.0]]],
            ]]]]],
            'a',
        ];

        yield 'date histogram with a sub-aggregation behind a nested wrapper' => [
            new DateHistogramAggregation('t', 'releaseDate', DateHistogramAggregation::PER_DAY, null, new MaxAggregation('m', 'visibilities.visibility')),
            ['aggregations' => ['t' => ['buckets' => [
                ['key' => ['t.key' => '2019-01-01 00:00:00'], 'doc_count' => 2, 'm' => ['doc_count' => 8, 'm' => ['value' => 30.0]]],
            ]]]],
            '2019-01-01 00:00:00',
        ];

        yield 'terms with a sub-aggregation on its own level' => [
            new TermsAggregation('t', 'manufacturerId', null, null, new MaxAggregation('m', 'stock')),
            ['aggregations' => ['t' => ['buckets' => [
                ['key' => 'a', 'doc_count' => 2, 'm' => ['value' => 30.0]],
            ]]]],
            'a',
        ];
    }

    public function testStatsSubAggregationNamedLikeOneOfItsValuesIsNotTakenForAWrapper(): void
    {
        $result = $this->hydrate(
            new TermsAggregation('t', 'manufacturerId', null, null, new StatsAggregation('max', 'stock')),
            ['aggregations' => ['t' => ['buckets' => [
                ['key' => 'a', 'doc_count' => 2, 'max' => ['count' => 2, 'min' => 1.0, 'max' => 30.0, 'avg' => 15.5, 'sum' => 31.0]],
            ]]]],
        );

        static::assertInstanceOf(BucketResult::class, $result);

        $stats = $result->getBuckets()[0]->getResult();
        static::assertInstanceOf(StatsResult::class, $stats);
        static::assertSame(1.0, $stats->getMin());
        static::assertSame(30.0, $stats->getMax());
        static::assertSame(31.0, $stats->getSum());
    }

    /**
     * @param array<string, mixed> $response
     */
    private function hydrate(Aggregation $aggregation, array $response): ?AggregationResult
    {
        $criteria = new Criteria();
        $criteria->addAggregation($aggregation);

        $hydrator = new ElasticsearchEntityAggregatorHydrator(static::createStub(DefinitionInstanceRegistry::class));

        return $hydrator->hydrate(new ProductDefinition(), $criteria, Context::createDefaultContext(), $response)->get($aggregation->getName());
    }
}
