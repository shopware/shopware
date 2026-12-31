<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\SearchKeyword\AvailableKeywordLoader;
use Shopware\Core\Content\Product\SearchKeyword\KeywordLoader;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchTermInterpreter;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\SearchConfigLoader;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\Filter\TokenFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchPattern;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\Tokenizer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductSearchTermInterpreter::class)]
class ProductSearchTermInterpreterTest extends TestCase
{
    public function testReturnsEmptyPatternIfEmptyTerm(): void
    {
        $term = '';

        $interpreter = new ProductSearchTermInterpreter(
            static::createStub(Connection::class),
            new Tokenizer(new HtmlSanitizer(cacheEnabled: false), 3),
            static::createStub(LoggerInterface::class),
            new TokenFilter(static::createStub(SearchConfigLoader::class)),
            static::createStub(KeywordLoader::class),
            static::createStub(SearchConfigLoader::class),
            static::createStub(AvailableKeywordLoader::class),
        );

        $pattern = $interpreter->interpret($term, Context::createDefaultContext());

        static::assertCount(0, $pattern->getTerms());
    }

    public function testReturnsEmptyPatternIfTokensToShort(): void
    {
        $term = 'a b c d';

        $interpreter = new ProductSearchTermInterpreter(
            static::createStub(Connection::class),
            static::createStub(Tokenizer::class),
            static::createStub(LoggerInterface::class),
            new TokenFilter(static::createStub(SearchConfigLoader::class)),
            static::createStub(KeywordLoader::class),
            static::createStub(SearchConfigLoader::class),
            static::createStub(AvailableKeywordLoader::class),
        );

        $pattern = $interpreter->interpret($term, Context::createDefaultContext());

        static::assertCount(0, $pattern->getTerms());
    }

    public function testTokenEncodingsStayIntact(): void
    {
        $term = 'foo-äöüß-مرحب-bar';
        $keywordLoader = static::createMock(KeywordLoader::class);

        $keywordLoader->expects($this->once())->method('fetch')
            ->with(static::callback(static function ($tokenSlops) use ($term): bool {
                $tokens = [
                    ...$tokenSlops[$term]['reversed'],
                    ...$tokenSlops[$term]['normal'],
                ];
                $encodings = [];

                foreach ($tokens as $token) {
                    $encodings[] = mb_detect_encoding($token, null, true);
                }

                static::assertNotContains(false, $encodings, 'At least one of the tokens is not properly encoded');

                return true;
            }));

        $configLoader = static::createStub(SearchConfigLoader::class);
        $configLoader->method('load')->willReturn([['min_search_length' => 3, 'excluded_terms' => []]]);

        $interpreter = new ProductSearchTermInterpreter(
            static::createStub(Connection::class),
            new Tokenizer(new HtmlSanitizer(cacheEnabled: false), 3),
            static::createStub(LoggerInterface::class),
            new TokenFilter($configLoader),
            $keywordLoader,
            $configLoader,
            static::createStub(AvailableKeywordLoader::class),
        );

        $interpreter->interpret($term, Context::createDefaultContext());
    }

    public function testExactScoringMatches(): void
    {
        $term = 'Aerodynamic Aluminum Chambermaid Placemats';
        $keywordLoader = static::createMock(KeywordLoader::class);
        $keywordLoader->expects($this->once())->method('fetch')
            ->willReturnCallback(static function ($tokenSlops): array {
                return [
                    ['aerodynamic', '1', '0', '0', '0'],
                    ['alumimagic', '0', '1', '0', '0'],
                    ['aluminum', '0', '1', '0', '0'],
                    ['chambermaid', '0', '0', '1', '0'],
                    ['placemats', '0', '0', '0', '1'],
                ];
            });

        $configLoader = static::createStub(SearchConfigLoader::class);
        $configLoader->method('load')->willReturn([['min_search_length' => 3, 'excluded_terms' => []]]);
        $interpreter = new ProductSearchTermInterpreter(
            static::createStub(Connection::class),
            new Tokenizer(new HtmlSanitizer(cacheEnabled: false), 3),
            static::createStub(LoggerInterface::class),
            new TokenFilter($configLoader),
            $keywordLoader,
            $configLoader,
            static::createStub(AvailableKeywordLoader::class),
        );

        $actualScoring = $interpreter->interpret($term, Context::createDefaultContext());

        static::assertSame($term, $actualScoring->getOriginal()->getTerm());
        static::assertSame(1.0, $actualScoring->getOriginal()->getScore());

        $expectedScoring = [
            'aerodynamic' => 1.1,
            'aluminum' => 1.1,
            'chambermaid' => 1.1,
            'placemats' => 1.1,
            'alumimagic' => 0.1,
        ];

        $actualScoringFlat = [];
        foreach ($actualScoring->getTerms() as $searchTerm) {
            $actualScoringFlat[$searchTerm->getTerm()] = $searchTerm->getScore();
        }

        static::assertSame($expectedScoring, $actualScoringFlat);
    }

    public function testUsesConfiguredRelevantKeywordCount(): void
    {
        $term = 'search';
        $keywordLoader = static::createMock(KeywordLoader::class);
        $keywordLoader->expects($this->once())->method('fetch')
            ->willReturn(array_map(static fn (int $index): array => [\sprintf('keyword-%02d', $index), '1'], range(1, 12)));

        $configLoader = static::createStub(SearchConfigLoader::class);
        $configLoader->method('load')->willReturn([['min_search_length' => 3, 'excluded_terms' => []]]);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);

