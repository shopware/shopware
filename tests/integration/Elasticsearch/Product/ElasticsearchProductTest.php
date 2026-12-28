<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Product;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\BeforeClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRoute;
use Shopware\Core\Content\Product\State;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\AvgAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\EntityAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MinAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\RangeAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\SumAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\BucketResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\DateHistogramResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\AvgResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\CountResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\EntityResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MaxResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MinResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\RangeResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\StatsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\SumResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NandFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SuffixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\CountSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\DataAbstractionLayerFieldTestBehaviour;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\ExtendedProductDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\ProductExtension;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Search\Util\DateHistogramCase;
use Shopware\Core\Framework\Test\TestCaseBase\CacheTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\FilesystemBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SessionTestBehaviour;
use Shopware\Core\Framework\Util\FloatComparator;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\SalesChannelLanguageLoader;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Shopware\Elasticsearch\Framework\AbstractElasticsearchDefinition;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntitySearcher;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\ElasticsearchIndexingUtils;
use Shopware\Elasticsearch\Product\ElasticsearchOptimizeSwitch;
use Shopware\Elasticsearch\Product\ElasticsearchProductDefinition;
use Shopware\Elasticsearch\Profiler\ClientProfiler;
use Shopware\Elasticsearch\Test\ElasticsearchTestTestBehaviour;
use Shopware\Tests\Integration\Elasticsearch\Product\Fixture\ProductsFixture;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('inventory')]
class ElasticsearchProductTest extends TestCase
{
    use CacheTestBehaviour;
    use DataAbstractionLayerFieldTestBehaviour;
    use ElasticsearchTestTestBehaviour;
    use FilesystemBehaviour;
    use KernelTestBehaviour;
    use QueueTestBehaviour;
    use SalesChannelApiTestBehaviour;
    use SessionTestBehaviour;

    private Client $client;

    private ProductDefinition $productDefinition;

    /**
     * @var EntityRepository<LanguageCollection>
     */
    private EntityRepository $languageRepository;

    private ElasticsearchHelper $helper;

    private IdsCollection $ids;

    /**
     * Built once for the whole class by the first run of setUp(). The first-test-indexes pattern was
     * replaced by guarded setUp because data-provided tests (testMultiFilterWithOneToManyRelation,
     * testDateHistogram) can no longer also receive the ids via #[Depends] - see
     * NoDependsWithDataProviderRule.
     */
    private static IdsCollection $indexedIds;

    private Connection $connection;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $productRepository;

    private string $navigationId;

    private string $currencyId = '0fa91ce3e96a4bc2be4bd9ce752c3425';

    private string $anotherCurrencyId = '2c962ddb7b3346f29c748a9d3b884302';

    private AbstractElasticsearchDefinition $definition;

    private ElasticsearchIndexingUtils $utils;

    private Context $context;

    protected function setUp(): void
    {
        $this->definition = static::getContainer()->get(ElasticsearchProductDefinition::class);
        $this->utils = static::getContainer()->get(ElasticsearchIndexingUtils::class);

        $this->helper = static::getContainer()->get(ElasticsearchHelper::class);
        $this->client = static::getContainer()->get(Client::class);
        $this->productDefinition = static::getContainer()->get(ProductDefinition::class);
        $this->languageRepository = static::getContainer()->get('language.repository');

        static::getContainer()->get(AbstractKeyValueStorage::class)->set(ElasticsearchOptimizeSwitch::FLAG, true);

        static::getContainer()->get(SalesChannelLanguageLoader::class)->reset();
        $this->connection = static::getContainer()->get(Connection::class);

        $this->navigationId = $this->connection->fetchOne(
            'SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)]
        );

        $this->registerDefinition(ExtendedProductDefinition::class);
        $this->registerDefinitionWithExtensions(ProductDefinition::class, ProductExtension::class);

        $this->productRepository = static::getContainer()->get('product.repository');

        $this->ids = new IdsCollection();
        $this->ids->set('navi', $this->navigationId);

        $this->context = Context::createDefaultContext();

        parent::setUp();

        if (!isset(self::$indexedIds)) {
            self::$indexedIds = $this->buildIndex();
        }
    }

