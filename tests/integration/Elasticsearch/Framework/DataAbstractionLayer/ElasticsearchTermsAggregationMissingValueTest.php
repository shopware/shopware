<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Framework\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\BeforeClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\SumAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\SumResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Elasticsearch\Product\ElasticsearchOptimizeSwitch;
use Shopware\Elasticsearch\Test\ElasticsearchTestTestBehaviour;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('framework')]
class ElasticsearchTermsAggregationMissingValueTest extends TestCase
{
    use BasicTestDataBehaviour;
    use ElasticsearchTestTestBehaviour;
    use KernelTestBehaviour;
    use QueueTestBehaviour;

    private const COMPARE_ALL = 'all';
    private const COMPARE_ORDERED = 'ordered';
    private const COMPARE_EMPTY_KEY = 'empty-key';

    private static ?IdsCollection $ids = null;

    #[BeforeClass]
    public static function startTransaction(): void
    {
        KernelLifecycleManager::getKernel()->getContainer()->get(Connection::class)->beginTransaction();
    }

    #[AfterClass]
    public static function rollbackTransaction(): void
    {
        KernelLifecycleManager::getKernel()->getContainer()->get(Connection::class)->rollBack();
        self::$ids = null;
    }

    #[DataProvider('aggregationProvider')]
    public function testElasticsearchReturnsTheSameBucketsAsTheDal(Aggregation $aggregation, string $compare): void
    {
        $ids = $this->getIndexedIds();
        $definition = static::getContainer()->get(ProductDefinition::class);
        $context = Context::createDefaultContext();

        $criteria = new Criteria($ids->prefixed('p'));
        $criteria->addAggregation($aggregation);
        $dal = static::getContainer()->get(EntityAggregatorInterface::class)->aggregate($definition, $criteria, $context)->get('agg');

        $criteria = new Criteria($ids->prefixed('p'));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addAggregation($aggregation);
        $es = $this->createEntityAggregator()->aggregate($definition, $criteria, $context)->get('agg');

        static::assertInstanceOf(TermsResult::class, $dal);
        static::assertInstanceOf(TermsResult::class, $es);
        static::assertNotNull($dal->get(''), 'The DAL result has no bucket for products without a value, the case does not test anything');

        static::assertSame(self::compare($dal, $compare), self::compare($es, $compare));
    }

    /**
     * @return iterable<string, array{Aggregation, string}>
     */
    public static function aggregationProvider(): iterable
    {
        yield 'root keyword field' => [
            new TermsAggregation('agg', 'manufacturerId'),
            self::COMPARE_ALL,
        ];

        yield 'root keyword field with a sub-aggregation' => [
            new TermsAggregation('agg', 'manufacturerId', null, null, new SumAggregation('stock', 'stock')),
            self::COMPARE_ALL,
        ];

        yield 'root date field' => [
            new TermsAggregation('agg', 'releaseDate'),
            self::COMPARE_EMPTY_KEY,
        ];

        yield 'root keyword field sorted ascending' => [
            new TermsAggregation('agg', 'manufacturerId', null, new FieldSorting('manufacturerId', FieldSorting::ASCENDING)),
            self::COMPARE_ORDERED,
        ];

        yield 'root keyword field sorted descending' => [
            new TermsAggregation('agg', 'manufacturerId', null, new FieldSorting('manufacturerId', FieldSorting::DESCENDING)),
            self::COMPARE_ORDERED,
        ];

        yield 'root keyword field sorted ascending with a limit' => [
            new TermsAggregation('agg', 'manufacturerId', 2, new FieldSorting('manufacturerId', FieldSorting::ASCENDING)),
            self::COMPARE_ORDERED,
        ];

        yield 'root keyword field inside a filter aggregation' => [
            new FilterAggregation('filter', new TermsAggregation('agg', 'manufacturerId'), [new RangeFilter('stock', [RangeFilter::GTE => 3])]),
            self::COMPARE_ALL,
        ];

        yield 'root keyword field inside a filter aggregation with the same name' => [
            new FilterAggregation('agg', new TermsAggregation('agg', 'manufacturerId'), [new RangeFilter('stock', [RangeFilter::GTE => 3])]),
            self::COMPARE_ALL,
        ];

        yield 'root keyword field inside a filter aggregation on a nested field' => [
            new FilterAggregation('filter', new TermsAggregation('agg', 'manufacturerId'), [new RangeFilter('stock', [RangeFilter::GTE => 2]), new EqualsFilter('properties.name', 'l')]),
            self::COMPARE_ALL,
        ];
    }

