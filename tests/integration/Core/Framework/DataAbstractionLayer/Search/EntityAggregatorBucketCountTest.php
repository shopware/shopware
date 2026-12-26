<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Search;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\EntityAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\BucketResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\DateHistogramResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\CountResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\EntityResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class EntityAggregatorBucketCountTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const JANUARY = '2024-01-01 00:00:00';

    private const FEBRUARY = '2024-02-01 00:00:00';

    private const PROPERTY_YEAR = '2023-01-01 00:00:00';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'p1'))->price(100)->manufacturer('m1')->releaseDate('2024-01-10 10:00:00')->property('red', 'color')->property('xl', 'size')->categories(['c1', 'c2'])->build(),
            (new ProductBuilder($this->ids, 'p2'))->price(100)->manufacturer('m2')->releaseDate('2024-01-25 10:00:00')->property('red', 'color')->build(),
            (new ProductBuilder($this->ids, 'p3'))->price(100)->manufacturer('m2')->releaseDate('2024-02-20 10:00:00')->property('blue', 'color')->property('xl', 'size')->property('s', 'size')->category('c1')->build(),
            (new ProductBuilder($this->ids, 'p4'))->price(100)->manufacturer('m2')->releaseDate('2024-02-20 10:00:00')->build(),
            (new ProductBuilder($this->ids, 'p5'))->price(100)->manufacturer('m3')->releaseDate('2024-02-20 10:00:00')->property('blue', 'color')->build(),
        ], Context::createDefaultContext());

        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE property_group_option SET created_at = :createdAt WHERE id IN (:ids)',
            ['createdAt' => '2023-06-15 10:00:00.000', 'ids' => $this->ids->getByteList(['red', 'xl', 'blue', 's'])],
            ['ids' => ArrayParameterType::BINARY],
        );
    }

    /**
     * @param list<string> $products
     * @param array<string, mixed> $expected
     */
    #[DataProvider('termsProvider')]
    public function testTermsBucketCountIsTheNumberOfProducts(Aggregation $aggregation, array $products, array $expected): void
    {
        static::assertSame($expected, $this->aggregate($aggregation, $products));
    }

    public static function termsProvider(): \Generator
    {
        $all = ['p1', 'p2', 'p3', 'p4', 'p5'];

        yield 'to-many metric child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, new CountAggregation('properties', 'properties.id')),
            $all,
            ['m1' => [1, 2], 'm2' => [3, 4], 'm3' => [1, 1]],
        ];

        yield 'to-many metric child of a to-many parent' => [
            new TermsAggregation('groups', 'properties.groupId', null, null, new CountAggregation('categories', 'categories.id')),
            $all,
            ['' => [1, 0], 'color' => [4, 2], 'size' => [3, 2]],
        ];

        yield 'to-many metric child of a versioned to-many parent' => [
            new TermsAggregation('categories', 'categories.id', null, null, new CountAggregation('properties', 'properties.id')),
            $all,
            ['' => [3, 2], 'c1' => [2, 4], 'c2' => [1, 2]],
        ];

        yield 'to-many terms child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, new TermsAggregation('properties', 'properties.id')),
            $all,
            [
                'm1' => [1, ['red' => [1, null], 'xl' => [1, null]]],
                'm2' => [3, ['' => [1, null], 'blue' => [1, null], 'red' => [1, null], 's' => [1, null], 'xl' => [1, null]]],
                'm3' => [1, ['blue' => [1, null]]],
            ],
        ];

        yield 'to-many entity child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, new EntityAggregation('properties', 'properties.id', 'property_group_option')),
            $all,
            ['m1' => [1, ['red', 'xl']], 'm2' => [3, ['blue', 'red', 's', 'xl']], 'm3' => [1, ['blue']]],
        ];

        yield 'to-many date histogram child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, new DateHistogramAggregation('created', 'properties.createdAt', DateHistogramAggregation::PER_YEAR)),
            ['p1', 'p2', 'p3', 'p5'],
            ['m1' => [1, [self::PROPERTY_YEAR => [2, null]]], 'm2' => [2, [self::PROPERTY_YEAR => [4, null]]], 'm3' => [1, [self::PROPERTY_YEAR => [1, null]]]],
        ];

        yield 'same-association child' => [
            new TermsAggregation('properties', 'properties.id', null, null, new TermsAggregation('groups', 'properties.groupId')),
            $all,
            [
                '' => [1, ['' => [1, null]]],
                'blue' => [2, ['color' => [2, null]]],
                'red' => [2, ['color' => [2, null]]],
                's' => [1, ['size' => [1, null]]],
                'xl' => [2, ['size' => [2, null]]],
            ],
        ];

        yield 'to-one child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, new TermsAggregation('names', 'manufacturer.name')),
            $all,
            ['m1' => [1, ['m1' => [1, null]]], 'm2' => [3, ['m2' => [3, null]]], 'm3' => [1, ['m3' => [1, null]]]],
        ];

        yield 'own-field date histogram child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH)),
            $all,
            [
                'm1' => [1, [self::JANUARY => [1, null]]],
                'm2' => [3, [self::JANUARY => [1, null], self::FEBRUARY => [2, null]]],
                'm3' => [1, [self::FEBRUARY => [1, null]]],
            ],
        ];

        yield 'limit with own-field date histogram child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', 1, new FieldSorting('_count', FieldSorting::DESCENDING), new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH)),
            $all,
            ['m2' => [3, [self::JANUARY => [1, null], self::FEBRUARY => [2, null]]]],
        ];

        yield 'limit with to-many terms child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', 1, new FieldSorting('_count', FieldSorting::DESCENDING), new TermsAggregation('properties', 'properties.id')),
            $all,
            ['m2' => [3, ['' => [1, null], 'blue' => [1, null], 'red' => [1, null], 's' => [1, null], 'xl' => [1, null]]]],
        ];

        yield 'limit with to-many entity child' => [
            new TermsAggregation('manufacturers', 'manufacturerId', 1, new FieldSorting('_count', FieldSorting::DESCENDING), new EntityAggregation('properties', 'properties.id', 'property_group_option')),
            $all,
            ['m2' => [3, ['blue', 'red', 's', 'xl']]],
        ];

        yield 'filtered parent with to-many terms child' => [
            new FilterAggregation(
                'filtered',
                new TermsAggregation('manufacturers', 'manufacturerId', null, null, new TermsAggregation('properties', 'properties.id')),
                [new EqualsAnyFilter('productNumber', ['p1', 'p2', 'p3'])]
            ),
            $all,
            [
                'm1' => [1, ['red' => [1, null], 'xl' => [1, null]]],
                'm2' => [2, ['blue' => [1, null], 'red' => [1, null], 's' => [1, null], 'xl' => [1, null]]],
            ],
        ];

        yield 'filtered to-many terms child' => [
            new TermsAggregation(
                'manufacturers',
                'manufacturerId',
                null,
                null,
                new FilterAggregation('filtered', new TermsAggregation('properties', 'properties.id'), [new EqualsAnyFilter('productNumber', ['p1', 'p2', 'p3'])])
            ),
            $all,
            [
                'm1' => [1, ['red' => [1, null], 'xl' => [1, null]]],
                'm2' => [2, ['blue' => [1, null], 'red' => [1, null], 's' => [1, null], 'xl' => [1, null]]],
            ],
        ];

        yield 'to-many grandchild' => [
            new TermsAggregation(
                'manufacturers',
                'manufacturerId',
                null,
                null,
                new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, null, new TermsAggregation('properties', 'properties.id'))
            ),
            $all,
            [
                'm1' => [1, [self::JANUARY => [1, ['red' => [1, null], 'xl' => [1, null]]]]],
                'm2' => [3, [
                    self::JANUARY => [1, ['red' => [1, null]]],
                    self::FEBRUARY => [2, ['' => [1, null], 'blue' => [1, null], 's' => [1, null], 'xl' => [1, null]]],
                ]],
                'm3' => [1, [self::FEBRUARY => [1, ['blue' => [1, null]]]]],
            ],
        ];
    }

    /**
     * @param list<string> $products
     * @param array<string, mixed> $expected
     */
    #[DataProvider('dateHistogramProvider')]
    public function testDateHistogramBucketCountIsTheNumberOfProducts(Aggregation $aggregation, array $products, array $expected): void
    {
        static::assertSame($expected, $this->aggregate($aggregation, $products));
    }

    public static function dateHistogramProvider(): \Generator
    {
        $all = ['p1', 'p2', 'p3', 'p4', 'p5'];

        yield 'to-many metric child' => [
            new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, null, new CountAggregation('properties', 'properties.id')),
            $all,
            [self::JANUARY => [2, 2], self::FEBRUARY => [3, 3]],
        ];

        yield 'to-many terms child' => [
            new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, null, new TermsAggregation('properties', 'properties.id')),
            $all,
            [
                self::JANUARY => [2, ['red' => [2, null], 'xl' => [1, null]]],
                self::FEBRUARY => [3, ['' => [1, null], 'blue' => [2, null], 's' => [1, null], 'xl' => [1, null]]],
            ],
        ];

        yield 'to-many entity child' => [
            new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, null, new EntityAggregation('properties', 'properties.id', 'property_group_option')),
            $all,
            [self::JANUARY => [2, ['red', 'xl']], self::FEBRUARY => [3, ['blue', 's', 'xl']]],
        ];

        yield 'to-many date histogram child' => [
            new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, null, new DateHistogramAggregation('created', 'properties.createdAt', DateHistogramAggregation::PER_YEAR)),
            ['p1', 'p2', 'p3', 'p5'],
            [self::JANUARY => [2, [self::PROPERTY_YEAR => [3, null]]], self::FEBRUARY => [2, [self::PROPERTY_YEAR => [4, null]]]],
        ];

        yield 'same-association child' => [
            new DateHistogramAggregation('created', 'properties.createdAt', DateHistogramAggregation::PER_YEAR, null, new CountAggregation('groups', 'properties.groupId')),
            ['p1', 'p2', 'p3', 'p5'],
            [self::PROPERTY_YEAR => [7, 2]],
        ];

        yield 'to-one child' => [
            new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, null, new TermsAggregation('manufacturers', 'manufacturerId')),
            $all,
            [self::JANUARY => [2, ['m1' => [1, null], 'm2' => [1, null]]], self::FEBRUARY => [3, ['m2' => [2, null], 'm3' => [1, null]]]],
        ];

        yield 'to-one child with a to-many grandchild' => [
            new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, null, new TermsAggregation('manufacturers', 'manufacturerId', null, null, new TermsAggregation('properties', 'properties.id'))),
            $all,
            [
                self::JANUARY => [2, ['m1' => [1, ['red' => [1, null], 'xl' => [1, null]]], 'm2' => [1, ['red' => [1, null]]]]],
                self::FEBRUARY => [3, ['m2' => [2, ['' => [1, null], 'blue' => [1, null], 's' => [1, null], 'xl' => [1, null]]], 'm3' => [1, ['blue' => [1, null]]]]],
            ],
        ];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('repeatedFormatProvider')]
    public function testDateHistogramFormatThatRepeatsKeepsOneBucketPerInterval(Aggregation $aggregation, array $expected): void
    {
        static::assertSame($expected, $this->bucketList($this->fetch($aggregation, ['p1', 'p2', 'p3', 'p4', 'p5'])));
    }

    public static function repeatedFormatProvider(): \Generator
    {
        $histogram = new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, null, new TermsAggregation('properties', 'properties.id'), 'Y');

        yield 'top level' => [
            $histogram,
            [
                ['2024', 2, ['red' => [2, null], 'xl' => [1, null]]],
                ['2024', 3, ['' => [1, null], 'blue' => [2, null], 's' => [1, null], 'xl' => [1, null]]],
            ],
        ];

        yield 'inside a terms aggregation' => [
            new TermsAggregation('manufacturers', 'manufacturerId', 1, new FieldSorting('_count', FieldSorting::DESCENDING), $histogram),
            [
                ['m2', 3, [
                    ['2024', 1, ['red' => [1, null]]],
                    ['2024', 2, ['' => [1, null], 'blue' => [1, null], 's' => [1, null], 'xl' => [1, null]]],
                ]],
            ],
        ];
    }

    #[DataProvider('spellingProvider')]
    public function testTextKeysThatSqlGroupsTogetherFormOneBucket(Aggregation $aggregation, string $key): void
    {
        $this->createProducts([
            (new ProductBuilder($this->ids, 'n1'))->price(100)->name('McKenzie')->customField('color', 'Red')->property('red', 'color'),
            (new ProductBuilder($this->ids, 'n2'))->price(100)->name('Mckenzie')->customField('color', 'red')->property('xl', 'size'),
            (new ProductBuilder($this->ids, 'n3'))->price(100)->name('McKenzie ')->customField('color', 'red ')->property('blue', 'color'),
        ]);

        $buckets = $this->bucketList($this->fetch($aggregation, ['n1', 'n2', 'n3']));

        static::assertCount(1, $buckets);
        static::assertSame($key, mb_strtolower(trim($buckets[0][0])));
        static::assertSame([3, ['blue' => [1, null], 'red' => [1, null], 'xl' => [1, null]]], [$buckets[0][1], $buckets[0][2]]);
    }

    public static function spellingProvider(): \Generator
    {
        $properties = new TermsAggregation('properties', 'properties.id');

        yield 'translated name' => [new TermsAggregation('names', 'name', null, null, $properties), 'mckenzie'];
        yield 'translated name with a limit' => [new TermsAggregation('names', 'name', 1, null, $properties), 'mckenzie'];
        yield 'custom field' => [new TermsAggregation('colors', 'customFields.color', null, null, $properties), 'red'];
        yield 'custom field with a limit' => [new TermsAggregation('colors', 'customFields.color', 1, null, $properties), 'red'];
    }

    /**
     * @param list<string> $products
     * @param array<int, mixed> $stocks
     */
    #[DataProvider('floatKeyProvider')]
    public function testLimitedTermsOnAFloatFieldWithABucketChild(bool $inheritance, array $products, array $stocks): void
    {
        $this->createProducts([
            (new ProductBuilder($this->ids, 'r1'))->price(100)->stock(5),
            (new ProductBuilder($this->ids, 'r2'))->price(100)->stock(7),
            (new ProductBuilder($this->ids, 'rp'))->price(100)->stock(1),
            (new ProductBuilder($this->ids, 'rv'))->price(100)->stock(2)->parent('rp'),
        ]);

        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE product SET rating_average = 4.3 WHERE id IN (:ids)',
            ['ids' => $this->ids->getByteList(['r1', 'r2', 'rp'])],
            ['ids' => ArrayParameterType::BINARY],
        );

        $context = Context::createDefaultContext();
        $context->setConsiderInheritance($inheritance);

        $buckets = $this->bucketList($this->fetch(
            new TermsAggregation('ratings', 'ratingAverage', 1, null, new TermsAggregation('stocks', 'stock')),
            $products,
            $context,
        ));

        static::assertCount(1, $buckets);
        static::assertEqualsWithDelta(4.3, (float) $buckets[0][0], 0.0001);
        static::assertSame([2, $stocks], [$buckets[0][1], $buckets[0][2]]);
    }

    public static function floatKeyProvider(): \Generator
    {
        yield 'own values' => [false, ['r1', 'r2'], ['5' => [1, null], '7' => [1, null]]];
        yield 'inherited value' => [true, ['rp', 'rv'], ['1' => [1, null], '2' => [1, null]]];
    }

    public function testLimitedTermsOnAJsonListFieldWithABucketChild(): void
    {
        $this->createProducts([
            (new ProductBuilder($this->ids, 'j1'))->price(100)->stock(5)->tag('t1'),
            (new ProductBuilder($this->ids, 'j2'))->price(100)->stock(7)->tag('t1'),
            (new ProductBuilder($this->ids, 'j3'))->price(100)->stock(9)->tag('t2'),
        ]);

        $buckets = $this->bucketList($this->fetch(
            new TermsAggregation('tags', 'tagIds', 1, new FieldSorting('_count', FieldSorting::DESCENDING), new TermsAggregation('stocks', 'stock')),
            ['j1', 'j2', 'j3'],
        ));

        static::assertCount(1, $buckets);
        static::assertStringContainsString($this->ids->get('t1'), $buckets[0][0]);
        static::assertSame([2, ['5' => [1, null], '7' => [1, null]]], [$buckets[0][1], $buckets[0][2]]);
    }

    /**
     * @param list<array{string, int}> $expected
     */
    #[DataProvider('countSortingProvider')]
    public function testSortingByCountOrdersBucketsByTheirFinalCount(Aggregation $aggregation, array $expected): void
    {
        $this->createProducts([
            (new ProductBuilder($this->ids, 's1'))->price(100)->stock(1)->manufacturer('sa')->releaseDate('2024-03-05 10:00:00')->property('a1', 'sort'),
            (new ProductBuilder($this->ids, 's2'))->price(100)->stock(2)->manufacturer('sa')->releaseDate('2024-03-05 10:00:00')->property('a2', 'sort'),
            (new ProductBuilder($this->ids, 's3'))->price(100)->stock(3)->manufacturer('sa')->releaseDate('2024-03-05 10:00:00')->property('a3', 'sort'),
            (new ProductBuilder($this->ids, 's4'))->price(100)->stock(5)->manufacturer('sb')->releaseDate('2024-04-05 10:00:00')->property('b1', 'sort'),
            (new ProductBuilder($this->ids, 's5'))->price(100)->stock(5)->manufacturer('sb')->releaseDate('2024-04-05 10:00:00')->property('b1', 'sort'),
        ]);

        $buckets = $this->bucketList($this->fetch($aggregation, ['s1', 's2', 's3', 's4', 's5']));

        static::assertSame($expected, array_map(static fn (array $bucket): array => [$bucket[0], $bucket[1]], $buckets));
    }

    public static function countSortingProvider(): \Generator
    {
        $byCount = new FieldSorting('_count', FieldSorting::DESCENDING);
        $stocks = new TermsAggregation('stocks', 'stock');

        yield 'limited terms with a to-many child' => [new TermsAggregation('manufacturers', 'manufacturerId', 2, $byCount, new TermsAggregation('properties', 'properties.id')), [['sa', 3], ['sb', 2]]];
        yield 'unlimited terms with a terms child' => [new TermsAggregation('manufacturers', 'manufacturerId', null, $byCount, $stocks), [['sa', 3], ['sb', 2]]];
        yield 'unlimited terms with a terms child, ascending' => [new TermsAggregation('manufacturers', 'manufacturerId', null, new FieldSorting('_count', FieldSorting::ASCENDING), $stocks), [['sb', 2], ['sa', 3]]];
        yield 'date histogram with a terms child' => [
            new DateHistogramAggregation('released', 'releaseDate', DateHistogramAggregation::PER_MONTH, $byCount, $stocks),
            [['2024-03-01 00:00:00', 3], ['2024-04-01 00:00:00', 2]],
        ];
    }

    /**
     * @param list<string> $products
     *
     * @return array<string, mixed>
     */
    private function aggregate(Aggregation $aggregation, array $products): array
    {
        $normalized = $this->normalize($this->fetch($aggregation, $products));
        static::assertIsArray($normalized);

        return $normalized;
    }

    /**
     * @param list<string> $products
     */
    private function fetch(Aggregation $aggregation, array $products, ?Context $context = null): ?AggregationResult
    {
        $criteria = new Criteria($this->ids->getList($products));
        $criteria->addAggregation($aggregation);

        return static::getContainer()->get(EntityAggregatorInterface::class)
            ->aggregate(static::getContainer()->get(ProductDefinition::class), $criteria, $context ?? Context::createDefaultContext())
            ->first();
    }

    /**
     * @param list<ProductBuilder> $products
     */
    private function createProducts(array $products): void
    {
        static::getContainer()->get('product.repository')->create(
            array_map(static fn (ProductBuilder $product): array => $product->build(), $products),
            Context::createDefaultContext()
        );
    }

    /**
     * @return list<array{string, int, mixed}>
     */
    private function bucketList(?AggregationResult $result): array
    {
        static::assertInstanceOf(BucketResult::class, $result);

        return array_map(fn (Bucket $bucket): array => [
            $this->keyName((string) $bucket->getKey()),
            $bucket->getCount(),
            $bucket->getResult() instanceof DateHistogramResult ? $this->bucketList($bucket->getResult()) : $this->normalize($bucket->getResult()),
        ], $result->getBuckets());
    }

    private function normalize(?AggregationResult $result): mixed
    {
        if ($result instanceof BucketResult) {
            $buckets = [];
            foreach ($result->getBuckets() as $bucket) {
                $buckets[$this->keyName((string) $bucket->getKey())] = [$bucket->getCount(), $this->normalize($bucket->getResult())];
            }
            ksort($buckets);

            return $buckets;
        }

        if ($result instanceof EntityResult) {
            $names = array_map($this->keyName(...), $result->getEntities()->getIds());
            sort($names);

            return $names;
        }

        if ($result instanceof CountResult) {
            return $result->getCount();
        }

        return null;
    }

    private function keyName(string $key): string
    {
        return $this->ids->getKey($key) ?? $key;
    }
}