    #[BeforeClass]
    public static function startTransactionBefore(): void
    {
        $connection = KernelLifecycleManager::getKernel()
            ->getContainer()
            ->get(Connection::class);

        $connection->executeStatement('DROP TABLE IF EXISTS `extended_product`');
        $connection->executeStatement('
            CREATE TABLE `extended_product` (
                `id` BINARY(16) NOT NULL,
                `name` VARCHAR(255) NULL,
                `product_id` BINARY(16) NULL,
                `product_version_id` BINARY(16) NULL DEFAULT 0x0fa91ce3e96a4bc2be4bd9ce752c3425,
                `language_id` BINARY(16) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `fk.extended_product.id` FOREIGN KEY (`product_id`, `product_version_id`) REFERENCES `product` (`id`, `version_id`),
                CONSTRAINT `fk.extended_product.language_id` FOREIGN KEY (`language_id`) REFERENCES `language` (`id`)
            )
        ');

        $connection->beginTransaction();
    }

    #[AfterClass]
    public static function stopTransactionAfter(): void
    {
        $connection = KernelLifecycleManager::getKernel()
            ->getContainer()
            ->get(Connection::class);

        $connection->rollBack();
        $connection->executeStatement('DROP TABLE `extended_product`');
    }

    public function testUpdate(): void
    {
        $ids = self::$indexedIds;

        try {
            $this->ids = $ids;
            $context = $this->context;

            $this->productRepository->upsert([
                (new ProductBuilder($this->ids, 'u7', 300))
                    ->price(100)
                    ->visibility()
                    ->build(),
            ], $context);

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsFilter('productNumber', 'u7'));

            // products should be updated immediately
            $searcher = $this->createEntitySearcher();
            $result = $searcher->search($this->productDefinition, $criteria, $context);
            static::assertCount(1, $result->getIds());

            $this->productRepository->delete([['id' => $ids->get('u7')]], $context);

            $result = $searcher->search($this->productDefinition, $criteria, $context);
            static::assertCount(0, $result->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testEmptySearch(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(\count($data->prefixed('product-')), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testPagination(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();

            // check pagination
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->setLimit(1);
            $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(\count($data->prefixed('product-')), $products->getTotal());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testEqualsFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check simple equals filter
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsFilter('stock', 2));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testEqualsFilterWithNumericEncodedBoolFields(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check simple equals filter
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsFilter('active', 1));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(9, $products->getIds());
            static::assertSame(9, $products->getTotal());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testRangeFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check simple range filter
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new RangeFilter('product.stock', [RangeFilter::GTE => 10]));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(6, $products->getIds());
            static::assertSame(6, $products->getTotal());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testEqualsAnyFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check filter for categories
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsAnyFilter('product.categoriesRo.id', [$data->get('c1')]));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(3, $products->getIds());
            static::assertSame(3, $products->getTotal());
            static::assertContains($data->get('product-1'), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testMultiNotFilterFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check filter for categories
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(
                new NotFilter(
                    NotFilter::CONNECTION_AND,
                    [
                        new RangeFilter('product.cheapestPrice', [RangeFilter::LTE => 101]),
                        new ContainsFilter('product.name', 'ilk'),
                    ]
                )
            );

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertCount(6, $products->getIds());
            static::assertSame(6, $products->getTotal());
            static::assertContains($data->get('product-2'), $products->getIds());
            static::assertContains($data->get('product-3'), $products->getIds());
            static::assertContains($data->get('product-4'), $products->getIds());
            static::assertContains($data->get('product-5'), $products->getIds());
            static::assertContains($data->get('product-6'), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    /**
     * @param array<string> $expectedProducts
     * @param Filter $filter
     */
    #[DataProvider('multiFilterWithOneToManyRelationProvider')]
    public function testMultiFilterWithOneToManyRelation($filter, $expectedProducts): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();

            $criteria = new Criteria($data->prefixed('s-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter($filter);
            $products = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertCount(\count($expectedProducts), $products->getIds());
            static::assertSame(\array_map(static fn (string $item): string => $data->get($item), $expectedProducts), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    /**
     * @return iterable<string, array<MultiFilter|string[]>>
     */
    public static function multiFilterWithOneToManyRelationProvider(): iterable
    {
        foreach (require __DIR__ . '/Fixture/MultiFilterWithOneToManyRelation.php' as $name => $data) {
            yield $name => $data;
        }
    }

    public function testContainsFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new ContainsFilter('product.name', 'tilk'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-3'), $products->getIds());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new ContainsFilter('product.name', 'subber'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(0, $products->getIds());
            static::assertSame(0, $products->getTotal());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new ContainsFilter('product.name', 'Rubb'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-2'), $products->getIds());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new ContainsFilter('product.name', 'bber'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-2'), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testPrefixFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            // Foo Stilk is ignored because it is not a prefix
            $criteria->addFilter(new PrefixFilter('product.name', 'Sti'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-3'), $products->getIds());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new PrefixFilter('product.name', 'subber'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(0, $products->getIds());
            static::assertSame(0, $products->getTotal());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new PrefixFilter('product.name', 'Rubb'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-2'), $products->getIds());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new PrefixFilter('product.name', 'Spacht'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-6'), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testSuffixFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new SuffixFilter('product.name', 'tilk'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-3'), $products->getIds());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new SuffixFilter('product.name', 'subber'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(0, $products->getIds());
            static::assertSame(0, $products->getTotal());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new SuffixFilter('product.name', 'bber'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-2'), $products->getIds());

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new SuffixFilter('product.name', 'company'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertCount(1, $products->getIds());
            static::assertSame(1, $products->getTotal());
            static::assertContains($data->get('product-6'), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testSingleGroupBy(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check simple equals filter
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addGroupField(new FieldGrouping('stock'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertCount(5, $products->getIds());
            static::assertContains($data->get('product-1'), $products->getIds());
            static::assertContains($data->get('product-2'), $products->getIds());
            static::assertContains($data->get('product-3'), $products->getIds());
            static::assertTrue(
                \in_array($data->get('product-4'), $products->getIds(), true)
                || \in_array($data->get('product-5'), $products->getIds(), true)
                || \in_array($data->get('product-6'), $products->getIds(), true)
            );
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testMultiGroupBy(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check simple equals filter
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addGroupField(new FieldGrouping('stock'));
            $criteria->addGroupField(new FieldGrouping('childCount'));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertCount(5, $products->getIds());
            static::assertContains($data->get('product-1'), $products->getIds());
            static::assertContains($data->get('product-2'), $products->getIds());
            static::assertContains($data->get('product-3'), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testAvgAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new AvgAggregation('avg-stock', 'product.stock'));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('avg-stock'));

            $result = $aggregations->get('avg-stock');
            static::assertInstanceOf(AvgResult::class, $result);

            static::assertTrue(FloatComparator::equals(194.57142857143, $result->getAvg()));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testTermsAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new TermsAggregation('manufacturer-ids', 'product.manufacturerId'));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-ids'));

            $result = $aggregations->get('manufacturer-ids');
            static::assertInstanceOf(TermsResult::class, $result);

            static::assertCount(3, $result->getBuckets());

            static::assertContains($data->get('m1'), $result->getKeys());
            static::assertContains($data->get('m2'), $result->getKeys());
            static::assertContains($data->get('m3'), $result->getKeys());

            $bucket = $result->get($data->get('m1'));
            static::assertNotNull($bucket);
            static::assertSame(1, $bucket->getCount());

            $bucket = $result->get($data->get('m2'));
            static::assertNotNull($bucket);
            static::assertSame(3, $bucket->getCount());

            $bucket = $result->get($data->get('m3'));
            static::assertNotNull($bucket);
            static::assertSame(2, $bucket->getCount());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testTermsAggregationWithAvg(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(
                new TermsAggregation('manufacturer-ids', 'product.manufacturerId', null, null, new AvgAggregation('avg-stock', 'product.stock'))
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-ids'));

            $result = $aggregations->get('manufacturer-ids');
            static::assertInstanceOf(TermsResult::class, $result);

            static::assertCount(3, $result->getBuckets());

            static::assertContains($data->get('m1'), $result->getKeys());
            static::assertContains($data->get('m2'), $result->getKeys());
            static::assertContains($data->get('m3'), $result->getKeys());

            $bucket = $result->get($data->get('m1'));
            static::assertNotNull($bucket);
            static::assertSame(1, $bucket->getCount());

            $price = $bucket->getResult();
            static::assertInstanceOf(AvgResult::class, $price);
            static::assertSame(2.0, $price->getAvg());

            $bucket = $result->get($data->get('m2'));
            static::assertNotNull($bucket);
            static::assertSame(3, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(AvgResult::class, $price);
            static::assertTrue(FloatComparator::equals(136.66666666667, $price->getAvg()));

            $bucket = $result->get($data->get('m3'));
            static::assertNotNull($bucket);
            static::assertSame(2, $bucket->getCount());

            $price = $bucket->getResult();
            static::assertInstanceOf(AvgResult::class, $price);
            static::assertSame(300.0, $price->getAvg());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testTermsAggregationWithAssociation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new TermsAggregation('manufacturer-ids', 'product.manufacturerId'));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-ids'));

            $result = $aggregations->get('manufacturer-ids');
            static::assertInstanceOf(TermsResult::class, $result);

            static::assertCount(3, $result->getBuckets());

            static::assertContains($data->get('m1'), $result->getKeys());
            static::assertContains($data->get('m2'), $result->getKeys());
            static::assertContains($data->get('m3'), $result->getKeys());

            $bucket = $result->get($data->get('m1'));
            static::assertNotNull($bucket);
            static::assertSame(1, $bucket->getCount());

            $bucket = $result->get($data->get('m2'));
            static::assertNotNull($bucket);
            static::assertSame(3, $bucket->getCount());

            $bucket = $result->get($data->get('m3'));
            static::assertNotNull($bucket);
            static::assertSame(2, $bucket->getCount());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testSumAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new SumAggregation('sum-stock', 'product.stock'));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('sum-stock'));

            $result = $aggregations->get('sum-stock');
            static::assertInstanceOf(SumResult::class, $result);

            static::assertSame(1362.0, $result->getSum());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testSumAggregationWithTermsAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(
                new TermsAggregation('manufacturer-ids', 'product.manufacturerId', null, null, new SumAggregation('price-sum', 'product.price'))
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-ids'));

            $result = $aggregations->get('manufacturer-ids');
            static::assertInstanceOf(TermsResult::class, $result);

            static::assertCount(3, $result->getBuckets());

            static::assertContains($data->get('m1'), $result->getKeys());
            static::assertContains($data->get('m2'), $result->getKeys());
            static::assertContains($data->get('m3'), $result->getKeys());

            // product-1
            $bucket = $result->get($data->get('m1'));
            static::assertNotNull($bucket);
            static::assertSame(1, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(SumResult::class, $price);
            static::assertSame(50.0, $price->getSum());

            // product-2, product-3 and product-4
            $bucket = $result->get($data->get('m2'));
            static::assertNotNull($bucket);
            static::assertSame(3, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(SumResult::class, $price);
            static::assertSame(450.0, $price->getSum());

            // product-5 and product-6
            $bucket = $result->get($data->get('m3'));
            static::assertNotNull($bucket);
            static::assertSame(2, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(SumResult::class, $price);
            static::assertSame(550.0, $price->getSum());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testMaxAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new MaxAggregation('max-stock', 'product.stock'));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('max-stock'));

            $result = $aggregations->get('max-stock');
            static::assertInstanceOf(MaxResult::class, $result);

            static::assertSame(350.0, $result->getMax());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testMaxAggregationWithTermsAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(
                new TermsAggregation('manufacturer-ids', 'product.manufacturerId', null, null, new MaxAggregation('stock-max', 'product.stock'))
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-ids'));

            $result = $aggregations->get('manufacturer-ids');
            static::assertInstanceOf(TermsResult::class, $result);

            static::assertCount(3, $result->getBuckets());

            static::assertContains($data->get('m1'), $result->getKeys());
            static::assertContains($data->get('m2'), $result->getKeys());
            static::assertContains($data->get('m3'), $result->getKeys());

            $bucket = $result->get($data->get('m1'));
            static::assertNotNull($bucket);
            static::assertSame(1, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(MaxResult::class, $price);
            static::assertSame(2.0, $price->getMax());

            $bucket = $result->get($data->get('m2'));
            static::assertNotNull($bucket);
            static::assertSame(3, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(MaxResult::class, $price);
            static::assertSame(300.0, $price->getMax());

            $bucket = $result->get($data->get('m3'));
            static::assertNotNull($bucket);
            static::assertSame(2, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(MaxResult::class, $price);
            static::assertSame(300.0, $price->getMax());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testMinAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new MinAggregation('min-stock', 'product.stock'));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('min-stock'));

            $result = $aggregations->get('min-stock');
            static::assertInstanceOf(MinResult::class, $result);

            static::assertSame(1.0, $result->getMin());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testMinAggregationWithTermsAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(
                new TermsAggregation('manufacturer-ids', 'product.manufacturerId', null, null, new MinAggregation('stock-min', 'product.stock'))
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-ids'));

            $result = $aggregations->get('manufacturer-ids');
            static::assertInstanceOf(TermsResult::class, $result);

            static::assertCount(3, $result->getBuckets());

            static::assertContains($data->get('m1'), $result->getKeys());
            static::assertContains($data->get('m2'), $result->getKeys());
            static::assertContains($data->get('m3'), $result->getKeys());

            $bucket = $result->get($data->get('m1'));
            static::assertNotNull($bucket);
            static::assertSame(1, $bucket->getCount());
            $stock = $bucket->getResult();
            static::assertInstanceOf(MinResult::class, $stock);
            static::assertSame(2.0, $stock->getMin());

            $bucket = $result->get($data->get('m2'));
            static::assertNotNull($bucket);
            static::assertSame(3, $bucket->getCount());
            $stock = $bucket->getResult();
            static::assertInstanceOf(MinResult::class, $stock);
            static::assertSame(10.0, $stock->getMin());

            $bucket = $result->get($data->get('m3'));
            static::assertNotNull($bucket);
            static::assertSame(2, $bucket->getCount());
            $stock = $bucket->getResult();
            static::assertInstanceOf(MinResult::class, $stock);
            static::assertSame(300.0, $stock->getMin());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testCountAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new CountAggregation('manufacturer-count', 'product.manufacturerId'));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-count'));

            $result = $aggregations->get('manufacturer-count');
            static::assertInstanceOf(CountResult::class, $result);

            static::assertSame(3, $result->getCount());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testCountAggregationWithTermsAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(
                new TermsAggregation('manufacturer-ids', 'product.manufacturerId', null, null, new CountAggregation('stock-count', 'product.stock'))
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-ids'));

            $result = $aggregations->get('manufacturer-ids');
            static::assertInstanceOf(TermsResult::class, $result);

            static::assertCount(3, $result->getBuckets());

            static::assertContains($data->get('m1'), $result->getKeys());
            static::assertContains($data->get('m2'), $result->getKeys());
            static::assertContains($data->get('m3'), $result->getKeys());

            $bucket = $result->get($data->get('m1'));
            static::assertNotNull($bucket);
            static::assertSame(1, $bucket->getCount());
            $stock = $bucket->getResult();
            static::assertInstanceOf(CountResult::class, $stock);
            static::assertSame(1, $stock->getCount());

            $bucket = $result->get($data->get('m2'));
            static::assertNotNull($bucket);
            static::assertSame(3, $bucket->getCount());
            $stock = $bucket->getResult();
            static::assertInstanceOf(CountResult::class, $stock);
            static::assertSame(3, $stock->getCount());

            $bucket = $result->get($data->get('m3'));
            static::assertNotNull($bucket);
            static::assertSame(2, $bucket->getCount());
            $stock = $bucket->getResult();
            static::assertInstanceOf(CountResult::class, $stock);
            static::assertSame(1, $stock->getCount());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testStatsAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new StatsAggregation('price-stats', 'product.cheapestPrice'));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('price-stats'));

            $result = $aggregations->get('price-stats');
            static::assertInstanceOf(StatsResult::class, $result);

            static::assertSame(50.0, $result->getMin());
            static::assertSame(300.0, $result->getMax());
            static::assertIsFloat($result->getAvg());
            static::assertTrue(FloatComparator::equals(192.85714285714, $result->getAvg()));
            static::assertSame(1350.0, $result->getSum());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testStatsAggregationWithTermsAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(
                new TermsAggregation('manufacturer-ids', 'product.manufacturerId', null, null, new StatsAggregation('price-stats', 'product.cheapestPrice'))
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturer-ids'));

            $result = $aggregations->get('manufacturer-ids');
            static::assertInstanceOf(TermsResult::class, $result);

            static::assertCount(3, $result->getBuckets());

            static::assertContains($data->get('m1'), $result->getKeys());
            static::assertContains($data->get('m2'), $result->getKeys());
            static::assertContains($data->get('m3'), $result->getKeys());

            $bucket = $result->get($data->get('m1'));
            static::assertNotNull($bucket);
            static::assertSame(1, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(StatsResult::class, $price);
            static::assertSame(50.0, $price->getSum());
            static::assertSame(50.0, $price->getMax());
            static::assertSame(50.0, $price->getMin());
            static::assertSame(50.0, $price->getAvg());

            $bucket = $result->get($data->get('m2'));
            static::assertNotNull($bucket);
            static::assertSame(3, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(StatsResult::class, $price);
            static::assertSame(450.0, $price->getSum());
            static::assertSame(200.0, $price->getMax());
            static::assertSame(100.0, $price->getMin());
            static::assertSame(150.0, $price->getAvg());

            $bucket = $result->get($data->get('m3'));
            static::assertNotNull($bucket);
            static::assertSame(2, $bucket->getCount());
            $price = $bucket->getResult();
            static::assertInstanceOf(StatsResult::class, $price);
            static::assertSame(550.0, $price->getSum());
            static::assertSame(300.0, $price->getMax());
            static::assertSame(250.0, $price->getMin());
            static::assertSame(275.0, $price->getAvg());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testEntityAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new EntityAggregation('manufacturers', 'product.manufacturerId', ProductManufacturerDefinition::ENTITY_NAME));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturers'));

            $result = $aggregations->get('manufacturers');
            static::assertInstanceOf(EntityResult::class, $result);

            static::assertCount(3, $result->getEntities());

            static::assertTrue($result->getEntities()->has($data->get('m1')));
            static::assertTrue($result->getEntities()->has($data->get('m2')));
            static::assertTrue($result->getEntities()->has($data->get('m3')));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testEntityAggregationWithTermQuery(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = (new Criteria($data->prefixed('p')))->setTerm('Grouped');
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new EntityAggregation('manufacturers', 'product.manufacturerId', ProductManufacturerDefinition::ENTITY_NAME));

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('manufacturers'));

            $result = $aggregations->get('manufacturers');
            static::assertInstanceOf(EntityResult::class, $result);

            static::assertCount(2, $result->getEntities());

            static::assertTrue($result->getEntities()->has($data->get('m2')));
            static::assertTrue($result->getEntities()->has($data->get('m3')));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testTermAlgorithm(): void
    {
        $data = self::$indexedIds;

        try {
            $terms = ['Spachtelmasse', 'Spachtel', 'Masse', 'Some', 'some spachtel', 'Some Achtel', 'Sachtelmasse'];

            $searcher = $this->createEntitySearcher();

            foreach ($terms as $term) {
                $term = strtolower($term);
                $criteria = new Criteria();
                $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
                $criteria->setTerm($term);

                $products = $searcher->search($this->productDefinition, $criteria, $this->context);

                static::assertSame(1, $products->getTotal(), \sprintf('Term "%s" do not match', $term));
                static::assertTrue($products->has($data->get('product-6')));

                $term = strtolower($term);
                $products = $searcher->search($this->productDefinition, $criteria, $this->context);
                static::assertSame(1, $products->getTotal(), \sprintf('Term "%s" do not match', $term));
                static::assertTrue($products->has($data->get('product-6')));

                $term = strtoupper($term);
                $products = $searcher->search($this->productDefinition, $criteria, $this->context);
                static::assertSame(1, $products->getTotal(), \sprintf('Term "%s" do not match', $term));
                static::assertTrue($products->has($data->get('product-6')));
            }
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testFilterAggregation(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(
                new FilterAggregation(
                    'filter',
                    new AvgAggregation('avg-stock', 'product.stock'),
                    [new EqualsAnyFilter('product.id', $data->getList(['product-1', 'product-2']))]
                )
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertCount(1, $aggregations);

            static::assertTrue($aggregations->has('avg-stock'));

            $result = $aggregations->get('avg-stock');
            static::assertInstanceOf(AvgResult::class, $result);

            static::assertSame(6.0, $result->getAvg());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testFilterAggregationWithNestedFilterAndAggregation(): void
    {
        $data = self::$indexedIds;

        $aggregator = $this->createEntityAggregator();

        try {
            // Assert that property is not contained in aggregation if we filter for different property
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            // product 1 (m1): red   + xl             product 2 (m2): green + l
            $criteria->addFilter(
                new EqualsAnyFilter('id', $data->getList(['product-1', 'product-2']))
            );
            $criteria->addState('debug');

            $criteria->addAggregation(
                new FilterAggregation(
                    'properties-filtered',
                    new TermsAggregation('properties', 'product.properties.id'),
                    [
                        new EqualsAnyFilter('product.properties.id', [$data->get('red')]),
                    ]
                )
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);
            $result = $aggregations->get('properties');
            static::assertInstanceOf(TermsResult::class, $result);
            static::assertNotContains($data->get('green'), $result->getKeys());
            static::assertNotContains($data->get('xl'), $result->getKeys());
            static::assertNotContains($data->get('l'), $result->getKeys());
            static::assertContains($data->get('red'), $result->getKeys());

            // Test that property is contained in aggregation if we filter for groups
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            // product 1 (m1): red   + xl             product 2 (m2): green + l
            $criteria->addFilter(
                new EqualsAnyFilter('id', $data->getList(['product-1', 'product-2']))
            );

            $criteria->addState('debug');
            $criteria->addAggregation(
                new FilterAggregation(
                    'properties-filter',
                    new TermsAggregation('properties', 'product.properties.id'),
                    [
                        new EqualsAnyFilter('properties.groupId', [$data->get('color')]),
                        new EqualsAnyFilter('manufacturerId', $data->getList(['m1', 'm2'])),
                        new EqualsAnyFilter('manufacturer.id', $data->getList(['m1', 'm2'])),
                    ]
                )
            );
            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);
            $result = $aggregations->get('properties');

            static::assertInstanceOf(TermsResult::class, $result);
            static::assertContains($data->get('red'), $result->getKeys());
            static::assertContains($data->get('green'), $result->getKeys());
            static::assertNotContains($data->get('xl'), $result->getKeys());
            static::assertNotContains($data->get('l'), $result->getKeys());
            static::assertCount(2, $result->getKeys());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    /**
     * @param list<array{string, string}> $filters
     * @param float|list<string> $expected
     */
    #[DataProvider('filterAggregationWithNestedFilterProvider')]
    public function testFilterAggregationWithNestedFilterMatchesDal(Aggregation $aggregation, array $filters, float|array $expected): void
    {
        $data = self::$indexedIds;

        $criteria = new Criteria($data->prefixed('product-'));
        $criteria->addAggregation(new FilterAggregation(
            'filter',
            $aggregation,
            array_map(static fn (array $filter): EqualsFilter => new EqualsFilter($filter[0], $data->get($filter[1])), $filters)
        ));

        $dalResult = $this->productRepository->aggregate(clone $criteria, $this->context)->get($aggregation->getName());

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $esResult = $this->createEntityAggregator()
            ->aggregate($this->productDefinition, $criteria, $this->context)
            ->get($aggregation->getName());

        if (\is_array($expected)) {
            $expected = $data->getList($expected);
            sort($expected);
        }

        static::assertSame($expected, $this->normalizeAggregationResult($dalResult));
        static::assertSame($expected, $this->normalizeAggregationResult($esResult));
    }

    /**
     * @return iterable<string, array{Aggregation, list<array{string, string}>, float|list<string>}>
     */
    public static function filterAggregationWithNestedFilterProvider(): iterable
    {
        yield 'max with a nested filter first' => [
            new MaxAggregation('max-stock', 'product.stock'),
            [['product.properties.id', 'red']],
            100.0,
        ];

        yield 'terms with a nested filter first' => [
            new TermsAggregation('manufacturers', 'product.manufacturerId'),
            [['product.properties.id', 'red']],
            ['m1', 'm2'],
        ];

        yield 'max with a plain filter before a nested filter' => [
            new MaxAggregation('max-stock', 'product.stock'),
            [['product.manufacturerId', 'm2'], ['product.properties.id', 'red']],
            100.0,
        ];

        yield 'max with two nested filters on different associations' => [
            new MaxAggregation('max-stock', 'product.stock'),
            [['product.properties.id', 'green'], ['product.categories.id', 'c1']],
            10.0,
        ];

        yield 'terms with a nested filter first and a filter on the aggregated association' => [
            new TermsAggregation('properties', 'product.properties.id'),
            [['product.categories.id', 'c3'], ['product.properties.groupId', 'color']],
            ['red'],
        ];

        yield 'terms with two filters on one association without a common row' => [
            new TermsAggregation('manufacturers', 'product.manufacturerId'),
            [['product.properties.id', 'red'], ['product.properties.groupId', 'size']],
            [],
        ];
    }

    public function testFilterForProperties(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check filter for categories
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsAnyFilter('product.properties.id', [$data->get('red')]));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertCount(2, $products->getIds());
            static::assertTrue($products->has($data->get('product-1')));
            static::assertTrue($products->has($data->get('product-3')));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testNestedFilterAggregationWithRootQuery(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // Assert that property is contained in aggregation if we filter for manufacturer
            // Test that property is contained in aggregation if we filter for groups
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            // product 1 (m1): red   + xl             product 2 (m2): green + l
            $criteria->addFilter(
                new EqualsAnyFilter('id', $data->getList(['product-1', 'product-2']))
            );

            $criteria->addAggregation(
                new FilterAggregation(
                    'properties-filtered',
                    new TermsAggregation('properties', 'product.properties.id'),
                    [new EqualsAnyFilter('product.manufacturerId', [$data->get('m1')])]
                )
            );

            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            $result = $aggregations->get('properties');
            static::assertInstanceOf(BucketResult::class, $result);
            static::assertContains($data->get('xl'), $result->getKeys());
            static::assertContains($data->get('red'), $result->getKeys());

            static::assertNotContains($data->get('l'), $result->getKeys());
            static::assertNotContains($data->get('green'), $result->getKeys());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testFilterAggregationWithRootFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // Assert that property is not contained in aggregation if we filter for manufacturer
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            // product 1 (m1): red   + xl             product 2 (m2): green + l
            $criteria->addFilter(
                new EqualsAnyFilter('id', $data->getList(['product-1', 'product-2']))
            );

            $criteria->addAggregation(
                new FilterAggregation(
                    'properties-filtered',
                    new TermsAggregation('properties', 'product.properties.id'),
                    [new EqualsAnyFilter('product.manufacturerId', [$data->get('m2')])]
                )
            );
            $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            $result = $aggregations->get('properties');
            static::assertInstanceOf(BucketResult::class, $result);
            static::assertNotContains($data->get('xl'), $result->getKeys());
            static::assertNotContains($data->get('red'), $result->getKeys());

            static::assertContains($data->get('l'), $result->getKeys());
            static::assertContains($data->get('green'), $result->getKeys());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    #[DataProvider('dateHistogramProvider')]
    public function testDateHistogram(DateHistogramCase $case): void
    {
        $data = self::$indexedIds;

        try {
            $context = $this->context;

            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $criteria->addAggregation(
                new DateHistogramAggregation(
                    'release-histogram',
                    'product.releaseDate',
                    $case->getInterval(),
                    null,
                    null,
                    $case->getFormat(),
                    $case->getTimeZone()
                )
            );

            $result = $aggregator->aggregate($this->productDefinition, $criteria, $context);

            static::assertTrue($result->has('release-histogram'));

            $histogram = $result->get('release-histogram');
            static::assertInstanceOf(DateHistogramResult::class, $histogram);

            static::assertCount(\count($case->getBuckets()), $histogram->getBuckets(), print_r($histogram->getBuckets(), true));

            foreach ($case->getBuckets() as $key => $count) {
                static::assertTrue($histogram->has($key));
                $bucket = $histogram->get($key);
                static::assertNotNull($bucket);
                static::assertSame($count, $bucket->getCount());
            }
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    /**
     * @return iterable<string, array<int, DateHistogramCase>>
     */
    public static function dateHistogramProvider(): iterable
    {
        foreach (require __DIR__ . '/Fixture/DateHistogram.php' as $name => $data) {
            yield $name => $data;
        }
    }

    public function testDateHistogramWithNestedAvg(): void
    {
        $data = self::$indexedIds;

        try {
            $aggregator = $this->createEntityAggregator();

            // check simple search without any restrictions
            $criteria = new Criteria($data->prefixed('p'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $criteria->addAggregation(
                new DateHistogramAggregation(
                    'release-histogram',
                    'product.releaseDate',
                    DateHistogramAggregation::PER_MONTH,
                    null,
                    new AvgAggregation('price', 'product.stock')
                )
            );

            $result = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

            static::assertTrue($result->has('release-histogram'));

            $histogram = $result->get('release-histogram');
            static::assertInstanceOf(DateHistogramResult::class, $histogram);

            static::assertCount(5, $histogram->getBuckets());

            $bucket = $histogram->get('2019-01-01 00:00:00');
            static::assertInstanceOf(Bucket::class, $bucket);
            $price = $bucket->getResult();
            static::assertInstanceOf(AvgResult::class, $price);
            static::assertSame(6.0, $price->getAvg());

            $bucket = $histogram->get('2019-06-01 00:00:00');
            static::assertInstanceOf(Bucket::class, $bucket);
            $price = $bucket->getResult();
            static::assertInstanceOf(AvgResult::class, $price);
            static::assertSame(100.0, $price->getAvg());

            $bucket = $histogram->get('2020-09-01 00:00:00');
            static::assertInstanceOf(Bucket::class, $bucket);
            $price = $bucket->getResult();
            static::assertInstanceOf(AvgResult::class, $price);
            static::assertSame(300.0, $price->getAvg());

            $bucket = $histogram->get('2021-12-01 00:00:00');
            static::assertInstanceOf(Bucket::class, $bucket);
            $price = $bucket->getResult();
            static::assertInstanceOf(AvgResult::class, $price);
            static::assertSame(300.0, $price->getAvg());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testFilterCustomTextField(): void
    {
        $data = self::$indexedIds;

        try {
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsFilter('customFields.testField', 'silk'));

            $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, Context::createDefaultContext());

            static::assertSame(1, $result->getTotal());
            static::assertTrue($result->has($data->get('product-1')));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testFilterCustomTextFieldEqualNull(): void
    {
        $data = self::$indexedIds;

        try {
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsFilter('customFields.testField', null));

            $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, Context::createDefaultContext());

            static::assertSame(1, $result->getTotal());
            static::assertTrue($result->has($data->get('product-7')));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testXorQuery(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();

            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $multiFilter = new MultiFilter(
                MultiFilter::CONNECTION_XOR,
                [
                    new EqualsFilter('taxId', $data->get('t1')),
                    new EqualsFilter('manufacturerId', $data->get('m2')),
                ]
            );
            $criteria->addFilter($multiFilter);

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertSame(3, $products->getTotal());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testNegativXorQuery(): void
    {
        try {
            $searcher = $this->createEntitySearcher();

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $multiFilter = new MultiFilter(
                MultiFilter::CONNECTION_XOR,
                [
                    new EqualsFilter('taxId', 'foo'),
                    new EqualsFilter('manufacturerId', 'baa'),
                ]
            );
            $criteria->addFilter($multiFilter);

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);
            static::assertSame(0, $products->getTotal());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testTotalWithGroupFieldAndPostFilter(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();
            // check simple equals filter
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addGroupField(new FieldGrouping('stock'));
            $criteria->addPostFilter(new EqualsFilter('manufacturerId', $data->get('m2')));

            $products = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertSame(3, $products->getTotal());
            static::assertCount(3, $products->getIds());
            static::assertContains($data->get('product-2'), $products->getIds());
            static::assertContains($data->get('product-3'), $products->getIds());
            static::assertContains($data->get('product-4'), $products->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testIdsSorting(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();

            $expected = [
                $data->get('product-2'),
                $data->get('product-3'),
                $data->get('product-1'),
                $data->get('product-4'),
                $data->get('product-5'),
            ];

            // check simple equals filter
            $criteria = new Criteria($expected);
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $criteria->addFilter(new RangeFilter('stock', [
                RangeFilter::GTE => 0,
            ]));

            $ids = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertSame($expected, $ids->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testSorting(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();

            $expected = [
                $data->get('product-4'),
                $data->get('product-5'),
                $data->get('product-2'),
                $data->get('product-1'),
                $data->get('product-6'),
                $data->get('product-3'),
                $data->get('product-7'),
            ];

            // check simple equals filter
            $criteria = new Criteria($data->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new FieldSorting('name'));

            $ids = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertSame($expected, $ids->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testMaxLimit(): void
    {
        $data = self::$indexedIds;

        try {
            $searcher = $this->createEntitySearcher();

            // check simple equals filter
            $criteria = new Criteria($data->getList(['product-1', 'product-2', 'product-3', 'product-4', 'product-5', 'product-6', 'n7', 'n8', 'n9', 'n10', 'n11']));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $ids = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertCount(11, $ids->getIds());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testStorefrontListing(): void
    {
        try {
            $this->helper->setEnabled(true);

            $context = static::getContainer()->get(SalesChannelContextFactory::class)
                ->create(
                    Uuid::randomHex(),
                    TestDefaults::SALES_CHANNEL,
                    [
                        SalesChannelContextService::LANGUAGE_ID => Defaults::LANGUAGE_SYSTEM,
                    ]
                );

            $request = new Request();

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $result = static::getContainer()->get(ProductListingRoute::class)
                ->load($context->getSalesChannel()->getNavigationCategoryId(), $request, $context, $criteria);

            $listing = $result->getResult();

            // ensure that all data loaded by elastic search
            static::assertTrue($listing->hasState(ElasticsearchEntitySearcher::RESULT_STATE));
            static::assertTrue($listing->getAggregations()->hasState(ElasticsearchEntityAggregator::RESULT_STATE));

            static::assertTrue($listing->getTotal() > 0);
            static::assertTrue($listing->getAggregations()->has('shipping-free'));
            static::assertTrue($listing->getAggregations()->has('rating'));
            static::assertTrue($listing->getAggregations()->has('price'));
            static::assertTrue($listing->getAggregations()->has('properties'));
            static::assertTrue($listing->getAggregations()->has('manufacturer'));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testSortingIsCaseInsensitive(): void
    {
        $data = self::$indexedIds;

        try {
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $criteria->addFilter(new EqualsFilter('categoriesRo.id', $data->get('cs1')));
            $criteria->addSorting(new FieldSorting('name'));

            $searcher = $this->createEntitySearcher();
            $ids = $searcher->search($this->productDefinition, $criteria, $this->context)->getIds();

            // 3 products per letter
            $idList = array_chunk($ids, 3);

            // Cause the product names are lowercased: Aa, AA, aa is the same for elastic. We can't determine the right order
            // So we split the ids the first 3 should be one of aa products, last 3 should be some of Bb
            static::assertContains($data->get('s1'), $idList[0]);
            static::assertContains($data->get('s2'), $idList[0]);
            static::assertContains($data->get('s3'), $idList[0]);

            static::assertContains($data->get('s4'), $idList[1]);
            static::assertContains($data->get('s5'), $idList[1]);
            static::assertContains($data->get('s6'), $idList[1]);
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testCheapestPriceFilterRoundsConvertedFallbackPrice(): void
    {
        $context = new Context(new SystemSource(), currencyId: Uuid::randomHex(), currencyFactor: 1.137);
        $context->getRounding()->setInterval(0.05);

        $id = self::$indexedIds->get('p.1');
        $criteria = new Criteria([$id, self::$indexedIds->get('p.5')]);
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addFilter(new EqualsFilter('product.cheapestPrice', 79.60));
        $criteria->addSorting(new FieldSorting('product.cheapestPrice'));

        $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, $context);

        static::assertSame([$id], array_values($result->getIds()), 'The default price of 70 converts to 79.59 and rounds to 79.60.');
    }

    public function testCheapestPriceFilterUsesTheFirstRulePriceInCurrencyOrder(): void
    {
        $ids = self::$indexedIds;
        $context = new Context(
            new SystemSource(),
            [$ids->get('rule-b'), Uuid::randomHex(), $ids->get('rule-a')],
            $ids->get('currency'),
            currencyFactor: 1.0,
        );
        $searcher = $this->createEntitySearcher();

        $cases = [
            'rule price in the currency before rule price in the default currency' => [
                new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 170, RangeFilter::LTE => 180]),
                ['v.6.1', 'v.8.2'],
            ],
            'inherited rule price in the currency' => [new EqualsFilter('product.cheapestPrice', 188), ['v.6.2']],
            'price in the currency without rule price' => [new EqualsFilter('product.cheapestPrice', 99), ['p.1']],
            'rule-b before rule-a' => [new RangeFilter('product.cheapestPrice', [RangeFilter::GT => 189.99, RangeFilter::LT => 200.01]), ['v.11.1', 'v.11.2', 'v.12.2', 'v.13.2']],
            'bounds that are not whole cents' => [new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 100.991, RangeFilter::LTE => 101.009]), ['v.4.2']],
            'upper bound only' => [new RangeFilter('product.cheapestPrice', [RangeFilter::LT => 61]), ['v.4.1']],
            'equals a value that is not a whole cent' => [new EqualsFilter('product.cheapestPrice', 88.001), []],
            'equals null' => [new EqualsFilter('product.cheapestPrice', null), []],
        ];

        foreach ($cases as $message => [$filter, $expected]) {
            $criteria = new Criteria(array_values([...$ids->prefixed('p.'), ...$ids->prefixed('v.')]));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter($filter);

            $result = $searcher->search($this->productDefinition, $criteria, $context);

            static::assertEqualsCanonicalizing(array_values($ids->getList($expected)), array_values($result->getIds()), $message);
        }
    }

    public function testCheapestPriceFilter(): void
    {
        $ids = self::$indexedIds;

        try {
            $cases = $this->providerCheapestPriceFilter();

            $context = static::getContainer()->get(SalesChannelContextFactory::class)
                ->create(
                    Uuid::randomHex(),
                    TestDefaults::SALES_CHANNEL,
                    [
                        SalesChannelContextService::LANGUAGE_ID => Defaults::LANGUAGE_SYSTEM,
                    ]
                );

            $searcher = $this->createEntitySearcher();

            foreach ($cases as $message => $case) {
                $affected = [...$ids->prefixed('p.'), ...$ids->prefixed('v.')];
                $criteria = new Criteria(array_values($affected));
                $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

                $criteria->addFilter(
                    new RangeFilter('product.cheapestPrice', [
                        RangeFilter::GTE => $case['from'],
                        RangeFilter::LTE => $case['to'],
                    ])
                );

                $context->setRuleIds([]);
                if (isset($case['rules'])) {
                    $context->setRuleIds($ids->getList($case['rules']));
                }

                $result = $searcher->search($this->productDefinition, $criteria, $context->getContext());

                static::assertCount(\count($case['expected']), $result->getIds(), $message . ' failed');

                foreach ($case['expected'] as $key) {
                    static::assertTrue($result->has($ids->get($key)), \sprintf('Missing id %s in case `%s`', $key, $message));
                }
            }
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    /**
     * @return iterable<string, array{from: int, to: int, expected: list<string>, rules?: list<string>}>
     */
    public function providerCheapestPriceFilter(): iterable
    {
        yield 'Test 70€ filter without rule' => ['from' => 70, 'to' => 71, 'expected' => ['p.1', 'v.4.2']];
        yield 'Test 79€ filter without rule' => ['from' => 79, 'to' => 80, 'expected' => ['v.2.1', 'v.2.2']];
        yield 'Test 90€ filter without rule' => ['from' => 90, 'to' => 91, 'expected' => ['v.3.1']];
        yield 'Test 60€ filter without rule' => ['from' => 60, 'to' => 61, 'expected' => ['v.4.1']];
        yield 'Test 110€ filter without rule' => ['from' => 110, 'to' => 111, 'expected' => ['p.5']];
        yield 'Test 120€ filter without rule' => ['from' => 120, 'to' => 121, 'expected' => ['v.6.1', 'v.6.2']];
        yield 'Test 130€ filter without rule' => ['from' => 130, 'to' => 131, 'expected' => ['v.7.1', 'v.7.2']];
        yield 'Test 140€ filter without rule' => ['from' => 140, 'to' => 141, 'expected' => ['v.8.1', 'v.8.2']];
        yield 'Test 150€ filter/10 without rule' => ['from' => 150, 'to' => 151, 'expected' => ['v.9.1', 'v.10.2']];
        yield 'Test 170€ filter without rule' => ['from' => 170, 'to' => 171, 'expected' => ['v.11.1', 'v.11.2']];
        yield 'Test 180€ filter without rule' => ['from' => 180, 'to' => 181, 'expected' => ['v.12.1', 'v.12.2']];
        yield 'Test 190€ filter without rule' => ['from' => 190, 'to' => 191, 'expected' => ['v.13.1', 'v.13.2']];
        yield 'Test 70€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 70, 'to' => 71, 'expected' => ['p.1', 'v.4.2']];
        yield 'Test 79€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 79, 'to' => 80, 'expected' => ['v.2.1', 'v.2.2']];
        yield 'Test 90€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 90, 'to' => 91, 'expected' => ['v.3.1']];
        yield 'Test 60€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 60, 'to' => 61, 'expected' => ['v.4.1']];
        yield 'Test 130€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 130, 'to' => 131, 'expected' => ['v.6.1']];
        yield 'Test 140€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 140, 'to' => 141, 'expected' => ['v.6.2', 'v.7.2']];
        yield 'Test 150€ filter/10 with rule-a' => ['rules' => ['rule-a'], 'from' => 150, 'to' => 151, 'expected' => ['v.7.1', 'v.10.2']];
        yield 'Test 170€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 170, 'to' => 171, 'expected' => ['v.8.2']];
        yield 'Test 160€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 160, 'to' => 161, 'expected' => ['v.8.1', 'v.9.1', 'v.9.2', 'v.10.1']];
        yield 'Test 210€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 210, 'to' => 211, 'expected' => ['v.12.1', 'v.13.2']];
        yield 'Test 220€ filter with rule-a' => ['rules' => ['rule-a'], 'from' => 220, 'to' => 221, 'expected' => ['v.13.1']];
        yield 'Test 70€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 70, 'to' => 71, 'expected' => ['p.1', 'v.4.2']];
        yield 'Test 79€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 79, 'to' => 80, 'expected' => ['v.2.1', 'v.2.2']];
        yield 'Test 90€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 90, 'to' => 91, 'expected' => ['v.3.1']];
        yield 'Test 60€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 60, 'to' => 61, 'expected' => ['v.4.1']];
        yield 'Test 130€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 130, 'to' => 131, 'expected' => ['v.6.1']];
        yield 'Test 140€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 140, 'to' => 141, 'expected' => ['v.6.2', 'v.7.2']];
        yield 'Test 150€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 150, 'to' => 151, 'expected' => ['v.7.1', 'v.10.2']];
        yield 'Test 170€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 170, 'to' => 171, 'expected' => ['v.8.2']];
        yield 'Test 160€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 160, 'to' => 161, 'expected' => ['v.8.1', 'v.9.1', 'v.9.2', 'v.10.1']];
        yield 'Test 200€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 200, 'to' => 201, 'expected' => ['v.13.2']];
        yield 'Test 210€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 210, 'to' => 211, 'expected' => ['v.12.1']];
        yield 'Test 220€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 220, 'to' => 221, 'expected' => ['v.13.1']];
        yield 'Test 190€ filter with rule b+a' => ['rules' => ['rule-b', 'rule-a'], 'from' => 190, 'to' => 191, 'expected' => ['v.11.1', 'v.11.2', 'v.12.2']];
    }

    public function testCheapestPriceSorting(): void
    {
        $ids = self::$indexedIds;

        try {
            $context = static::getContainer()->get(SalesChannelContextFactory::class)
                ->create(
                    Uuid::randomHex(),
                    TestDefaults::SALES_CHANNEL,
                    [
                        SalesChannelContextService::LANGUAGE_ID => Defaults::LANGUAGE_SYSTEM,
                    ]
                );

            foreach ($this->cheapestPriceSortingProvider() as $message => $case) {
                $context->setRuleIds($ids->getList($case['rules']));

                $this->assertSorting($message, $ids, $context, $case, FieldSorting::ASCENDING);

                $this->assertSorting($message, $ids, $context, $case, FieldSorting::DESCENDING);
            }
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    /**
     * @return iterable<string, array{ids: list<string>, rules: list<string>}>
     */
    public function cheapestPriceSortingProvider(): iterable
    {
        foreach (require __DIR__ . '/Fixture/CheapestPriceSorting.php' as $name => $data) {
            yield $name => $data;
        }
    }

    public function testPriceSorting(): void
    {
        $ids = self::$indexedIds;

        try {
            // the plain price of the record itself, inherited from the parent when the variant has none:
            // v.4.1 = 60, p.1 = 70, v.4.2 = 70, v.2.2 = 79, v.2.1 = 80 (parent), p.5 = 110, v.6.1 = 120 (parent)
            $expected = array_values($ids->getList(['v.4.1', 'p.1', 'v.4.2', 'v.2.2', 'v.2.1', 'p.5', 'v.6.1']));

            $searcher = $this->createEntitySearcher();

            $criteria = new Criteria($expected);
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new FieldSorting('product.price', FieldSorting::ASCENDING));
            // autoIncrement breaks the 70 tie, productNumber cannot (see assertSorting())
            $criteria->addSorting(new FieldSorting('product.autoIncrement', FieldSorting::ASCENDING));

            $result = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertSame($expected, array_values($result->getIds()));

            $criteria = new Criteria($expected);
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new FieldSorting('product.price', FieldSorting::DESCENDING));
            $criteria->addSorting(new FieldSorting('product.autoIncrement', FieldSorting::DESCENDING));

            $result = $searcher->search($this->productDefinition, $criteria, $this->context);

            static::assertSame(array_reverse($expected), array_values($result->getIds()));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testPriceSortingInCurrencyWithoutIndexedPrice(): void
    {
        $ids = self::$indexedIds;

        try {
            $expected = array_values($ids->getList(['v.4.1', 'p.1', 'v.4.2', 'v.2.2', 'v.2.1', 'p.5', 'v.6.1']));

            $context = new Context(new SystemSource(), [], Uuid::randomHex(), [Defaults::LANGUAGE_SYSTEM]);

            $criteria = new Criteria($expected);
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new FieldSorting('product.price', FieldSorting::ASCENDING));
            $criteria->addSorting(new FieldSorting('product.autoIncrement', FieldSorting::ASCENDING));

            $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, $context);

            static::assertEqualsCanonicalizing($expected, array_values($result->getIds()));
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testCheapestPriceAggregation(): void
    {
        $ids = self::$indexedIds;

        $context = $this->context;

        try {
            $affected = [...$ids->prefixed('p.'), ...$ids->prefixed('v.')];
            $criteria = new Criteria(array_values($affected));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new OrFilter([
                new NandFilter([new EqualsFilter('product.parentId', null)]),
                new EqualsFilter('product.childCount', 0),
            ]));

            $criteria->addAggregation(new StatsAggregation('price', 'product.cheapestPrice'));

            $aggregator = $this->createEntityAggregator();

            $cases = $this->providerCheapestPriceAggregation();

            foreach ($cases as $message => $case) {
                $context->setRuleIds($ids->getList($case['rules']));

                $result = $aggregator->aggregate($this->productDefinition, $criteria, $context);

                $aggregation = $result->get('price');

                static::assertInstanceOf(StatsResult::class, $aggregation);
                static::assertSame($case['min'], $aggregation->getMin(), \sprintf('Case `%s` failed', $message));
                static::assertSame($case['max'], $aggregation->getMax(), \sprintf('Case `%s` failed', $message));
            }
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testCheapestPriceSortingUsesNoScript(): void
    {
        $ids = self::$indexedIds;
        $profiler = $this->startRecordingSearchRequests();
        $searcher = $this->createEntitySearcher();

        foreach ($this->cheapestPriceScoreContexts() as $name => $context) {
            foreach ([FieldSorting::ASCENDING, FieldSorting::DESCENDING] as $direction) {
                foreach ([false, true] as $listing) {
                    $message = \sprintf('%s, %s%s', $name, $direction, $listing ? ', listing' : '');

                    $criteria = new Criteria(array_values([...$ids->prefixed('p.'), ...$ids->prefixed('v.')]));
                    $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
                    $criteria->addSorting(
                        new FieldSorting('product.cheapestPrice', $direction),
                        new FieldSorting('product.autoIncrement', $direction),
                    );

                    if ($listing) {
                        $criteria->addGroupField(new FieldGrouping('displayGroup'));
                        $criteria->addPostFilter(new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 80]));
                        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
                        $criteria->setLimit(8);
                    }

                    $profiler->resetRequests();
                    $sorted = $searcher->search($this->productDefinition, $criteria, $context);

                    $requests = $profiler->getCalledRequests();
                    static::assertCount(1, $requests, $message);
                    static::assertArrayHasKey('function_score', $requests[0]['request']['body']['query'], $message);
                    static::assertSame(['_score', 'autoIncrement'], array_map(array_key_first(...), $requests[0]['request']['body']['sort']), $message);

                    $criteria->addSorting(new FieldSorting('cheapestPrice', $direction));

                    $profiler->resetRequests();
                    $sortedByScript = $searcher->search($this->productDefinition, $criteria, $context);

                    $requests = $profiler->getCalledRequests();
                    static::assertCount(1, $requests, $message);
                    static::assertSame(['_script', 'autoIncrement', '_script'], array_map(array_key_first(...), $requests[0]['request']['body']['sort']), $message);
                    static::assertGreaterThan($listing ? 7 : 20, \count($sortedByScript->getIds()), $message);
                    static::assertSame(array_values($sortedByScript->getIds()), array_values($sorted->getIds()), $message);
                    static::assertSame($sortedByScript->getTotal(), $sorted->getTotal(), $message);
                    static::assertNull($sorted->getDataFieldOfId((string) $sorted->firstId(), '_score'), $message);
                }
            }
        }
    }

    public function testCheapestPriceSortingUsesTheScriptForNegativePrices(): void
    {
        $ids = self::$indexedIds;
        $this->ids = $ids;

        try {
            $this->productRepository->upsert([
                (new ProductBuilder($ids, 'negative-price', 300))->price(-5)->visibility()->build(),
            ], $this->context);

            $criteria = new Criteria($ids->getList(['p.5', 'negative-price', 'p.1']));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new FieldSorting('product.cheapestPrice'));

            $profiler = $this->startRecordingSearchRequests();
            $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, $this->context);

            static::assertSame(array_values($ids->getList(['negative-price', 'p.1', 'p.5'])), array_values($result->getIds()));

            $requests = $profiler->getCalledRequests();
            static::assertNotCount(0, $requests);
            static::assertSame(['_script'], array_map(array_key_first(...), $requests[array_key_last($requests)]['request']['body']['sort']));
        } finally {
            $this->productRepository->delete([['id' => $ids->get('negative-price')]], $this->context);
        }
    }

    public function testCheapestPriceRangeUsesNoScript(): void
    {
        $ids = self::$indexedIds;
        $profiler = $this->startRecordingSearchRequests();
        $aggregator = $this->createEntityAggregator();

        $filter = [new EqualsAnyFilter('product.id', array_values($ids->getList(['p.5', 'v.2.1', 'v.9.2'])))];

        $criteria = new Criteria(array_values([...$ids->prefixed('p.'), ...$ids->prefixed('v.')]));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addFilter(new OrFilter([
            new NandFilter([new EqualsFilter('product.parentId', null)]),
            new EqualsFilter('product.childCount', 0),
        ]));
        $criteria->addAggregation(
            new StatsAggregation('price', 'product.cheapestPrice', sum: false, avg: false),
            new StatsAggregation('script-price', 'product.cheapestPrice'),
            new FilterAggregation('filtered-price-filter', new StatsAggregation('filtered-price', 'product.cheapestPrice', sum: false, avg: false), $filter),
            new FilterAggregation('filtered-script-price-filter', new StatsAggregation('filtered-script-price', 'product.cheapestPrice'), $filter),
            new TermsAggregation('stock', 'product.stock'),
        );

        foreach ($this->cheapestPriceScoreContexts() as $message => $context) {
            $profiler->resetRequests();
            $result = $aggregator->aggregate($this->productDefinition, $criteria, $context);

            $requests = $profiler->getCalledRequests();
            static::assertCount(1, $requests, $message);
            $searches = $requests[0]['request']['body'];
            static::assertCount(10, $searches, $message);
            static::assertStringNotContainsString('painless', json_encode(\array_slice($searches, 0, 8), \JSON_THROW_ON_ERROR), $message);
            static::assertSame(['script-price', 'filtered-script-price-filter', 'stock'], array_keys($searches[9]['aggregations']), $message);
            static::assertInstanceOf(TermsResult::class, $result->get('stock'), $message);
            static::assertNotEquals($result->get('script-price'), $result->get('filtered-script-price'), $message);

            foreach (['price' => 'script-price', 'filtered-price' => 'filtered-script-price'] as $name => $scriptName) {
                $range = $result->get($name);
                $stats = $result->get($scriptName);

                static::assertInstanceOf(StatsResult::class, $range, $message);
                static::assertInstanceOf(StatsResult::class, $stats, $message);
                static::assertIsFloat($stats->getMin(), $message);
                static::assertGreaterThan($stats->getMin(), $stats->getMax(), $message);
                static::assertSame($stats->getMin(), $range->getMin(), $message);
                static::assertSame($stats->getMax(), $range->getMax(), $message);
                static::assertNull($range->getAvg(), $message);
                static::assertNull($range->getSum(), $message);
            }
        }

        foreach ($this->providerCheapestPriceAggregation() as $message => $case) {
            $context = Context::createDefaultContext();
            $context->setRuleIds($ids->getList($case['rules']));

            $range = $aggregator->aggregate($this->productDefinition, $criteria, $context)->get('price');

            static::assertInstanceOf(StatsResult::class, $range);
            static::assertSame($case['min'], $range->getMin(), $message);
            static::assertSame($case['max'], $range->getMax(), $message);
        }
    }

    public function testCheapestPriceRangeUsesTheScriptForNegativePrices(): void
    {
        $ids = self::$indexedIds;
        $this->ids = $ids;

        try {
            $this->productRepository->upsert([
                (new ProductBuilder($ids, 'negative-price', 300))->price(-5)->visibility()->build(),
            ], $this->context);

            $criteria = new Criteria($ids->getList(['p.5', 'negative-price', 'p.1']));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new StatsAggregation('price', 'product.cheapestPrice', sum: false, avg: false));

            $profiler = $this->startRecordingSearchRequests();
            $range = $this->createEntityAggregator()->aggregate($this->productDefinition, $criteria, $this->context)->get('price');

            static::assertInstanceOf(StatsResult::class, $range);
            static::assertSame(-5.0, $range->getMin());
            static::assertSame(110.0, $range->getMax());

            $requests = $profiler->getCalledRequests();
            static::assertCount(2, $requests);
            static::assertCount(4, $requests[0]['request']['body']);
            static::assertArrayHasKey('script', $requests[1]['request']['body']['aggregations']['price']['stats']);
        } finally {
            $this->productRepository->delete([['id' => $ids->get('negative-price')]], $this->context);
        }
    }

    public function testCheapestPricePercentageFilterAndSorting(): void
    {
        $ids = self::$indexedIds;

        try {
            $context = static::getContainer()->get(SalesChannelContextFactory::class)
                ->create(
                    Uuid::randomHex(),
                    TestDefaults::SALES_CHANNEL,
                    [
                        SalesChannelContextService::LANGUAGE_ID => Defaults::LANGUAGE_SYSTEM,
                    ]
                );

            $searcher = $this->createEntitySearcher();

            $cases = $this->providerCheapestPricePercentageFilterAndSorting();

            /**
             * @var string $message
             */
            foreach ($cases as $message => $case) {
                $criteria = new Criteria($ids->prefixed('product-'));
                $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

                if ($case['operator']) {
                    $operator = (string) $case['operator'];
                    $percentage = (float) $case['percentage'];

                    $criteria->addFilter(
                        new RangeFilter('product.cheapestPrice.percentage', [
                            $operator => $percentage,
                        ])
                    );
                }

                $criteria->addSorting(new FieldSorting('product.cheapestPrice.percentage', $case['direction']));
                $criteria->addSorting(new FieldSorting('product.productNumber', $case['direction']));

                $result = $searcher->search($this->productDefinition, $criteria, $context->getContext());

                static::assertCount(is_countable($case['ids']) ? \count($case['ids']) : 0, $result->getIds(), \sprintf('Case `%s` failed', $message));
                static::assertSame(array_map(static fn (string $id): string => $ids->get($id), $case['ids']), $result->getIds(), \sprintf('Case `%s` failed', $message));
            }
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    /**
     * @return \Generator<array{ids: array<string>, operator: RangeFilter::*|null, percentage: float|null, direction: FieldSorting::*}>
     */
    public function providerCheapestPricePercentageFilterAndSorting(): \Generator
    {
        yield 'Test filter with greater than 50 percent ratio sorted descending' => [
            'ids' => ['product-3', 'product-5', 'product-2'],
            'operator' => RangeFilter::GT,
            'percentage' => 50,
            'direction' => FieldSorting::DESCENDING,
        ];

        yield 'Test filter with greater than 50 percent ratio sorted ascending' => [
            'ids' => ['product-2', 'product-5', 'product-3'],
            'operator' => RangeFilter::GT,
            'percentage' => 50,
            'direction' => FieldSorting::ASCENDING,
        ];

        yield 'Test filter with less than 50 percent ratio sorted descending' => [
            'ids' => ['product-4', 'product-1'],
            'operator' => RangeFilter::LT,
            'percentage' => 50,
            'direction' => FieldSorting::DESCENDING,
        ];

        yield 'Test filter with less than 50 percent ratio sorted ascending' => [
            'ids' => ['product-1', 'product-4'],
            'operator' => RangeFilter::LT,
            'percentage' => 50,
            'direction' => FieldSorting::ASCENDING,
        ];

        yield 'Test percent ratio sorted descending' => [
            'ids' => ['product-3', 'product-5', 'product-2', 'product-4', 'product-1', 'product-7', 'product-6'],
            'operator' => null,
            'percentage' => null,
            'direction' => FieldSorting::DESCENDING,
        ];

        yield 'Test percent ratio sorted ascending' => [
            'ids' => ['product-6', 'product-7', 'product-1', 'product-4', 'product-2', 'product-5', 'product-3'],
            'operator' => null,
            'percentage' => null,
            'direction' => FieldSorting::ASCENDING,
        ];
    }

    public function testNestedSorting(): void
    {
        $ids = self::$indexedIds;

        $criteria = new Criteria($ids->prefixed('sort.'));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addSorting(new FieldSorting('tags.name'));

        $searcher = $this->createEntitySearcher();
        $result = $searcher->search($this->productDefinition, $criteria, $this->context);

        static::assertSame($ids->get('sort.bisasam'), $result->getIds()[0]);
        static::assertSame($ids->get('sort.glumanda'), $result->getIds()[1]);
        static::assertSame($ids->get('sort.pikachu'), $result->getIds()[2]);

        $criteria = new Criteria($ids->prefixed('sort.'));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addSorting(new FieldSorting('tags.name', FieldSorting::DESCENDING));
        $result = $searcher->search($this->productDefinition, $criteria, $this->context);

        static::assertSame($ids->get('sort.pikachu'), $result->getIds()[0]);
        static::assertSame($ids->get('sort.glumanda'), $result->getIds()[1]);
        static::assertSame($ids->get('sort.bisasam'), $result->getIds()[2]);
    }

    public function testCheapestPricePercentageAggregation(): void
    {
        $ids = self::$indexedIds;

        $context = $this->context;

        try {
            $criteria = new Criteria($ids->prefixed('product-'));
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $criteria->addAggregation(new StatsAggregation('percentage', 'product.cheapestPrice.percentage'));

            $aggregator = $this->createEntityAggregator();

            $result = $aggregator->aggregate($this->productDefinition, $criteria, $context);

            $aggregation = $result->get('percentage');

            static::assertInstanceOf(StatsResult::class, $aggregation);
            static::assertSame(0.0, $aggregation->getMin());
            static::assertSame(100.0, $aggregation->getMax());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testLanguageFieldsWorkSimilarToDAL(): void
    {
        $ids = self::$indexedIds;

        $context = $this->createIndexingContext();

        $dal1 = $ids->getBytes('dal-1');

        // Fetch: Default language
        $esProducts = $this->definition->fetch([$dal1], $context);

        $esProduct = $esProducts[$ids->get('dal-1')];

        $criteria = new Criteria([$ids->get('dal-1')]);
        $dalProduct = $this->productRepository->search($criteria, $context)->getEntities()->first();

        static::assertInstanceOf(ProductEntity::class, $dalProduct);
        static::assertSame((string) $dalProduct->getTranslation('name'), (string) $esProduct['name'][Defaults::LANGUAGE_SYSTEM]);
        static::assertSame((string) $dalProduct->getTranslation('description'), (string) $esProduct['description'][Defaults::LANGUAGE_SYSTEM]);
        static::assertSame($dalProduct->getTranslation('customFields'), $esProduct['customFields'][Defaults::LANGUAGE_SYSTEM]);

        // Fetch: Second language
        $languageContext = new Context(new SystemSource(), [], Defaults::CURRENCY, [$ids->get('language-1'), Defaults::LANGUAGE_SYSTEM]);
        $languageContext->addExtensions($context->getExtensions());
        $esProducts = $this->definition->fetch([$dal1], $languageContext);

        $esProduct = $esProducts[$ids->get('dal-1')];

        $criteria = new Criteria([$ids->get('dal-1')]);
        $dalProduct = $this->productRepository->search($criteria, $languageContext)->getEntities()->first();

        static::assertInstanceOf(ProductEntity::class, $dalProduct);
        static::assertSame((string) $dalProduct->getTranslation('name'), (string) $esProduct['name'][$ids->get('language-1')]);
        static::assertSame((string) $dalProduct->getTranslation('description'), (string) $esProduct['description'][$ids->get('language-1')]);
        static::assertSame($dalProduct->getTranslation('customFields'), $esProduct['customFields'][Defaults::LANGUAGE_SYSTEM]);

        // Fetch: Third language
        $languageContext = new Context(new SystemSource(), [], Defaults::CURRENCY, [$ids->get('language-2'), $ids->get('language-1'), Defaults::LANGUAGE_SYSTEM]);
        $languageContext->addExtensions($context->getExtensions());
        $esProducts = $this->definition->fetch([$dal1], $languageContext);

        $esProduct = $esProducts[$ids->get('dal-1')];

        $criteria = new Criteria([$ids->get('dal-1')]);
        $dalProduct = $this->productRepository->search($criteria, $languageContext)->getEntities()
            ->first();

        static::assertInstanceOf(ProductEntity::class, $dalProduct);
        static::assertSame((string) $dalProduct->getTranslation('name'), (string) $esProduct['name'][$ids->get('language-2')]);
        static::assertSame((string) $dalProduct->getTranslation('description'), (string) $esProduct['description'][$ids->get('language-2')]);
        static::assertSame($dalProduct->getTranslation('customFields'), $esProduct['customFields'][Defaults::LANGUAGE_SYSTEM]);

        // Fetch: Second language variant fallback to parent
        $languageContext = new Context(new SystemSource(), [], Defaults::CURRENCY, [$ids->get('language-2'), $ids->get('language-1'), Defaults::LANGUAGE_SYSTEM]);
        $languageContext->addExtensions($context->getExtensions());
        $languageContext->setConsiderInheritance(true);

        $dal21 = $ids->getBytes('dal-2.1');

        $esProducts = $this->definition->fetch([$dal21], $languageContext);

        $esProduct = $esProducts[$ids->get('dal-2.1')];

        $criteria = new Criteria([$ids->get('dal-2.1')]);
        $dalProduct = $this->productRepository->search($criteria, $languageContext)->getEntities()->first();

        static::assertInstanceOf(ProductEntity::class, $dalProduct);
        static::assertSame((string) $dalProduct->getTranslation('name'), (string) $esProduct['name'][$ids->get('language-2')]);
        static::assertSame((string) $dalProduct->getTranslation('description'), (string) $esProduct['description'][$ids->get('language-1')]);
        static::assertSame($dalProduct->getTranslation('customFields'), $esProduct['customFields'][Defaults::LANGUAGE_SYSTEM]);

        // Fetch: Fallback through parent to variant in other language
        $languageContext = new Context(new SystemSource(), [], Defaults::CURRENCY, [$ids->get('language-3'), $ids->get('language-2'), Defaults::LANGUAGE_SYSTEM]);
        $languageContext->addExtensions($context->getExtensions());
        $languageContext->setConsiderInheritance(true);

        $dal22 = $ids->getBytes('dal-2.2');

        $esProducts = $this->definition->fetch([$dal22], $languageContext);

        $esProduct = $esProducts[$ids->get('dal-2.2')];

        $criteria = new Criteria([$ids->get('dal-2.2')]);
        $dalProduct = $this->productRepository->search($criteria, $languageContext)->getEntities()->first();

        static::assertInstanceOf(ProductEntity::class, $dalProduct);
        static::assertSame((string) $dalProduct->getTranslation('name'), (string) $esProduct['name'][$ids->get('language-2')]);
        static::assertSame((string) $dalProduct->getTranslation('description'), (string) $esProduct['description'][$ids->get('language-2')]);
        static::assertSame($dalProduct->getTranslation('customFields'), $esProduct['customFields'][Defaults::LANGUAGE_SYSTEM]);

        // Fetch: Fallback to parent on null-entry
        $languageContext = new Context(new SystemSource(), [], Defaults::CURRENCY, [$ids->get('language-1'), Defaults::LANGUAGE_SYSTEM]);
        $languageContext->addExtensions($context->getExtensions());
        $languageContext->setConsiderInheritance(true);

        $dal22 = $ids->getBytes('dal-2.2');

        $esProducts = $this->definition->fetch([$dal22], $languageContext);

        $esProduct = $esProducts[$ids->get('dal-2.2')];

        $criteria = new Criteria([$ids->get('dal-2.2')]);
        $dalProduct = $this->productRepository->search($criteria, $languageContext)->getEntities()->first();

        static::assertInstanceOf(ProductEntity::class, $dalProduct);
        static::assertSame((string) $dalProduct->getTranslation('name'), (string) $esProduct['name'][$ids->get('language-1')]);
        static::assertSame((string) $dalProduct->getTranslation('description'), (string) $esProduct['description'][$ids->get('language-1')]);
        static::assertSame($dalProduct->getTranslation('customFields'), $esProduct['customFields'][Defaults::LANGUAGE_SYSTEM]);
    }

    public function testReleaseDate(): void
    {
        $ids = self::$indexedIds;

        $dal1 = $ids->getBytes('dal-1');

        $products = $this->definition->fetch([$dal1], $this->createIndexingContext());

        $product = $products[$ids->get('dal-1')];

        static::assertSame('2019-01-01T10:11:00.000+00:00', $product['releaseDate']);
    }

    public function testProductSizeWidthHeightStockSales(): void
    {
        $ids = self::$indexedIds;

        $dal1 = $ids->getBytes('dal-1');

        $products = $this->definition->fetch([$dal1], $this->createIndexingContext());

        $product = $products[$ids->get('dal-1')];

        static::assertSame(12.3, $product['weight']);
        static::assertSame(9.3, $product['height']);
        static::assertSame(1.3, $product['width']);
        static::assertSame(2, $product['stock']);
        static::assertSame(0, $product['sales']);
    }

    public function testCategoriesProperties(): void
    {
        $ids = self::$indexedIds;

        $dal1 = $ids->getBytes('dal-1');

        $products = $this->definition->fetch([$dal1], $this->createIndexingContext());

        $product = $products[$ids->get('dal-1')];
        if (Feature::isActive('v6.8.0.0')) {
            // categoriesRo is removed from the documents with v6.8.0.0, categoryTree holds the ids
            $categoryIds = $product['categoryTree'];
        } else {
            $categoryIds = \array_column($product['categoriesRo'], 'id');
        }

        static::assertContains($ids->get('c1'), $categoryIds);
        static::assertContains($ids->get('c2'), $categoryIds);

        static::assertContains($ids->get('red'), $product['propertyIds']);
        static::assertContains($ids->get('xl'), $product['propertyIds']);
    }

    public function testCustomFieldsGetMapped(): void
    {
        $mapping = $this->definition->getMapping($this->context);

        $languages = $this->languageRepository->searchIds(new Criteria(), $this->context)->getIds();

        $expected = [
            'properties' => [],
        ];

        foreach ($languages as $language) {
            static::assertIsString($language);
            $expected['properties'][$language] = [
                'type' => 'object',
                'dynamic' => true,
                'properties' => [
                    'test_bool' => [
                        'type' => 'boolean',
                    ],
                    'test_date' => [
                        'type' => 'date',
                        'format' => 'yyyy-MM-dd HH:mm:ss.SSS||strict_date_optional_time||epoch_millis',
                        'ignore_malformed' => true,
                    ],
                    'test_float' => [
                        'type' => 'double',
                    ],
                    'test_int' => [
                        'type' => 'long',
                    ],
                    'test_object' => [
                        'type' => 'object',
                        'dynamic' => true,
                    ],
                    'test_select' => AbstractElasticsearchDefinition::KEYWORD_FIELD + AbstractElasticsearchDefinition::SEARCH_FIELD,
                    'test_html' => AbstractElasticsearchDefinition::KEYWORD_FIELD + AbstractElasticsearchDefinition::SEARCH_FIELD,
                    'test_text' => AbstractElasticsearchDefinition::KEYWORD_FIELD + AbstractElasticsearchDefinition::SEARCH_FIELD,
                    'test_unmapped' => AbstractElasticsearchDefinition::KEYWORD_FIELD + AbstractElasticsearchDefinition::SEARCH_FIELD,
                    'testFloatingField' => [
                        'type' => 'double',
                    ],
                    'testField' => AbstractElasticsearchDefinition::KEYWORD_FIELD + AbstractElasticsearchDefinition::SEARCH_FIELD,
                    'a' => AbstractElasticsearchDefinition::KEYWORD_FIELD + AbstractElasticsearchDefinition::SEARCH_FIELD,
                    'b' => AbstractElasticsearchDefinition::KEYWORD_FIELD + AbstractElasticsearchDefinition::SEARCH_FIELD,
                    'c' => AbstractElasticsearchDefinition::KEYWORD_FIELD + AbstractElasticsearchDefinition::SEARCH_FIELD,
                ],
            ];
        }

        static::assertEquals($expected, $mapping['properties']['customFields']);
    }

    public function testSortByCustomFieldIntAsc(): void
    {
        $ids = self::$indexedIds;

        $context = $this->context;

        try {
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new FieldSorting('customFields.test_int', FieldSorting::ASCENDING));

            $searcher = $this->createEntitySearcher();

            $context->addState('test');

            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();

            static::assertSame($ids->get('product-2'), $result[0]);
            static::assertSame($ids->get('product-1'), $result[1]);
        } catch (\Exception $e) {
            static::tearDown();

            throw $e;
        }
    }

    public function testSortByCustomFieldIntDesc(): void
    {
        $ids = self::$indexedIds;

        $context = $this->context;

        try {
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new FieldSorting('customFields.test_int', FieldSorting::DESCENDING));
            $criteria->addSorting(new FieldSorting('productNumber', FieldSorting::ASCENDING));

            $searcher = $this->createEntitySearcher();

            $context->addState('test');

            /** @var array<string> $result */
            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();

            static::assertSame($ids->get('variant-3.1'), $result[0], (string) $ids->getKey($result[0])); // has 8000000000
            static::assertSame($ids->get('variant-3.2'), $result[1], (string) $ids->getKey($result[1])); // has 8000000000
            static::assertSame($ids->get('product-1'), $result[2], (string) $ids->getKey($result[2])); // has 19999
            static::assertSame($ids->get('product-2'), $result[3], (string) $ids->getKey($result[3])); // has 200
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testCustomFieldsAreMerged(): void
    {
        $ids = self::$indexedIds;

        $context = $this->context;

        try {
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsFilter('customFields.test_int', 8000000000));
            $criteria->addSorting(new FieldSorting('customFields.test_int', FieldSorting::ASCENDING));

            $searcher = $this->createEntitySearcher();

            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();

            static::assertCount(2, $result);
            static::assertContains($ids->get('variant-3.2'), $result);
            static::assertContains($ids->get('variant-3.1'), $result);
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testCustomFieldDateType(): void
    {
        $ids = self::$indexedIds;

        $context = $this->context;

        $searcher = $this->createEntitySearcher();

        try {
            $criteria = $this->createEsAwareCriteria();
            $criteria->addSorting(new FieldSorting('customFields.test_date', FieldSorting::DESCENDING));
            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();

            static::assertSame($ids->get('product-1'), $result[0]);
            static::assertSame($ids->get('product-2'), $result[1]);

            $criteria = $this->createEsAwareCriteria();
            $criteria->addFilter(new EqualsFilter('customFields.test_date', '2000-01-01 00:00:00.000'));
            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();
            static::assertContains($ids->get('product-2'), $result);

            $criteria = $this->createEsAwareCriteria();
            $criteria->addFilter(new RangeFilter('customFields.test_date', ['gte' => '2000-01-01 00:00:00.000']));
            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();
            static::assertContains($ids->get('product-2'), $result);

            $criteria = $this->createEsAwareCriteria();
            $criteria->addFilter(new EqualsFilter('customFields.test_date', '2000-01-01'));
            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();
            static::assertContains($ids->get('product-2'), $result);

            $criteria = $this->createEsAwareCriteria();
            $criteria->addFilter(new EqualsFilter('customFields.test_date', '2000/01/01'));
            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();
            static::assertContains($ids->get('product-2'), $result);
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testSortByPropertiesCount(): void
    {
        $ids = self::$indexedIds;

        $context = $this->context;

        try {
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new CountSorting('properties.id', CountSorting::DESCENDING));
            $criteria->addSorting(new FieldSorting('productNumber', FieldSorting::ASCENDING));

            $searcher = $this->createEntitySearcher();

            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();

            static::assertSame($ids->get('dal-1'), $result[0]);
            static::assertSame($ids->get('dal-2.1'), $result[1]);
            static::assertSame($ids->get('dal-2.2'), $result[2]);
            static::assertSame($ids->get('product-1'), $result[3]);
            static::assertSame($ids->get('product-2'), $result[4]);
            static::assertSame($ids->get('product-3'), $result[5]);
            static::assertSame($ids->get('product-4'), $result[6]);
            static::assertSame($ids->get('zanother-product-3b'), $result[7]);
            static::assertSame($ids->get('cf1'), $result[8]);

            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addSorting(new CountSorting('properties.id', CountSorting::ASCENDING));
            $criteria->addSorting(new FieldSorting('productNumber', FieldSorting::DESCENDING));

            $result = array_reverse($searcher->search($this->productDefinition, $criteria, $context)->getIds());

            static::assertSame($ids->get('cf1'), $result[8]);
            static::assertSame($ids->get('zanother-product-3b'), $result[7]);
            static::assertSame($ids->get('product-4'), $result[6]);
            static::assertSame($ids->get('product-3'), $result[5]);
            static::assertSame($ids->get('product-2'), $result[4]);
            static::assertSame($ids->get('product-1'), $result[3]);
            static::assertSame($ids->get('dal-2.2'), $result[2]);
            static::assertSame($ids->get('dal-2.1'), $result[1]);
            static::assertSame($ids->get('dal-1'), $result[0]);
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testFetchFloatedCustomFieldIds(): void
    {
        $context = $this->context;

        try {
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addAggregation(new TermsAggregation('testFloatingField', 'customFields.testFloatingField'));

            $aggregator = $this->createEntityAggregator();

            $result = $aggregator->aggregate($this->productDefinition, $criteria, $context)->get('testFloatingField');

            static::assertInstanceOf(TermsResult::class, $result);
            static::assertContains('1', $result->getKeys());
            static::assertContains('1.5', $result->getKeys());
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testFilterByCustomFieldDate(): void
    {
        $ids = self::$indexedIds;

        $context = $this->context;

        try {
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsFilter('customFields.test_date', '2000-01-01 00:00:00.000'));

            $searcher = $this->createEntitySearcher();

            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();

            static::assertSame($ids->get('product-2'), $result[0]);
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testFilterByStates(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $ids = self::$indexedIds;

        $context = $this->context;

        try {
            $criteria = new Criteria();
            $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            $criteria->addFilter(new EqualsAnyFilter('states', [State::IS_DOWNLOAD]));

            $searcher = $this->createEntitySearcher();

            $result = $searcher->search($this->productDefinition, $criteria, $context)->getIds();

            static::assertCount(1, $result);
            static::assertSame($ids->get('s-4'), $result[0]);
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    public function testEmptyEntityAggregation(): void
    {
        $ids = self::$indexedIds;

        $criteria = new Criteria();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addAggregation(new EntityAggregation('manufacturer', 'manufacturerId', 'product_manufacturer'));
        $result = $this->createEntityAggregator()->aggregate($this->productDefinition, $criteria, $this->context);

        static::assertTrue($result->has('manufacturer'));
        static::assertInstanceOf(EntityResult::class, $result->get('manufacturer'));
        $agg = $result->get('manufacturer');
        static::assertNotCount(0, $agg->getEntities());

        $criteria = new Criteria();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        // p.13 has no assigned manufacturer, the aggregation should now return no manufacturers inside the collection
        $criteria->addFilter(new EqualsFilter('id', $ids->get('p.13')));
        $criteria->addAggregation(new EntityAggregation('manufacturer', 'manufacturerId', 'product_manufacturer'));
        $result = $this->createEntityAggregator()->aggregate($this->productDefinition, $criteria, $this->context);

        static::assertTrue($result->has('manufacturer'));
        static::assertInstanceOf(EntityResult::class, $result->get('manufacturer'));

        $agg = $result->get('manufacturer');
        static::assertCount(0, $agg->getEntities());
    }

    public function testVariantListingConfigShouldIndexMainProductWhenDisplayParentIsTrue(): void
    {
        $ids = self::$indexedIds;

        $criteria = new Criteria($ids->prefixed('variant-1'));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $searcher = $this->createEntitySearcher();

        $result = $searcher->search($this->productDefinition, $criteria, $this->context)->getIds();
        static::assertCount(3, $result);
    }

    public function testVariantListingConfigShouldNotIndexMainProductWhenDisplayParentIsFalse(): void
    {
        $ids = self::$indexedIds;

        $criteria = new Criteria($ids->prefixed('variant-2'));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $searcher = $this->createEntitySearcher();

        $result = $searcher->search($this->productDefinition, $criteria, $this->context)->getIds();
        static::assertCount(2, $result);
    }

    public function testRangeAggregation(): void
    {
        $data = self::$indexedIds;

        $rangesDefinition = [
            [],
            ['key' => 'all'],
            ['key' => 'custom_key', 'from' => 0, 'to' => 200],
            ['to' => 100],
            ['from' => 100, 'to' => 160],
            ['from' => 200, 'to' => 500],
            ['to' => 500],
        ];

        $rangesExpectedResult = [
            '*-*' => 7,
            'all' => 7,
            'custom_key' => 3,
            '*-100' => 2,
            '100-160' => 1,
            '200-500' => 4,
            '*-500' => 7,
        ];

        $aggregator = $this->createEntityAggregator();
        $criteria = new Criteria($data->prefixed('product-'));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addAggregation(new RangeAggregation('test-range-aggregation', 'product.stock', $rangesDefinition));

        $aggregations = $aggregator->aggregate($this->productDefinition, $criteria, $this->context);

        static::assertTrue($aggregations->has('test-range-aggregation'));
        static::assertInstanceOf(RangeResult::class, $aggregations->get('test-range-aggregation'));

        $rangesResult = $aggregations->get('test-range-aggregation')->getRanges();

        static::assertCount(\count($rangesDefinition), $rangesResult);
        foreach ($rangesResult as $key => $count) {
            static::assertArrayHasKey($key, $rangesExpectedResult);
            static::assertSame($rangesExpectedResult[$key], $count);
        }
    }

    public function testFilterCoreDateFields(): void
    {
        $criteria = $this->createEsAwareCriteria();
        $criteria->setLimit(1);
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::ASCENDING));
        $this->createEntitySearcher()->search($this->productDefinition, $criteria, $this->context);

        $criteria = $this->createEsAwareCriteria();
        $criteria->setLimit(1);
        $criteria->addSorting(new FieldSorting('releaseDate', FieldSorting::ASCENDING));
        $this->createEntitySearcher()->search($this->productDefinition, $criteria, $this->context);

        $criteria = $this->createEsAwareCriteria();
        $criteria->addFilter(new EqualsFilter('releaseDate', '2019-01-01 10:11:00.000'));
        $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, $this->context);

        static::assertCount(4, $result->getIds());

        $criteria = $this->createEsAwareCriteria();
        $criteria->addFilter(new EqualsFilter('createdAt', '2019-01-01 10:11:00.000'));
        $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, $this->context);

        static::assertCount(1, $result->getIds());

        // Test with non-zero ms
        $criteria = $this->createEsAwareCriteria();
        $criteria->addFilter(new EqualsFilter('createdAt', '2019-01-01 10:11:00.123'));
        $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, $this->context);

        static::assertCount(0, $result->getIds());

        $criteria = $this->createEsAwareCriteria();
        $criteria->addFilter(new EqualsFilter('releaseDate', '2019/01/01 10:11:00'));
        $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, $this->context);

        static::assertCount(4, $result->getIds());

        $criteria = $this->createEsAwareCriteria();
        $criteria->addFilter(new EqualsFilter('createdAt', '2019/01/01 10:11:00'));
        $result = $this->createEntitySearcher()->search($this->productDefinition, $criteria, $this->context);

        static::assertCount(1, $result->getIds());
    }

    public function testDateFieldsKeepMillisecondsLikeTheDal(): void
    {
        $ids = self::$indexedIds;

        $this->productRepository->upsert([
            (new ProductBuilder($ids, 'ms-late', 10))
                ->price(100)
                ->visibility()
                ->releaseDate('2019-01-03 10:11:00.357')
                ->createdAt('2019-01-03 10:11:00.357')
                ->build(),
            (new ProductBuilder($ids, 'ms-early', 10))
                ->price(100)
                ->visibility()
                ->releaseDate('2019-01-03 10:11:00.123')
                ->createdAt('2019-01-03 10:11:00.123')
                ->build(),
        ], $this->context);

        try {
            $document = $this->definition->fetch([$ids->getBytes('ms-late')], $this->createIndexingContext())[$ids->get('ms-late')];
            static::assertSame('2019-01-03T10:11:00.357+00:00', $document['createdAt']);
            static::assertSame('2019-01-03T10:11:00.357+00:00', $document['releaseDate']);

            $cases = [
                'equals with milliseconds' => [
                    (new Criteria($ids->getList(['ms-early', 'ms-late'])))
                        ->addFilter(new EqualsFilter('createdAt', '2019-01-03 10:11:00.357')),
                    ['ms-late'],
                ],
                'gte with milliseconds' => [
                    (new Criteria($ids->getList(['ms-early', 'ms-late'])))
                        ->addFilter(new RangeFilter('createdAt', [RangeFilter::GTE => '2019-01-03 10:11:00.200'])),
                    ['ms-late'],
                ],
                'ascending within one second' => [
                    (new Criteria($ids->getList(['ms-late', 'ms-early'])))
                        ->addSorting(new FieldSorting('createdAt', FieldSorting::ASCENDING)),
                    ['ms-early', 'ms-late'],
                ],
                'descending within one second' => [
                    (new Criteria($ids->getList(['ms-early', 'ms-late'])))
                        ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING)),
                    ['ms-late', 'ms-early'],
                ],
            ];

            foreach ($cases as $case => [$criteria, $expected]) {
                $esCriteria = clone $criteria;
                $esCriteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

                $results = [
                    'DAL' => $this->productRepository->searchIds($criteria, $this->context)->getIds(),
                    'Elasticsearch' => $this->createEntitySearcher()->search($this->productDefinition, $esCriteria, $this->context)->getIds(),
                ];

                foreach ($results as $source => $actual) {
                    static::assertSame(array_values($ids->getList($expected)), $actual, $source . ': ' . $case);
                }
            }

            $criteria = new Criteria($ids->getList(['ms-early', 'ms-late']));
            $criteria->addAggregation(new MaxAggregation('max-created-at', 'product.createdAt'));

            $esCriteria = clone $criteria;
            $esCriteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $results = [
                'DAL' => $this->productRepository->aggregate($criteria, $this->context),
                'Elasticsearch' => $this->createEntityAggregator()->aggregate($this->productDefinition, $esCriteria, $this->context),
            ];

            foreach ($results as $source => $aggregations) {
                $max = $aggregations->get('max-created-at');
                static::assertInstanceOf(MaxResult::class, $max);

                $value = $max->getMax();
                $millis = \is_string($value) ? (int) (new \DateTimeImmutable($value))->format('Uv') : (int) $value;
                static::assertSame(1546510260357, $millis, $source);
            }
        } finally {
            $this->productRepository->delete([['id' => $ids->get('ms-late')], ['id' => $ids->get('ms-early')]], $this->context);
        }
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    private function buildIndex(): IdsCollection
    {
        try {
            $this->connection->executeStatement('DELETE FROM product');

            $this->clearElasticsearch();

            $this->resetStopWords();

            $this->ids->set('currency', $this->currencyId);
            $this->ids->set('anotherCurrency', $this->anotherCurrencyId);
            $currencies = [
                [
                    'id' => $this->currencyId,
                    'name' => 'test',
                    'factor' => 1,
                    'symbol' => 'A',
                    'decimalPrecision' => 2,
                    'shortName' => 'A',
                    'isoCode' => 'A',
                    'itemRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.05, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
                    'totalRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.05, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
                ],
                [
                    'id' => $this->anotherCurrencyId,
                    'name' => 'test',
                    'factor' => 0.001,
                    'symbol' => 'B',
                    'decimalPrecision' => 2,
                    'shortName' => 'B',
                    'isoCode' => 'B',
                    'itemRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.05, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
                    'totalRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.05, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
                ],
            ];

            static::getContainer()
                ->get('currency.repository')
                ->upsert($currencies, $this->context);

            $this->createData();

            $this->indexElasticSearch();

            $criteria = new Criteria();
            $criteria->addFilter(
                new NandFilter([new EqualsFilter('salesChannelDomains.id', null)])
            );

            $index = $this->helper->getIndexName($this->productDefinition);

            $exists = $this->client->indices()->exists(['index' => $index]);
            static::assertTrue($exists, 'Expected elasticsearch indices present');

            return $this->ids;
        } catch (\Exception $e) {
            $this->tearDown();

            throw $e;
        }
    }

    /**
     * @param array{ids: list<string>, rules: list<string>} $case
     */
    private function assertSorting(string $message, IdsCollection $ids, SalesChannelContext $context, array $case, string $direction): void
    {
        $criteria = new Criteria(
            [...$ids->prefixed('p.'), ...$ids->prefixed('v.')]
        );
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $criteria->addSorting(new FieldSorting('product.cheapestPrice', $direction));
        // autoIncrement is the tie-breaker for equal prices: productNumber cannot break ties between
        // sibling variants, as it is indexed multi-valued ([own, parent]) and an ascending sort uses
        // the minimum, which is the shared parent product number
        $criteria->addSorting(new FieldSorting('product.autoIncrement', $direction));

        $criteria->addFilter(
            new OrFilter([
                new NandFilter([new EqualsFilter('product.parentId', null)]),
                new EqualsFilter('product.childCount', 0),
            ])
        );

        $searcher = $this->createEntitySearcher();
        $result = $searcher->search($this->productDefinition, $criteria, $context->getContext());

        $expected = $case['ids'];
        if ($direction === FieldSorting::DESCENDING) {
            $expected = array_reverse($expected);
        }

        $actual = array_values($result->getIds());

        foreach ($expected as $index => $key) {
            $id = $actual[$index];
            static::assertSame($ids->get($key), $id, \sprintf('Case `%s` failed for %s', $message, $key));
        }
    }

    /**
     * @return array<string, Context>
     */
    private function cheapestPriceScoreContexts(): array
    {
        $ids = self::$indexedIds;

        $converted = new Context(new SystemSource(), [$ids->get('rule-b')], Uuid::randomHex(), currencyFactor: 1.137);
        $converted->getRounding()->setInterval(0.05);

        return [
            'default currency' => Context::createDefaultContext(),
            'rule prices' => new Context(new SystemSource(), [$ids->get('rule-b'), Uuid::randomHex(), $ids->get('rule-a')]),
            'prices of the currency before converted prices' => new Context(new SystemSource(), [$ids->get('rule-a')], $ids->get('currency'), currencyFactor: 1.25),
            'converted prices with cash rounding' => $converted,
            'net prices' => new Context(new SystemSource(), [$ids->get('rule-a')], taxState: CartPrice::TAX_STATE_NET),
        ];
    }

    private function startRecordingSearchRequests(): ClientProfiler
    {
        if (!$this->client instanceof ClientProfiler) {
            static::markTestSkipped('The OpenSearch client only records requests when kernel.debug is enabled.');
        }

        $this->client->resetRequests();

        return $this->client;
    }

    /**
     * @return iterable<string, array{min: float, max: float, rules: list<string>}>
     */
    private function providerCheapestPriceAggregation(): iterable
    {
        yield 'With no rules' => ['min' => 60.0, 'max' => 190.0, 'rules' => []];
        yield 'With rule a' => ['min' => 60.0, 'max' => 220.0, 'rules' => ['rule-a']];
        yield 'With rule b' => ['min' => 60.0, 'max' => 200.0, 'rules' => ['rule-b']];
        yield 'With rule a+b' => ['min' => 60.0, 'max' => 220.0, 'rules' => ['rule-a', 'rule-b']];
        yield 'With rule b+a' => ['min' => 60.0, 'max' => 220.0, 'rules' => ['rule-b', 'rule-a']];
    }

    private function createData(): void
    {
        $secondLanguage = $this->createLanguage();
        $this->ids->set('language-1', $secondLanguage);
        $thirdLanguage = $this->createLanguage($secondLanguage);
        $this->ids->set('language-2', $thirdLanguage);
        $fourthLanguage = $this->createLanguage();
        $this->ids->set('language-3', $fourthLanguage);
        $this->createSalesChannel(['id' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT]);

        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM custom_field');

        $customFieldRepository = static::getContainer()->get('custom_field_set.repository');

        $customFields = require __DIR__ . '/Fixture/CustomFields.php';

        $customFieldRepository->create([
            [
                'name' => 'swag_example_set',
                'config' => [
                    'label' => [
                        'en-GB' => 'English custom field set label',
                        'de-DE' => 'German custom field set label',
                    ],
                ],
                'relations' => [
                    [
                        'entityName' => 'product',
                    ],
                ],
                'customFields' => $customFields,
            ],
        ], $this->context);

        $customMapping = \array_combine(\array_column($customFields, 'name'), \array_column($customFields, 'type'));

        (new \ReflectionProperty(ElasticsearchIndexingUtils::class, 'customFieldsTypes'))->setValue(
            $this->utils,
            ['product' => $customMapping],
        );

        $products = ProductsFixture::get($this->ids, $secondLanguage, $thirdLanguage);

        $this->productRepository->create($products, $this->context);

        $products = [
            [
                'id' => $this->ids->get('variant-1'),
                'variantListingConfig' => [
                    'displayParent' => true,
                    'mainVariantId' => $this->ids->get('variant-1.1'),
                ],
            ],
            [
                'id' => $this->ids->get('variant-2'),
                'variantListingConfig' => [
                    'displayParent' => false,
                    'mainVariantId' => $this->ids->get('variant-2.1'),
                ],
            ],
        ];

        $this->productRepository->update($products, $this->context);
    }

    private function createLanguage(?string $parentId = null): string
    {
        $id = Uuid::randomHex();

        $languageRepository = static::getContainer()->get('language.repository');

        $languageRepository->create(
            [
                [
                    'id' => $id,
                    'name' => \sprintf('name-%s', $id),
                    'localeId' => $this->getLocaleIdOfSystemLanguage(),
                    'parentId' => $parentId,
                    'active' => true,
                    'translationCode' => [
                        'code' => 'de-DE-' . Uuid::randomHex(),
                        'name' => 'Test locale',
                        'territory' => 'test',
                    ],
                    'salesChannels' => [
                        ['id' => TestDefaults::SALES_CHANNEL],
                    ],
                    'salesChannelDefaultAssignments' => [
                        ['id' => TestDefaults::SALES_CHANNEL],
                    ],
                ],
            ],
            $this->context
        );

        return $id;
    }

    private function createIndexingContext(): Context
    {
        $context = $this->context;
        $context->addExtension('currencies', static::getContainer()->get('currency.repository')->search(new Criteria(), $this->context));

        return $context;
    }

    /**
     * Some tests use terms that are excluded by the default configuration in the administration.
     * Therefore we reset the configuration.
     */
    private function resetStopWords(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE `product_search_config` SET `excluded_terms` = "[]"');
    }

    /**
     * @return float|list<string>
     */
    private function normalizeAggregationResult(?AggregationResult $result): float|array
    {
        if ($result instanceof MaxResult) {
            static::assertIsNumeric($result->getMax());

            return (float) $result->getMax();
        }

        static::assertInstanceOf(TermsResult::class, $result);
        $keys = $result->getKeys();
        sort($keys);

        return $keys;
    }

    private function createEsAwareCriteria(): Criteria
    {
        $criteria = new Criteria();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        return $criteria;
    }
}