        $interpreter = new ProductSearchTermInterpreter(
            $connection,
            new Tokenizer(new HtmlSanitizer(cacheEnabled: false), 3),
            static::createStub(LoggerInterface::class),
            new TokenFilter($configLoader),
            $keywordLoader,
            $configLoader,
            static::createStub(AvailableKeywordLoader::class),
            10,
        );

        $pattern = $interpreter->interpret($term, Context::createDefaultContext());

        static::assertCount(10, $pattern->getTerms());
    }

    public function testReplacesKeywordsWithoutAvailableProductsByTheNextBestKeywords(): void
    {
        $availableKeywordLoader = static::createStub(AvailableKeywordLoader::class);
        $availableKeywordLoader->method('fetch')->willReturnCallback(
            static fn (array $keywords): array => array_values(array_intersect(['1000', '10003', '10004'], $keywords))
        );

        $interpreter = $this->createInterpreter(
            keywords: ['1000', '10001', '10002', '10003', '10004'],
            availableKeywordLoader: $availableKeywordLoader,
            relevantKeywordCount: 2
        );

        $pattern = $interpreter->interpret('1000', $this->createSalesChannelContext());

        static::assertSame(['1000', '10003'], $this->getTerms($pattern));
    }

    public function testChecksNoMoreKeywordsWhenTheBestOnesAreAvailable(): void
    {
        $availableKeywordLoader = static::createMock(AvailableKeywordLoader::class);
        $availableKeywordLoader->expects($this->once())
            ->method('fetch')
            ->with(['1000', '10001'], TestDefaults::SALES_CHANNEL)
            ->willReturn(['10001', '1000']);

        $interpreter = $this->createInterpreter(
            keywords: ['1000', '10001', '10002'],
            availableKeywordLoader: $availableKeywordLoader,
            relevantKeywordCount: 2
        );

        $pattern = $interpreter->interpret('1000', $this->createSalesChannelContext());

        static::assertSame(['1000', '10001'], $this->getTerms($pattern));
    }

    public function testStopsCheckingKeywordsAfterThreeBatches(): void
    {
        $batchSizes = [];
        $availableKeywordLoader = static::createStub(AvailableKeywordLoader::class);
        $availableKeywordLoader->method('fetch')->willReturnCallback(
            static function (array $keywords) use (&$batchSizes): array {
                $batchSizes[] = \count($keywords);

                return [];
            }
        );

        $interpreter = $this->createInterpreter(
            keywords: array_map(static fn (int $index): string => \sprintf('keyword-%02d', $index), range(1, 74)),
            availableKeywordLoader: $availableKeywordLoader,
            relevantKeywordCount: 1
        );

        $pattern = $interpreter->interpret('keyword', $this->createSalesChannelContext());

        static::assertSame([1, 8, 64], $batchSizes);
        static::assertSame([], $pattern->getTerms());
    }

    public function testDoesNotCheckKeywordsWhenAllOfThemAreRelevant(): void
    {
        $availableKeywordLoader = static::createMock(AvailableKeywordLoader::class);
        $availableKeywordLoader->expects($this->never())->method('fetch');

        $interpreter = $this->createInterpreter(
            keywords: ['1000', '10001'],
            availableKeywordLoader: $availableKeywordLoader,
            relevantKeywordCount: 2
        );

        $pattern = $interpreter->interpret('1000', $this->createSalesChannelContext());

        static::assertSame(['1000', '10001'], $this->getTerms($pattern));
    }

    public function testDoesNotCheckKeywordsWithoutSalesChannel(): void
    {
        $availableKeywordLoader = static::createMock(AvailableKeywordLoader::class);
        $availableKeywordLoader->expects($this->never())->method('fetch');

        $interpreter = $this->createInterpreter(
            keywords: ['1000', '10001', '10002'],
            availableKeywordLoader: $availableKeywordLoader,
            relevantKeywordCount: 2
        );

        $pattern = $interpreter->interpret('1000', Context::createDefaultContext());

        static::assertSame(['1000', '10001'], $this->getTerms($pattern));
    }

    /**
     * @param list<string> $keywords
     */
    private function createInterpreter(array $keywords, AvailableKeywordLoader $availableKeywordLoader, int $relevantKeywordCount): ProductSearchTermInterpreter
    {
        $keywordLoader = static::createStub(KeywordLoader::class);
        $keywordLoader->method('fetch')->willReturn(array_map(static fn (string $keyword): array => [$keyword, '1'], $keywords));

        $configLoader = static::createStub(SearchConfigLoader::class);
        $configLoader->method('load')->willReturn([['min_search_length' => 3, 'excluded_terms' => []]]);

        return new ProductSearchTermInterpreter(
            static::createStub(Connection::class),
            new Tokenizer(new HtmlSanitizer(cacheEnabled: false), 3),
            static::createStub(LoggerInterface::class),
            new TokenFilter($configLoader),
            $keywordLoader,
            $configLoader,
            $availableKeywordLoader,
            $relevantKeywordCount,
        );
    }

    private function createSalesChannelContext(): Context
    {
        return Context::createDefaultContext(new SalesChannelApiSource(TestDefaults::SALES_CHANNEL));
    }

    /**
     * @return list<string>
     */
    private function getTerms(SearchPattern $pattern): array
    {
        $terms = [];
        foreach ($pattern->getTerms() as $term) {
            $terms[] = $term->getTerm();
        }

        return $terms;
    }
}
