<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Product;

use OpenSearch\Client;
use OpenSearch\Namespaces\IndicesNamespace;
use OpenSearchDSL\Aggregation\Metric\CardinalityAggregation;
use OpenSearchDSL\BuilderInterface;
use OpenSearchDSL\Query\Compound\BoolQuery;
use OpenSearchDSL\Query\TermLevel\TermQuery;
use OpenSearchDSL\Query\TermLevel\TermsQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexAliasSwitchedEvent;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexCreatedEvent;
use Shopware\Elasticsearch\Product\DisplayGroupKeySwitch;
use Shopware\Elasticsearch\Product\ElasticsearchOptimizeSwitch;
use Shopware\Elasticsearch\Product\ElasticsearchProductDefinition;
use Shopware\Elasticsearch\Product\ProductCriteriaParser;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductCriteriaParser::class)]
#[CoversClass(DisplayGroupKeySwitch::class)]
class ProductCriteriaParserTest extends TestCase
{
    private EntityDefinitionQueryHelper $helper;

    private CustomFieldService&Stub $customFieldService;

    private CriteriaParser&MockObject $decoratedParser;

    private EntityDefinition $productDefinition;

    private EntityDefinition $categoryDefinition;

    private Context $context;

    protected function setUp(): void
    {
        $registry = $this->getRegistry();

        $this->helper = new EntityDefinitionQueryHelper();
        $this->customFieldService = static::createStub(CustomFieldService::class);
        $this->decoratedParser = $this->createMock(CriteriaParser::class);
        $this->productDefinition = $registry->getByEntityName(ProductDefinition::ENTITY_NAME);
        $this->categoryDefinition = $registry->getByEntityName(CategoryDefinition::ENTITY_NAME);
        $this->context = new Context(new SystemSource());
    }

    public function testRebuiltIndexIsRequiredForGroupingIn68(): void
    {
        $this->decoratedParser->expects($this->never())->method('parseFilter');
        $parser = new ProductCriteriaParser($this->helper, $this->customFieldService, new ArrayKeyValueStorage(), $this->decoratedParser);

        Feature::fake(['v6.8.0.0'], function () use ($parser): void {
            static::assertSame([], DisplayGroupKeySwitch::getSubscribedEvents());
            static::assertSame('displayGroupKey', $parser->buildAccessor($this->productDefinition, 'displayGroupKey', $this->context));
            $filter = new NotEqualsFilter('displayGroupKey', null);
            static::assertSame(['exists' => ['field' => 'displayGroupKey']], $parser->parseFilter($filter, $this->productDefinition, 'product', $this->context)->toArray());
        });
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGroupingAndExistenceFilterSwitchTogetherWhenTheNewIndexGoesLive(): void
    {
        $this->decoratedParser->expects($this->never())->method('parseFilter');
        $storage = new ArrayKeyValueStorage();
        $indices = static::createStub(IndicesNamespace::class);
        $indices->method('existsAlias')->willReturn(false);
        $client = static::createStub(Client::class);
        $client->method('indices')->willReturn($indices);
        $switch = new DisplayGroupKeySwitch($storage, $client, 'shop');
        $parser = new ProductCriteriaParser($this->helper, $this->customFieldService, $storage, $this->decoratedParser, displayGroupKeySwitch: $switch);
        $definition = static::createStub(ElasticsearchProductDefinition::class);
        $definition->method('getEntityDefinition')->willReturn($this->productDefinition);
        $filter = new NotEqualsFilter('displayGroupKey', null);

        $switch->onIndexCreated(new ElasticsearchIndexCreatedEvent('shop_product_2', $definition));
        $switch->onAliasSwitched(new ElasticsearchIndexAliasSwitchedEvent(['shop_category_2' => 'shop_category']));
        static::assertSame('displayGroup', $parser->buildAccessor($this->productDefinition, 'displayGroupKey', $this->context));
        static::assertSame(['exists' => ['field' => 'displayGroup']], $parser->parseFilter($filter, $this->productDefinition, 'product', $this->context)->toArray());

        $switch->onAliasSwitched(new ElasticsearchIndexAliasSwitchedEvent(['shop_product_2' => 'shop_product']));
        static::assertSame('displayGroupKey', $parser->buildAccessor($this->productDefinition, 'displayGroupKey', $this->context));
        static::assertSame(['exists' => ['field' => 'displayGroupKey']], $parser->parseFilter($filter, $this->productDefinition, 'product', $this->context)->toArray());
        static::assertSame('displayGroup', $parser->buildAccessor($this->productDefinition, 'displayGroup', $this->context));

        $switch->onAliasSwitched(new ElasticsearchIndexAliasSwitchedEvent(['shop_product_1' => 'shop_product']));
        static::assertFalse($switch->isActive());
    }

    public function testParseFilterWithNonProductDefinition(): void
    {
        $storage = new ArrayKeyValueStorage();
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $filter = new EqualsFilter('name', 'test');

        $this->decoratedParser
            ->expects($this->never())
            ->method('parseFilter');

        $result = $parser->parseFilter($filter, $this->categoryDefinition, 'root', $this->context);

        static::assertInstanceOf(TermQuery::class, $result);
        static::assertSame([
            'term' => [
                'name.2fbb5fe2e29a4d70aa5854ce7ce3e20b' => 'test',
            ],
        ], $result->toArray());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testParseFilterDelegatesToTheDecoratedParserWhileTheOptimizationIsOff(): void
    {
        $storage = new ArrayKeyValueStorage();
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $filter = new ProductAvailableFilter('sales-channel-id');
        $expectedBuilder = static::createStub(BuilderInterface::class);

        $this->decoratedParser
            ->expects($this->once())
            ->method('parseFilter')
            ->with($filter, $this->productDefinition, 'root', $this->context)
            ->willReturn($expectedBuilder);

        $result = $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context);

        static::assertSame($expectedBuilder, $result);
    }

    public function testParseProductAvailableFilterWithOptimizationDisabled(): void
    {
        $storage = new ArrayKeyValueStorage();
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $salesChannelId = Uuid::randomHex();
        $filter = new ProductAvailableFilter($salesChannelId, 30);
        $expectedBuilder = static::createStub(BuilderInterface::class);

        $this->decoratedParser
            ->expects($this->once())
            ->method('parseFilter')
            ->with($filter, $this->productDefinition, 'root', $this->context)
            ->willReturn($expectedBuilder);

        // Feature::fake([]) forces the flag off so the deprecated pre-v6.8 branch is exercised
        // regardless of the suite's ambient v6.8.0.0 state (the test runs under major too).
        $result = Feature::fake([], fn (): BuilderInterface => $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context));

        static::assertSame($expectedBuilder->toArray(), $result->toArray());
    }

