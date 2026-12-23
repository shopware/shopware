<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturerTranslation\ProductManufacturerTranslationDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\CriteriaQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityAggregator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\EntityAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\EntityScoreQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchTermInterpreter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Doctrine\FakeResultFactory;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntityAggregator::class)]
class EntityAggregatorBucketCountTest extends TestCase
{
    /**
     * @var list<array{sql: string, params: array<mixed>, joins: list<string>}>
     */
    private array $queries = [];

    /**
     * @var list<string>
     */
    private array $joins = [];

    #[DataProvider('metricChildProvider')]
    public function testMetricChildOnANewToManyAssociationCountsDistinctRows(Aggregation $aggregation, string $count): void
    {
        $this->aggregate($aggregation, [[]]);

        static::assertCount(1, $this->queries);
        static::assertStringContainsString($count . ' as `parent.count`', $this->queries[0]['sql']);
        static::assertStringContainsString('ORDER BY ' . $count . ' DESC', $this->queries[0]['sql']);
    }

    public static function metricChildProvider(): \Generator
    {
        $sorting = new FieldSorting('_count', FieldSorting::DESCENDING);

        yield 'terms' => [
            new TermsAggregation('parent', 'manufacturerId', null, $sorting, new MaxAggregation('child', 'categories.level')),
            'COUNT(DISTINCT `product`.`id`)',
        ];
        yield 'date histogram' => [
            new DateHistogramAggregation('parent', 'createdAt', DateHistogramAggregation::PER_MONTH, $sorting, new MaxAggregation('child', 'categories.level')),
            'COUNT(DISTINCT `product`.`id`)',
        ];
        yield 'to-many parent' => [
            new TermsAggregation('parent', 'visibilities.salesChannelId', null, $sorting, new MaxAggregation('child', 'categories.level')),
            'COUNT(DISTINCT `product`.`id`, IFNULL(`product.visibilities`.`id`, \'\'))',
        ];
    }

    /**
     * @param list<array<string, string>> $childRows
     */
    #[DataProvider('bucketChildProvider')]
    public function testBucketChildOnANewToManyAssociationCountsTheParentInASecondQuery(Aggregation $child, array $childRows): void
    {
        $manufacturers = $this->aggregate(
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, $child),
            [
                [['manufacturers.key' => 'm1', 'manufacturers.count' => '1']],
                array_map(static fn (array $row): array => ['manufacturers.key' => 'm1', 'manufacturers.count' => '1', ...$row], $childRows),
            ],
        );

        static::assertCount(2, $this->queries);
        static::assertSame(['manufacturerId'], $this->queries[0]['joins']);
        static::assertStringEndsWith('GROUP BY `product`.`product_manufacturer_id`', $this->queries[0]['sql']);
        static::assertStringNotContainsString('product.categories', $this->queries[0]['sql']);
        static::assertContains($child->getField(), $this->queries[1]['joins']);
        static::assertStringContainsString('product.categories', $this->queries[1]['sql']);

