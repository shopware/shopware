<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework;

use OpenSearch\Client;
use OpenSearchDSL\Query\Compound\BoolQuery;
use OpenSearchDSL\Query\FullText\MatchQuery;
use OpenSearchDSL\Query\TermLevel\TermQuery;
use OpenSearchDSL\Search;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductProperty\ProductPropertyDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\SearchRanking;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Shopware\Elasticsearch\Framework\AbstractElasticsearchDefinition;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchTokenizer;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\ElasticsearchRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchHelper::class)]
class ElasticsearchHelperTest extends TestCase
{
    public function testOnlyUnrestrictedProductBucketsUseFlatIds(): void
    {
        $buckets = $this->buildBuckets(['propertyIds', 'optionIds', 'tagIds'], [
            new TermsAggregation('properties', 'product.properties.id', 25),
            new TermsAggregation('options', 'product.options.id'),
            new TermsAggregation('tags', 'tags.id'),
        ]);

        static::assertSame('propertyIds', $buckets['properties']['terms']['field']);
        static::assertSame('25', $buckets['properties']['terms']['size']);
        static::assertSame('optionIds', $buckets['options']['terms']['field']);
        static::assertSame('tagIds', $buckets['tags']['terms']['field']);
    }

    public function testAssociationRequiresExplicitOptIn(): void
    {
        $buckets = $this->buildBuckets(['optionIds', 'name', 'unknown'], [new TermsAggregation('properties', 'product.properties.id')]);

        static::assertSame('properties', $buckets['properties']['nested']['path']);
    }

    public function testRestrictedAndComplexBucketsKeepTheirNestedScope(): void
    {
        $properties = new TermsAggregation('properties', 'product.properties.id');
        $buckets = $this->buildBuckets(['propertyIds'], [
            $properties,
            new FilterAggregation('restricted', $properties, [new EqualsFilter('product.properties.groupId', 'group')]),
            new TermsAggregation('sorted', 'product.properties.id', sorting: new FieldSorting('product.properties.id')),
            new TermsAggregation('withChild', 'product.properties.id', aggregation: new TermsAggregation('groups', 'product.properties.groupId')),
            new TermsAggregation('groupIds', 'product.properties.groupId'),
        ]);

        static::assertSame('propertyIds', $buckets['properties']['terms']['field']);
        static::assertSame('product.properties.id', $properties->getField());
        foreach (['restricted', 'sorted', 'withChild', 'groupIds'] as $name) {
            static::assertSame('properties', $buckets[$name]['nested']['path']);
        }
    }

    public function testLogAndThrowException(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical');
        $helper = new ElasticsearchHelper(
            'prod',
            true,
            true,
            'prefix',
            true,
            static::createStub(Client::class),
            static::createStub(ElasticsearchRegistry::class),
            static::createStub(CriteriaParser::class),
            $logger,
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );

        static::expectException(\RuntimeException::class);

        static::assertFalse($helper->logAndThrowException(new \RuntimeException('test')));
    }

    public function testLogAndThrowExceptionOnlyLogs(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical');
        $helper = new ElasticsearchHelper(
            'prod',
            true,
            true,
            'prefix',
            false,
            static::createStub(Client::class),
            static::createStub(ElasticsearchRegistry::class),
            static::createStub(CriteriaParser::class),
            $logger,
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );

        $helper->logAndThrowException(new \RuntimeException('test'));
    }