    public function testFilterOnTheSameFieldHasNoBucketForProductsWithoutAValue(): void
    {
        $ids = $this->getIndexedIds();
        $definition = static::getContainer()->get(ProductDefinition::class);
        $context = Context::createDefaultContext();

        $aggregation = new FilterAggregation(
            'filter',
            new TermsAggregation('agg', 'manufacturerId'),
            [new EqualsFilter('manufacturerId', $ids->get('m2'))]
        );

        $criteria = new Criteria($ids->prefixed('p'));
        $criteria->addAggregation($aggregation);
        $dal = static::getContainer()->get(EntityAggregatorInterface::class)->aggregate($definition, $criteria, $context)->get('agg');

        $criteria = new Criteria($ids->prefixed('p'));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addAggregation($aggregation);
        $es = $this->createEntityAggregator()->aggregate($definition, $criteria, $context)->get('agg');

        static::assertInstanceOf(TermsResult::class, $dal);
        static::assertInstanceOf(TermsResult::class, $es);
        static::assertNull($dal->get(''));
        static::assertSame(self::compare($dal, self::COMPARE_ALL), self::compare($es, self::COMPARE_ALL));
    }

    public function testTranslatedFieldCountsProductsWithoutAValueInTheWholeLanguageChain(): void
    {
        $ids = $this->getIndexedIds();
        $definition = static::getContainer()->get(ProductDefinition::class);
        $context = new Context(new SystemSource(), [], Defaults::CURRENCY, [$this->getDeDeLanguageId(), Defaults::LANGUAGE_SYSTEM]);

        $aggregation = new TermsAggregation('agg', 'metaTitle');

        $criteria = new Criteria($ids->prefixed('p'));
        $criteria->addAggregation($aggregation);
        $dal = static::getContainer()->get(EntityAggregatorInterface::class)->aggregate($definition, $criteria, $context)->get('agg');

        $criteria = new Criteria($ids->prefixed('p'));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addAggregation($aggregation);
        $es = $this->createEntityAggregator()->aggregate($definition, $criteria, $context)->get('agg');

        static::assertInstanceOf(TermsResult::class, $dal);
        static::assertInstanceOf(TermsResult::class, $es);
        static::assertSame(5, $dal->get('')?->getCount());
        static::assertSame(self::compare($dal, self::COMPARE_EMPTY_KEY), self::compare($es, self::COMPARE_EMPTY_KEY));
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    private function getIndexedIds(): IdsCollection
    {
        if (self::$ids !== null) {
            return self::$ids;
        }

        $ids = new IdsCollection();

        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM product');
        $this->clearElasticsearch();
        static::getContainer()->get(AbstractKeyValueStorage::class)->set(ElasticsearchOptimizeSwitch::FLAG, true);

        $products = [
            (new ProductBuilder($ids, 'p1', 1))->manufacturer('m1')->property('red', 'color')->property('xl', 'size')->releaseDate('2024-01-01')->translation(Defaults::LANGUAGE_SYSTEM, 'metaTitle', 'english')->price(10)->visibility()->build(),
            (new ProductBuilder($ids, 'p2', 2))->manufacturer('m2')->property('green', 'color')->property('l', 'size')->releaseDate('2024-01-01')->translation($this->getDeDeLanguageId(), 'metaTitle', 'deutsch')->price(10)->visibility()->build(),
            (new ProductBuilder($ids, 'p3', 3))->manufacturer('m2')->property('red', 'color')->releaseDate('2024-02-01')->translation(Defaults::LANGUAGE_SYSTEM, 'metaTitle', 'both')->translation($this->getDeDeLanguageId(), 'metaTitle', 'beide')->price(10)->visibility()->build(),
            (new ProductBuilder($ids, 'p4', 4))->manufacturer('m2')->property('green', 'color')->price(10)->visibility()->build(),
            (new ProductBuilder($ids, 'p5', 6))->manufacturer('m3')->property('red', 'color')->property('l', 'size')->price(10)->visibility()->build(),
            (new ProductBuilder($ids, 'p6', 5))->price(10)->visibility()->build(),
            (new ProductBuilder($ids, 'p7', 7))->manufacturer('m3')->property('xl', 'size')->price(10)->visibility()->build(),
            (new ProductBuilder($ids, 'p8', 8))->property('l', 'size')->price(10)->visibility()->build(),
        ];

        static::getContainer()->get('product.repository')->create($products, Context::createDefaultContext());

        $this->indexElasticSearch();
        $this->refreshIndex();

        return self::$ids = $ids;
    }

    /**
     * @return array<mixed>
     */
    private static function compare(TermsResult $result, string $compare): array
    {
        $buckets = array_map(static fn (Bucket $bucket): array => [
            'key' => $bucket->getKey(),
            'count' => $bucket->getCount(),
            'nested' => self::normalize($bucket->getResult()),
        ], $result->getBuckets());

        if ($compare === self::COMPARE_ORDERED) {
            return $buckets;
        }

        if ($compare === self::COMPARE_EMPTY_KEY) {
            return array_values(array_filter($buckets, static fn (array $bucket): bool => $bucket['key'] === ''));
        }

        usort($buckets, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return $buckets;
    }

    private static function normalize(?AggregationResult $result): ?float
    {
        if ($result === null) {
            return null;
        }

        static::assertInstanceOf(SumResult::class, $result);

        return round($result->getSum(), 2);
    }
}
