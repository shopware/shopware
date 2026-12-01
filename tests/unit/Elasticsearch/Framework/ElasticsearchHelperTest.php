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
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\SearchRanking;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Elasticsearch\Framework\AbstractElasticsearchDefinition;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchTokenizer;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\ElasticsearchRegistry;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchHelper::class)]
class ElasticsearchHelperTest extends TestCase
{
    #[DataProvider('searchFallbackCases')]
    public function testSearchExceptionPolicy(bool $keywords, bool $storefront, EntityDefinition $definition, ?string $term, bool $throws): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical')->with('Search failed');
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
            $keywords,
        );
        $context = Context::createDefaultContext($storefront ? new SalesChannelApiSource('sales-channel') : null);
        $error = new \RuntimeException('Search failed');
        if ($throws) {
            static::expectExceptionObject($error);
        }

        $helper->handleSearchException($error, $definition, $context, (new Criteria())->setTerm($term));
    }

    /**
     * @return iterable<string, array{bool, bool, EntityDefinition, string|null, bool}>
     */
    public static function searchFallbackCases(): iterable
    {
        yield 'storefront product term without keywords' => [false, true, new ProductDefinition(), '0', true];
        yield 'keyword indexing enabled' => [true, true, new ProductDefinition(), 'shoe', false];
        yield 'product listing without a term' => [false, true, new ProductDefinition(), null, false];
        yield 'another entity' => [false, true, new CategoryDefinition(), 'shoe', false];
        yield 'system context' => [false, false, new ProductDefinition(), 'shoe', false];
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
            ->willReturnCallback(static function () use ($expectedParsed) {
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
            ->willReturnCallback(static function () use ($expectedParsed) {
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
}