        static::assertInstanceOf(TermsResult::class, $manufacturers);
        static::assertSame([['m1', 1]], self::bucketCounts($manufacturers));
        static::assertNotNull($manufacturers->get('m1')?->getResult());
    }

    public static function bucketChildProvider(): \Generator
    {
        yield 'terms' => [
            new TermsAggregation('children', 'categories.id'),
            [['children.key' => Uuid::randomHex(), 'children.count' => '1'], ['children.key' => Uuid::randomHex(), 'children.count' => '1']],
        ];
        yield 'date histogram' => [
            new DateHistogramAggregation('children', 'categories.createdAt', DateHistogramAggregation::PER_DAY),
            [['children.key' => '2024-01-10 10:00:00', 'children.count' => '1'], ['children.key' => '2024-01-11 10:00:00', 'children.count' => '1']],
        ];
        yield 'entity' => [
            new EntityAggregation('children', 'categories.id', 'category'),
            [['children' => Uuid::randomHex()], ['children' => Uuid::randomHex()]],
        ];
    }

    #[DataProvider('singleQueryProvider')]
    public function testChildWithoutANewToManyAssociationNeedsOneQueryAndNoDistinctCount(Aggregation $aggregation): void
    {
        $this->aggregate($aggregation, [[]]);

        static::assertCount(1, $this->queries);
        static::assertStringNotContainsString('DISTINCT', $this->queries[0]['sql']);
        static::assertStringContainsString('COUNT(`product`.`id`) as `parent.count`', $this->queries[0]['sql']);
    }

    public static function singleQueryProvider(): \Generator
    {
        yield 'no child' => [new TermsAggregation('parent', 'manufacturerId')];
        yield 'same-association bucket child' => [new TermsAggregation('parent', 'categories.id', null, null, new TermsAggregation('child', 'categories.parentId'))];
        yield 'same-association metric child' => [new TermsAggregation('parent', 'categories.id', null, null, new MaxAggregation('child', 'categories.level'))];
        yield 'to-one bucket child' => [new TermsAggregation('parent', 'manufacturerId', null, null, new TermsAggregation('child', 'manufacturer.link'))];
        yield 'own-field bucket child' => [new TermsAggregation('parent', 'manufacturerId', null, null, new DateHistogramAggregation('child', 'createdAt', DateHistogramAggregation::PER_MONTH))];
        yield 'own-field metric child' => [new DateHistogramAggregation('parent', 'createdAt', DateHistogramAggregation::PER_MONTH, null, new MaxAggregation('child', 'stock'))];
        yield 'limit with metric child' => [new TermsAggregation('parent', 'manufacturerId', 2, null, new MaxAggregation('child', 'stock'))];
    }

    public function testParentLimitWithABucketChildLimitsParentBuckets(): void
    {
        $top = Uuid::randomHex();

        $manufacturers = $this->aggregate(
            new TermsAggregation('manufacturers', 'manufacturerId', 1, new FieldSorting('_count', FieldSorting::DESCENDING), new TermsAggregation('stocks', 'stock')),
            [
                [['manufacturers.key' => $top, 'manufacturers.count' => '3']],
                [
                    ['manufacturers.key' => $top, 'manufacturers.count' => '2', 'stocks.key' => '5', 'stocks.count' => '2'],
                    ['manufacturers.key' => $top, 'manufacturers.count' => '1', 'stocks.key' => '7', 'stocks.count' => '1'],
                ],
            ],
        );

        static::assertCount(2, $this->queries);
        static::assertStringContainsString('ORDER BY COUNT(`product`.`id`) DESC LIMIT 1', $this->queries[0]['sql']);
        static::assertStringContainsString('`product`.`product_manufacturer_id` IN (:bucketKeys)', $this->queries[1]['sql']);
        static::assertStringNotContainsString('LIMIT', $this->queries[1]['sql']);
        static::assertSame([Uuid::fromHexToBytes($top)], $this->queries[1]['params']['bucketKeys']);

        static::assertInstanceOf(TermsResult::class, $manufacturers);
        static::assertSame([[$top, 3]], self::bucketCounts($manufacturers));
        $stocks = $manufacturers->get($top)?->getResult();
        static::assertInstanceOf(TermsResult::class, $stocks);
        static::assertSame([['5', 2], ['7', 1]], self::bucketCounts($stocks));
    }

    public function testParentLimitKeepsTheBucketOfRowsWithoutAValue(): void
    {
        $this->aggregate(
            new TermsAggregation('manufacturers', 'manufacturerId', 2, null, new TermsAggregation('stocks', 'stock')),
            [
                [['manufacturers.key' => null, 'manufacturers.count' => '1'], ['manufacturers.key' => Uuid::randomHex(), 'manufacturers.count' => '1']],
                [],
            ],
        );

        static::assertStringContainsString('(`product`.`product_manufacturer_id` IS NULL OR `product`.`product_manufacturer_id` IN (:bucketKeys))', $this->queries[1]['sql']);
    }

    public function testParentLimitKeepsTheLimitOfANestedTermsAggregation(): void
    {
        $this->aggregate(
            new TermsAggregation('manufacturers', 'manufacturerId', 1, null, new TermsAggregation('categories', 'categories.id', 5)),
            [
                [['manufacturers.key' => Uuid::randomHex(), 'manufacturers.count' => '1']],
                [],
            ],
        );

        static::assertStringEndsWith('LIMIT 1', $this->queries[0]['sql']);
        static::assertStringEndsWith('LIMIT 5', $this->queries[1]['sql']);
    }

    public function testTextKeysAreGroupedByTheirCollationWeight(): void
    {
        $names = $this->aggregate(
            new TermsAggregation('names', 'name', null, null, new TermsAggregation('categories', 'categories.id')),
            [
                [['names.key' => 'McKenzie', 'names.match' => '0A0B', 'names.count' => '2']],
                [
                    ['names.key' => 'McKenzie', 'names.match' => '0A0B', 'names.count' => '1', 'categories.key' => Uuid::randomHex(), 'categories.count' => '1'],
                    ['names.key' => 'Mckenzie', 'names.match' => '0A0B', 'names.count' => '1', 'categories.key' => Uuid::randomHex(), 'categories.count' => '1'],
                ],
            ],
        );

        static::assertCount(2, $this->queries);
        foreach ($this->queries as $query) {
            static::assertStringContainsString('HEX(WEIGHT_STRING(RTRIM(MIN(', $query['sql']);
            static::assertStringContainsString('as `names.match`', $query['sql']);
        }

        static::assertInstanceOf(TermsResult::class, $names);
        static::assertSame([['McKenzie', 2]], self::bucketCounts($names));
        $categories = $names->get('McKenzie')?->getResult();
        static::assertInstanceOf(TermsResult::class, $categories);
        static::assertCount(2, $categories->getBuckets());
    }

    #[DataProvider('textKeyWithoutBucketChildProvider')]
    public function testTextKeysWithoutABucketChildKeepTheirQuery(Aggregation $aggregation): void
    {
        $this->aggregate($aggregation, [[]]);

        static::assertCount(1, $this->queries);
        static::assertStringNotContainsString('WEIGHT_STRING', $this->queries[0]['sql']);
    }

    public static function textKeyWithoutBucketChildProvider(): \Generator
    {
        yield 'no child' => [new TermsAggregation('names', 'name')];
        yield 'metric child' => [new TermsAggregation('names', 'name', null, null, new MaxAggregation('stock', 'stock'))];
    }

    public function testLimitedFloatKeysAreRestrictedByTheirTextValue(): void
    {
        $this->aggregate(
            new TermsAggregation('ratings', 'ratingAverage', 1, null, new TermsAggregation('stocks', 'stock')),
            [
                [['ratings.key' => '4.3', 'ratings.restrict' => '4.300000190734863', 'ratings.count' => '2']],
                [],
            ],
        );

        static::assertStringContainsString('MIN(CAST(`product`.`rating_average` AS CHAR(64))) as `ratings.restrict`', $this->queries[0]['sql']);
        static::assertStringContainsString('(CAST(`product`.`rating_average` AS CHAR) IN (:bucketKeys))', $this->queries[1]['sql']);
        static::assertStringNotContainsString('ratings.restrict', $this->queries[1]['sql']);
        static::assertSame(['4.300000190734863'], $this->queries[1]['params']['bucketKeys']);
    }

    /**
     * @param list<array{string, int}> $expected
     */
    #[DataProvider('countSortingProvider')]
    public function testBucketsAreSortedByTheirFinalCount(string $direction, array $expected): void
    {
        $manufacturers = $this->aggregate(
            new TermsAggregation('manufacturers', 'manufacturerId', null, new FieldSorting('_count', $direction), new TermsAggregation('categories', 'categories.id')),
            [
                [['manufacturers.key' => 'm1', 'manufacturers.count' => '3'], ['manufacturers.key' => 'm2', 'manufacturers.count' => '2']],
                [
                    ['manufacturers.key' => 'm2', 'manufacturers.count' => '2', 'categories.key' => 'c1', 'categories.count' => '2'],
                    ['manufacturers.key' => 'm1', 'manufacturers.count' => '1', 'categories.key' => 'c2', 'categories.count' => '1'],
                    ['manufacturers.key' => 'm1', 'manufacturers.count' => '1', 'categories.key' => 'c3', 'categories.count' => '1'],
                    ['manufacturers.key' => 'm1', 'manufacturers.count' => '1', 'categories.key' => 'c4', 'categories.count' => '1'],
                ],
            ],
        );

        static::assertInstanceOf(TermsResult::class, $manufacturers);
        static::assertSame($expected, self::bucketCounts($manufacturers));
    }

    public static function countSortingProvider(): \Generator
    {
        yield 'descending' => [FieldSorting::DESCENDING, [['m1', 3], ['m2', 2]]];
        yield 'ascending' => [FieldSorting::ASCENDING, [['m2', 2], ['m1', 3]]];
    }

    public function testParentBucketsMissingFromTheLimitedChildRowsAreLeftOut(): void
    {
        $manufacturers = $this->aggregate(
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, new TermsAggregation('categories', 'categories.id', 1)),
            [
                [['manufacturers.key' => 'm1', 'manufacturers.count' => '2'], ['manufacturers.key' => 'm2', 'manufacturers.count' => '1']],
                [['manufacturers.key' => 'm2', 'manufacturers.count' => '1', 'categories.key' => Uuid::randomHex(), 'categories.count' => '1']],
            ],
        );

        static::assertStringEndsWith('LIMIT 1', $this->queries[1]['sql']);
        static::assertInstanceOf(TermsResult::class, $manufacturers);
        static::assertSame([['m2', 1]], self::bucketCounts($manufacturers));
    }

    /**
     * @param list<list<array<string, string|null>>> $results
     */
    private function aggregate(Aggregation $aggregation, array $results): ?AggregationResult
    {
        $connection = static::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('executeQuery')->willReturnCallback(function (string $sql, array $params) use (&$results, $connection): Result {
            $this->queries[] = ['sql' => $sql, 'params' => $params, 'joins' => $this->joins];
            $this->joins = [];

            return FakeResultFactory::createResult(array_shift($results) ?? [], $connection);
        });

        $criteriaQueryBuilder = static::createStub(CriteriaQueryBuilder::class);
        $criteriaQueryBuilder->method('build')->willReturnArgument(0);

        $queryHelper = $this->getMockBuilder(EntityDefinitionQueryHelper::class)->onlyMethods(['resolveAccessor'])->getMock();
        $queryHelper->expects($this->atLeastOnce())->method('resolveAccessor')->willReturnCallback(function (string $accessor): void {
            $this->joins[] = $accessor;
        });

        $aggregator = new EntityAggregator(
            $connection,
            $queryHelper,
            static::createStub(DefinitionInstanceRegistry::class),
            $criteriaQueryBuilder,
            false,
            static::createStub(SearchTermInterpreter::class),
            static::createStub(EntityScoreQueryBuilder::class),
        );

        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductDefinition::class,
                ProductCategoryDefinition::class,
                CategoryDefinition::class,
                CategoryTranslationDefinition::class,
                ProductManufacturerDefinition::class,
                ProductManufacturerTranslationDefinition::class,
                ProductTranslationDefinition::class,
                ProductVisibilityDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        $criteria = new Criteria();
        $criteria->addAggregation($aggregation);

        return $aggregator
            ->aggregate($registry->get(ProductDefinition::class), $criteria, Context::createDefaultContext())
            ->first();
    }

    /**
     * @return list<array{string|null, int}>
     */
    private static function bucketCounts(TermsResult $result): array
    {
        return array_map(static fn (Bucket $bucket): array => [$bucket->getKey(), $bucket->getCount()], $result->getBuckets());
    }
}