    public function testParseProductAvailableFilterWithOptimizationEnabled(): void
    {
        $storage = new ArrayKeyValueStorage([
            ElasticsearchOptimizeSwitch::FLAG => true,
        ]);
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $salesChannelId = Uuid::randomHex();
        $visibility = 30;
        $filter = new ProductAvailableFilter($salesChannelId, $visibility);

        $this->decoratedParser->expects($this->never())->method('parseFilter');

        $result = $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context);

        static::assertInstanceOf(BoolQuery::class, $result);

        $queryArray = $result->toArray();

        static::assertArrayHasKey('bool', $queryArray);
        static::assertArrayHasKey('must', $queryArray['bool']);
        static::assertCount(2, $queryArray['bool']['must']);

        $activeQuery = $queryArray['bool']['must'][0];
        static::assertArrayHasKey('term', $activeQuery);
        static::assertArrayHasKey('active', $activeQuery['term']);
        static::assertTrue($activeQuery['term']['active']);

        $visibilityQuery = $queryArray['bool']['must'][1];
        static::assertArrayHasKey('range', $visibilityQuery);
        static::assertArrayHasKey('visibility_' . $salesChannelId, $visibilityQuery['range']);
        static::assertArrayHasKey('gte', $visibilityQuery['range']['visibility_' . $salesChannelId]);
        static::assertSame($visibility, $visibilityQuery['range']['visibility_' . $salesChannelId]['gte']);
    }

    public function testParseProductAvailableFilterWithoutActiveFilter(): void
    {
        $storage = new ArrayKeyValueStorage([
            ElasticsearchOptimizeSwitch::FLAG => true,
        ]);
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $salesChannelId = Uuid::randomHex();
        $visibility = 30;
        $filter = new ProductAvailableFilter($salesChannelId, $visibility);

        $queries = $filter->getQueries();
        array_pop($queries);
        $filter->assign(['queries' => $queries]);

        $this->decoratedParser->expects($this->never())->method('parseFilter');

        $result = $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context);

        static::assertInstanceOf(BoolQuery::class, $result);

        $queryArray = $result->toArray();

        static::assertSame([
            'range' => [
                'visibility_' . $salesChannelId => ['gte' => $visibility],
            ],
        ], $queryArray);
    }

    public function testParseCategoriesRoIdEqualsFilter(): void
    {
        $storage = new ArrayKeyValueStorage();
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $categoryId = Uuid::randomHex();
        $filter = new EqualsFilter('categoriesRo.id', $categoryId);

        $this->decoratedParser->expects($this->never())->method('parseFilter');

        $result = $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context);

        static::assertInstanceOf(TermQuery::class, $result);

        $queryArray = $result->toArray();
        static::assertArrayHasKey('term', $queryArray);
        static::assertArrayHasKey('categoryTree', $queryArray['term']);
        static::assertSame($categoryId, $queryArray['term']['categoryTree']);
    }

    public function testParseCategoriesRoIdEqualsFilterWithNullValue(): void
    {
        $storage = new ArrayKeyValueStorage([
            ElasticsearchOptimizeSwitch::FLAG => true,
        ]);

        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $filter = new EqualsFilter('categoriesRo.id', null);

        $this->decoratedParser
            ->expects($this->never())
            ->method('parseFilter');

        $result = $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context);

        static::assertInstanceOf(BoolQuery::class, $result);
        $queryArray = $result->toArray();
        static::assertArrayHasKey('bool', $queryArray);
        static::assertArrayHasKey('must_not', $queryArray['bool']);
        static::assertIsArray($queryArray['bool']['must_not']);
        static::assertSame([
            'exists' => [
                'field' => 'categoryTree',
            ],
        ], $queryArray['bool']['must_not'][0]);
    }

    public function testParseCategoriesRoIdEqualsAnyFilter(): void
    {
        $storage = new ArrayKeyValueStorage([
            ElasticsearchOptimizeSwitch::FLAG => true,
        ]);
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $firstCategoryId = Uuid::randomHex();
        $secondCategoryId = Uuid::randomHex();
        $filter = new EqualsAnyFilter('categoriesRo.id', [$firstCategoryId, $secondCategoryId]);

        $this->decoratedParser->expects($this->never())->method('parseFilter');

        $result = $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context);

        static::assertInstanceOf(TermsQuery::class, $result);
        static::assertSame([
            'terms' => [
                'categoryTree' => [$firstCategoryId, $secondCategoryId],
            ],
        ], $result->toArray());
    }

    public function testParseCategoriesRoIdEqualsAnyFilterCallsParentWhenOptimizationDisabled(): void
    {
        $storage = new ArrayKeyValueStorage();
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        $filter = new EqualsAnyFilter('categoriesRo.id', [Uuid::randomHex()]);
        $expectedBuilder = static::createStub(BuilderInterface::class);

        $this->decoratedParser
            ->expects($this->once())
            ->method('parseFilter')
            ->with($filter, $this->productDefinition, 'root', $this->context)
            ->willReturn($expectedBuilder);

        // Feature::fake([]) forces the flag off so the deprecated pre-v6.8 branch is exercised
        // regardless of the suite's ambient v6.8.0.0 state (the test runs under major too).
        $result = Feature::fake([], fn (): BuilderInterface => $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context));

        static::assertSame($expectedBuilder, $result);
    }

    public function testParseFilterCallsParentForUnhandledProductFilter(): void
    {
        $storage = new ArrayKeyValueStorage();
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            $storage,
            $this->decoratedParser
        );

        // an Equals filter on a field other than categoriesRo.id is none of the handled product
        // cases, so it falls through to the parent CriteriaParser instead of the decorated one
        $filter = new EqualsFilter('productNumber', 'test');

        $this->decoratedParser->expects($this->never())->method('parseFilter');

        $result = $parser->parseFilter($filter, $this->productDefinition, 'root', $this->context);

        static::assertInstanceOf(TermQuery::class, $result);
        static::assertContains('test', $result->toArray()['term']);
    }

    public function testParseCountAggregationUsesTheConfiguredPrecisionThreshold(): void
    {
        $parser = new ProductCriteriaParser(
            $this->helper,
            $this->customFieldService,
            new ArrayKeyValueStorage(),
            $this->decoratedParser,
            40000
        );

        $this->decoratedParser->expects($this->never())->method('parseAggregation');

        $esAgg = $parser->parseAggregation(new CountAggregation('manufacturers', 'manufacturerId'), $this->productDefinition, $this->context);

        static::assertInstanceOf(CardinalityAggregation::class, $esAgg);
        static::assertSame(['cardinality' => ['field' => 'manufacturerId', 'precision_threshold' => 40000]], $esAgg->toArray());
    }

    private function getRegistry(): DefinitionInstanceRegistry
    {
        return new StaticDefinitionInstanceRegistry(
            [
                ProductDefinition::class,
                CategoryDefinition::class,
                CategoryTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }
}