    public function testAllowIndexingCatchesTransportFailures(): void
    {
        $client = static::createStub(Client::class);
        $client->method('ping')->willThrowException(new \RuntimeException('cURL error 6: Could not resolve host'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical');

        $helper = new ElasticsearchHelper(
            'prod',
            true,
            true,
            'prefix',
            false,
            $client,
            static::createStub(ElasticsearchRegistry::class),
            static::createStub(CriteriaParser::class),
            $logger,
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );

        static::assertFalse($helper->allowIndexing());
    }

    public function testAllowIndexingRethrowsTransportFailuresWhenConfigured(): void
    {
        $client = static::createStub(Client::class);
        $client->method('ping')->willThrowException(new \RuntimeException('cURL error 6: Could not resolve host'));

        $helper = new ElasticsearchHelper(
            'prod',
            true,
            true,
            'prefix',
            true,
            $client,
            static::createStub(ElasticsearchRegistry::class),
            static::createStub(CriteriaParser::class),
            static::createStub(LoggerInterface::class),
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );

        static::expectException(\RuntimeException::class);
        $helper->allowIndexing();
    }

    public function testGetIndexName(): void
    {
        $helper = new ElasticsearchHelper(
            'prod',
            true,
            true,
            'prefix',
            true,
            static::createStub(Client::class),
            static::createStub(ElasticsearchRegistry::class),
            static::createStub(CriteriaParser::class),
            static::createStub(LoggerInterface::class),
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );

        static::assertSame('prefix_product', $helper->getIndexName(new ProductDefinition()));
    }

    public function testAllowSearch(): void
    {
        $registry = static::createStub(ElasticsearchRegistry::class);
        $registry->method('has')->willReturnMap([
            ['product', true],
            ['category', false],
        ]);

        $helper = new ElasticsearchHelper(
            'prod',
            true,
            true,
            'prefix',
            true,
            static::createStub(Client::class),
            $registry,
            static::createStub(CriteriaParser::class),
            static::createStub(LoggerInterface::class),
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );

        $criteria = new Criteria();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        static::assertTrue(
            $helper->allowSearch(new ProductDefinition(), Context::createDefaultContext(), $criteria)
        );

        static::assertFalse(
            $helper->allowSearch(new CategoryDefinition(), Context::createDefaultContext(), $criteria)
        );

        $helper->setEnabled(false);

        static::assertFalse(
            $helper->allowSearch(new ProductDefinition(), Context::createDefaultContext(), $criteria)
        );
    }

    public function testAddQueries(): void
    {
        $definition = static::createStub(EntityDefinition::class);
        $definition->method('getEntityName')->willReturn('test_entity');

        $context = Context::createDefaultContext();

        $criteria = new Criteria();
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('field', 'test'), 500));

        $search = $this->createMock(Search::class);
        $search->expects($this->once())->method('addQuery')->with(static::isInstanceOf(BoolQuery::class));

        $expectedParsed = new TermQuery('field', 'test');
        $parser = static::createStub(CriteriaParser::class);
        $parser->method('parseFilter')
            ->willReturnCallback(static function () use ($expectedParsed): TermQuery {
                return $expectedParsed;
            });

        $helper = new ElasticsearchHelper(
            'dev',
            true,
            true,
            'prefix',
            true,
            static::createStub(Client::class),
            static::createStub(ElasticsearchRegistry::class),
            $parser,
            static::createStub(LoggerInterface::class),
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );

        $helper->addQueries($definition, $criteria, $search, $context);

        static::assertSame(['boost' => '500'], $expectedParsed->getParameters());
    }

