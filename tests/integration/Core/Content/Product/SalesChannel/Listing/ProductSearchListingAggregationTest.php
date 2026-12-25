<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SalesChannel\Listing;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchBuilder;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchTermInterpreterInterface;
use Shopware\Core\Content\Product\SearchKeyword\ScoredMatchesMarker;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchPattern;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchTerm;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelEntityIdSearchResultLoadedEvent;
use Shopware\Core\System\SalesChannel\Event\SalesChannelProcessCriteriaEvent;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('inventory')]
class ProductSearchListingAggregationTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        $products = [];
        foreach (['ranked', 'mixed', 'zero-ranked', 'negative-ranked', 'collation-matched', 'fractional-ranked', 'unmatched'] as $key) {
            $products[] = (new ProductBuilder($this->ids, $key))
                ->price(10)
                ->visibility()
                ->manufacturer($key . '-manufacturer')
                ->property($key . '-color', 'color')
                ->build();
        }
        $products[] = (new ProductBuilder($this->ids, 'lowest-ranked'))
            ->price(10)
            ->visibility()
            ->manufacturer('lowest-ranked-manufacturer')
            ->property('small', 'size')
            ->property('medium', 'size')
            ->property('large', 'size')
            ->build();
        static::getContainer()->get('product.repository')->create($products, Context::createDefaultContext());

        $this->insertKeyword('ranked', 'zorbex', 500);
        $this->insertKeyword('mixed', 'zorbex', 0);
        $this->insertKeyword('mixed', 'zorbexes', 300);
        $this->insertKeyword('zero-ranked', 'zorbex', 0);
        $this->insertKeyword('negative-ranked', 'zorbex', -100);
        $this->insertKeyword('unmatched', 'other', 500);
    }

    public function testKeywordSearchAggregatesWithoutScoreQueriesAndKeepsResultsAndFacets(): void
    {
        $optimized = $this->search(trunkKeywordFilter: false);
        $unoptimized = $this->search(trunkKeywordFilter: true);

        static::assertTrue($this->hasMarkedKeywordFilter($optimized));
        static::assertFalse($this->hasMarkedKeywordFilter($unoptimized));

        static::assertSame(array_values($this->ids->getList(['ranked', 'mixed'])), array_values($optimized->getEntities()->getIds()));
        static::assertSame(array_values($unoptimized->getEntities()->getIds()), array_values($optimized->getEntities()->getIds()));
        static::assertSame($unoptimized->getTotal(), $optimized->getTotal());
        static::assertEquals($this->scores($unoptimized), $this->scores($optimized));

        static::assertEqualsCanonicalizing(
            array_values($this->ids->getList(['ranked-manufacturer', 'mixed-manufacturer'])),
            $this->bucketKeys($optimized, 'manufacturer'),
        );
        static::assertSame($this->bucketKeys($unoptimized, 'manufacturer'), $this->bucketKeys($optimized, 'manufacturer'));

        static::assertEqualsCanonicalizing(
            array_values($this->ids->getList(['ranked-color', 'mixed-color'])),
            $this->bucketKeys($optimized, 'properties'),
        );
        static::assertSame($this->bucketKeys($unoptimized, 'properties'), $this->bucketKeys($optimized, 'properties'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function collationMatchProvider(): iterable
    {
        yield 'ß keyword, ss search' => ['zorbeß', 'zorbess'];
        yield 'ss keyword, ß search' => ['zorbess', 'zorbeß'];
        yield 'umlaut keyword, plain search' => ['zörbäüx', 'zorbaux'];
        yield 'plain keyword, umlaut search' => ['zorbaux', 'zörbäüx'];
        yield 'umlaut keyword, umlaut search' => ['zörbäüx', 'zörbäüx'];
        yield 'lowercase umlaut keyword, uppercase umlaut search' => ['zörbäüx', 'ZÖRBÄÜX'];
    }

    #[DataProvider('collationMatchProvider')]
    public function testKeywordSearchFindsKeywordsThatEqualTheSearchTermByCollation(string $keyword, string $searchTerm): void
    {
        $this->insertKeyword('collation-matched', $keyword, 500);

        $optimized = $this->search(trunkKeywordFilter: false, searchTerm: $searchTerm);
        $unoptimized = $this->search(trunkKeywordFilter: true, searchTerm: $searchTerm);

        static::assertTrue($this->hasMarkedKeywordFilter($optimized));

        static::assertEqualsCanonicalizing(
            array_values($this->ids->getList(['ranked', 'mixed', 'collation-matched'])),
            array_values($optimized->getEntities()->getIds()),
        );
        static::assertSame(array_values($unoptimized->getEntities()->getIds()), array_values($optimized->getEntities()->getIds()));
        static::assertEquals($this->scores($unoptimized), $this->scores($optimized));

        static::assertEqualsCanonicalizing(
            array_values($this->ids->getList(['ranked-manufacturer', 'mixed-manufacturer', 'collation-matched-manufacturer'])),
            $this->bucketKeys($optimized, 'manufacturer'),
        );
        static::assertSame($this->bucketKeys($unoptimized, 'manufacturer'), $this->bucketKeys($optimized, 'manufacturer'));
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function fractionalRankingProvider(): iterable
    {
        yield 'score below the cutoff' => [0.01];
        yield 'score above the cutoff' => [0.5];
    }

    #[DataProvider('fractionalRankingProvider')]
    public function testKeywordSearchIgnoresKeywordsRankedBelowOne(float $ranking): void
    {
        $this->insertKeyword('fractional-ranked', 'zorbex', $ranking);

        $result = $this->search(trunkKeywordFilter: false);

        static::assertTrue($this->hasMarkedKeywordFilter($result));
        static::assertSame(array_values($this->ids->getList(['ranked', 'mixed'])), array_values($result->getEntities()->getIds()));
        static::assertEqualsCanonicalizing(
            array_values($this->ids->getList(['ranked-manufacturer', 'mixed-manufacturer'])),
            $this->bucketKeys($result, 'manufacturer'),
        );
        static::assertEqualsCanonicalizing(
            array_values($this->ids->getList(['ranked-color', 'mixed-color'])),
            $this->bucketKeys($result, 'properties'),
        );
    }

    public function testKeywordSearchCombinedWithATermKeepsTheFacetsOfTheResult(): void
    {
        $optimized = $this->search(trunkKeywordFilter: false, term: 'zzzznotincatalog');
        $scored = $this->search(trunkKeywordFilter: false, term: 'zzzznotincatalog', unmarked: true);

        static::assertTrue($this->hasMarkedKeywordFilter($optimized));
        static::assertSame(array_values($this->ids->getList(['ranked', 'mixed'])), array_values($optimized->getEntities()->getIds()));
        $this->assertSameResultsAndFacets($scored, $optimized);
    }

    public function testKeywordSearchWithAScoreFieldQueryKeepsTheFacetsOfTheResult(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE product SET stock = -5000 WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($this->ids->get('ranked'))],
        );
        $stockQuery = new ScoreQuery(new EqualsFilter('product.active', true), 1.0, 'product.stock');

        $optimized = $this->search(trunkKeywordFilter: false, extraQueries: [$stockQuery]);
        $unoptimized = $this->search(trunkKeywordFilter: true, extraQueries: [clone $stockQuery]);

        static::assertTrue($this->hasMarkedKeywordFilter($optimized));
        static::assertSame(array_values($this->ids->getList(['mixed', 'zero-ranked'])), array_values($optimized->getEntities()->getIds()));
        $this->assertSameResultsAndFacets($unoptimized, $optimized);
    }

    public function testKeywordSearchWithABoostFindsZeroRankedKeywordsOfBoostedProducts(): void
    {
        $boost = new ScoreQuery(new EqualsFilter('product.manufacturerId', $this->ids->get('zero-ranked-manufacturer')), 100);

        $optimized = $this->search(trunkKeywordFilter: false, extraQueries: [$boost]);
        $unoptimized = $this->search(trunkKeywordFilter: true, extraQueries: [clone $boost]);

        static::assertTrue($this->hasMarkedKeywordFilter($optimized));
        static::assertSame(array_values($this->ids->getList(['ranked', 'mixed', 'zero-ranked'])), array_values($optimized->getEntities()->getIds()));
        static::assertEquals($this->scores($unoptimized), $this->scores($optimized));
        $this->assertSameResultsAndFacets($unoptimized, $optimized);
    }

    public function testKeywordSearchFindsAProductWhoseScoreRoundsBelowTheCutoff(): void
    {
        $this->insertKeyword('lowest-ranked', 'torbex', 1);

        $result = $this->search(
            trunkKeywordFilter: false,
            extraTerms: [new SearchTerm('torbex', 0.7)],
            extraFilters: [new EqualsAnyFilter('product.properties.id', array_values($this->ids->getList(['small', 'medium', 'large'])))],
        );

        static::assertTrue($this->hasMarkedKeywordFilter($result));
        static::assertSame([$this->ids->get('lowest-ranked')], array_values($result->getEntities()->getIds()));
        static::assertLessThan(0.7, $this->scores($result)[$this->ids->get('lowest-ranked')]);
        static::assertSame([$this->ids->get('lowest-ranked-manufacturer')], $this->bucketKeys($result, 'manufacturer'));
    }

    public function testKeywordSearchEvaluatesTheScoreOnlyForTheIds(): void
    {
        $counter = new class {
            public ?Criteria $aggregationCriteria = null;

            public int $evaluations = 0;
        };

        $hooks = EventHookDispatcher::fromContainer(static::getContainer());
        $hooks->on('sales_channel.product.process.criteria', static function (SalesChannelProcessCriteriaEvent $event) use ($counter): void {
            if ($event->getCriteria()->getAggregations() !== []) {
                $counter->aggregationCriteria = $event->getCriteria();
            }
        });
        $hooks->on('sales_channel.product.id.search.result.loaded', static function (SalesChannelEntityIdSearchResultLoadedEvent $event) use ($counter): void {
            if ($event->getResult()->getCriteria()->getQueries() !== []) {
                ++$counter->evaluations;
            }
        });
        $hooks->on('product.aggregation.result.loaded', static function () use ($counter): void {
            if ($counter->aggregationCriteria?->getQueries()) {
                $counter->evaluations += \count($counter->aggregationCriteria->getAggregations());
            }
        });

        $this->search(trunkKeywordFilter: false);
        static::assertSame(1, $counter->evaluations);

        $counter->aggregationCriteria = null;
        $counter->evaluations = 0;
        $this->search(trunkKeywordFilter: true);
        static::assertSame(3, $counter->evaluations);
    }

    /**
     * @param list<ScoreQuery> $extraQueries
     * @param list<SearchTerm> $extraTerms
     * @param list<Filter> $extraFilters
     *
     * @return EntitySearchResult<ProductCollection>
     */
    private function search(bool $trunkKeywordFilter, string $searchTerm = 'zorbex', ?string $term = null, array $extraQueries = [], bool $unmarked = false, array $extraTerms = [], array $extraFilters = []): EntitySearchResult
    {
        $pattern = new SearchPattern(new SearchTerm($searchTerm));
        $pattern->addTerm(new SearchTerm('zorbex', 1.2));
        $pattern->addTerm(new SearchTerm('zorbexes', 0.8));
        foreach ($extraTerms as $extraTerm) {
            $pattern->addTerm($extraTerm);
        }

        $interpreter = static::createStub(ProductSearchTermInterpreterInterface::class);
        $interpreter->method('interpret')->willReturn($pattern);

        $context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        $criteria = new Criteria();
        $criteria->addAggregation(new TermsAggregation('manufacturer', 'product.manufacturerId'));
        $criteria->addAggregation(new TermsAggregation('properties', 'product.properties.id'));

        (new ProductSearchBuilder($interpreter, new NullLogger(), 100))
            ->build(new Request(['search' => $searchTerm]), $criteria, $context);

        $criteria->setTerm($term);
        if ($extraQueries !== []) {
            $criteria->addQuery(...$extraQueries);
        }

        if ($unmarked) {
            foreach ($criteria->getFilters() as $filter) {
                $filter->removeExtension(ScoredMatchesMarker::EXTENSION_NAME);
            }
        }

        if ($trunkKeywordFilter) {
            $criteria->resetFilters();
            $criteria->addFilter(new AndFilter([
                new EqualsAnyFilter('product.searchKeywords.keyword', array_values($pattern->getAllTerms())),
                new EqualsFilter('product.searchKeywords.languageId', $context->getLanguageId()),
            ]));
        }

        $criteria->addFilter(...$extraFilters);

        return static::getContainer()->get(ProductListingLoader::class)->load($criteria, $context);
    }

    /**
     * @param EntitySearchResult<ProductCollection> $expected
     * @param EntitySearchResult<ProductCollection> $actual
     */
    private function assertSameResultsAndFacets(EntitySearchResult $expected, EntitySearchResult $actual): void
    {
        static::assertSame(array_values($expected->getEntities()->getIds()), array_values($actual->getEntities()->getIds()));
        static::assertSame($expected->getTotal(), $actual->getTotal());
        static::assertSame($this->bucketKeys($expected, 'manufacturer'), $this->bucketKeys($actual, 'manufacturer'));
        static::assertSame($this->bucketKeys($expected, 'properties'), $this->bucketKeys($actual, 'properties'));
    }

    private function insertKeyword(string $productKey, string $keyword, float $ranking): void
    {
        static::getContainer()->get(Connection::class)->insert('product_search_keyword', [
            'id' => Uuid::randomBytes(),
            'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'product_id' => Uuid::fromHexToBytes($this->ids->get($productKey)),
            'product_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'language_id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
            'keyword' => $keyword,
            'ranking' => $ranking,
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    /**
     * @param EntitySearchResult<ProductCollection> $result
     *
     * @return array<string, mixed>
     */
    private function scores(EntitySearchResult $result): array
    {
        $scores = [];
        foreach ($result->getEntities() as $product) {
            $search = $product->getExtension('search');
            static::assertInstanceOf(ArrayEntity::class, $search);

            $scores[$product->getId()] = (float) $search->get('_score');
        }

        return $scores;
    }

    /**
     * @param EntitySearchResult<ProductCollection> $result
     */
    private function hasMarkedKeywordFilter(EntitySearchResult $result): bool
    {
        foreach ($result->getCriteria()->getFilters() as $filter) {
            if ($filter->hasExtension(ScoredMatchesMarker::EXTENSION_NAME)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param EntitySearchResult<ProductCollection> $result
     *
     * @return list<string>
     */
    private function bucketKeys(EntitySearchResult $result, string $aggregation): array
    {
        $terms = $result->getAggregations()->get($aggregation);
        static::assertInstanceOf(TermsResult::class, $terms);

        $keys = $terms->getKeys();
        sort($keys);

        return $keys;
    }
}
