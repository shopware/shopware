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
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\BucketResult;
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
            (new ProductBuilder($this->ids, 'p2'))->price(100)->manufacturer('m2')->releaseDate('2024-01-10 10:00:00')->property('red', 'color')->build(),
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
    }

    /**
     * @param list<string> $products
     *
     * @return array<string, mixed>
     */
    private function aggregate(Aggregation $aggregation, array $products): array
    {
        $criteria = new Criteria($this->ids->getList($products));
        $criteria->addAggregation($aggregation);

        $result = static::getContainer()->get(EntityAggregatorInterface::class)
            ->aggregate(static::getContainer()->get(ProductDefinition::class), $criteria, Context::createDefaultContext())
            ->first();

        $normalized = $this->normalize($result);
        static::assertIsArray($normalized);

        return $normalized;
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