    public function testAddQueriesWithTerm(): void
    {
        $definition = static::createStub(EntityDefinition::class);
        $definition->method('getEntityName')->willReturn('test_entity');

        $context = Context::createDefaultContext();

        $criteria = new Criteria();
        $criteria->setTerm('test');
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('fieldB', 'bar'), 500));

        $search = new Search();

        $search->addQuery(new TermQuery('fieldA', 'bar'), BoolQuery::SHOULD);

        $expectedParsed = new MatchQuery('fieldB', 'bar', ['boost' => SearchRanking::HIGH_SEARCH_RANKING]);
        $parser = static::createStub(CriteriaParser::class);
        $parser->method('parseFilter')
            ->willReturnCallback(static function () use ($expectedParsed): MatchQuery {
                return $expectedParsed;
            });

        $helper = new ElasticsearchHelper(
            'dev',
            true,
            true,
            'prefix',
            true,
            static::createStub(Client::class),
            static::createStub(ElasticsearchRegistry::class),
            $parser,
            static::createStub(LoggerInterface::class),
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );

        $helper->addQueries($definition, $criteria, $search, $context);

        static::assertSame(['query' => [
            'bool' => [
                BoolQuery::SHOULD => [
                    ['term' => ['fieldA' => 'bar']],
                    ['match' => ['fieldB' => ['query' => 'bar', 'boost' => (string) SearchRanking::HIGH_SEARCH_RANKING, 'fuzziness' => '2']]],
                ],
            ],
        ]], $search->toArray());
    }

    #[DataProvider('termWordLimitCases')]
    public function testAddTermLimitsTheTermToTheConfiguredNumberOfDistinctWords(string $term, int $termMaxWords, string $expectedTerm): void
    {
        $termOfBuiltQuery = null;
        $esDefinition = static::createStub(AbstractElasticsearchDefinition::class);
        $esDefinition->method('buildTermQuery')
            ->willReturnCallback(static function (Context $context, Criteria $criteria) use (&$termOfBuiltQuery): TermQuery {
                $termOfBuiltQuery = $criteria->getTerm();

                return new TermQuery('field', 'value');
            });

        $registry = static::createStub(ElasticsearchRegistry::class);
        $registry->method('get')->willReturn($esDefinition);

        $helper = new ElasticsearchHelper(
            'dev',
            true,
            true,
            'prefix',
            true,
            static::createStub(Client::class),
            $registry,
            static::createStub(CriteriaParser::class),
            static::createStub(LoggerInterface::class),
            static::createStub(SystemConfigService::class),
            $termMaxWords,
            new ElasticsearchTokenizer(),
        );

        $criteria = new Criteria();
        $criteria->setTerm($term);

        $helper->addTerm($criteria, new Search(), Context::createDefaultContext(), new ProductDefinition());

        static::assertSame($expectedTerm, $termOfBuiltQuery);
        static::assertSame($term, $criteria->getTerm());
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function termWordLimitCases(): iterable
    {
        yield 'term with 10 distinct words is kept as it is' => [
            'Red red  Shirt shirt chair table lamp shoes watch phone glass plate',
            10,
            'Red red  Shirt shirt chair table lamp shoes watch phone glass plate',
        ];

        yield 'words after the tenth distinct word are dropped' => [
            'chair table lamp shirt shoes watch phone glass plate brush knife spoon',
            10,
            'chair table lamp shirt shoes watch phone glass plate brush',
        ];

        yield 'repeated words count once' => [
            'Chair chair table lamp shirt shoes watch phone glass plate brush knife',
            10,
            'Chair chair table lamp shirt shoes watch phone glass plate brush',
        ];

        yield 'punctuation and one-letter words do not count towards the limit' => [
            'Bosch - GSR 18V-55 & Akku - 2 x 5.0Ah - L-BOXX Koffer Set',
            10,
            'Bosch - GSR 18V-55 & Akku - 2 x 5.0Ah - L-BOXX Koffer Set',
        ];

        yield 'the limited term keeps the words as they were typed' => [
            'Bosch - GSR 18V-55 & Akku 2 x 5.0Ah  L-BOXX Koffer Set Bohrer (Schrauber) Ladegerät Tasche',
            10,
            'Bosch - GSR 18V-55 & Akku 2 x 5.0Ah  L-BOXX Koffer Set Bohrer (Schrauber)',
        ];

        yield 'a configured limit keeps only that many distinct words' => [
            'Red red shirt chair table',
            2,
            'Red red shirt',
        ];
    }

    /**
     * @param list<string> $flatFields
     * @param list<TermsAggregation|FilterAggregation> $aggregations
     *
     * @return array<string, mixed>
     */
    private function buildBuckets(array $flatFields, array $aggregations): array
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class, ProductPropertyDefinition::class, PropertyGroupOptionDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $index = static::createStub(AbstractElasticsearchDefinition::class);
        $index->method('getFlatAggregationFields')->willReturn($flatFields);
        $index->method('getEntityDefinition')->willReturn($registry->getByEntityName('product'));
        $helper = new ElasticsearchHelper(
            'test',
            true,
            true,
            'prefix',
            true,
            static::createStub(Client::class),
            new ElasticsearchRegistry([$index]),
            new CriteriaParser(new EntityDefinitionQueryHelper(), static::createStub(CustomFieldService::class), new ArrayKeyValueStorage()),
            static::createStub(LoggerInterface::class),
            static::createStub(SystemConfigService::class),
            10,
            new ElasticsearchTokenizer(),
        );
        $criteria = new Criteria();
        foreach ($aggregations as $aggregation) {
            $criteria->addAggregation($aggregation);
        }
        $search = new Search();

        $helper->addAggregations($registry->getByEntityName('product'), $criteria, $search, Context::createDefaultContext());

        return $search->toArray()['aggregations'];
    }
}
