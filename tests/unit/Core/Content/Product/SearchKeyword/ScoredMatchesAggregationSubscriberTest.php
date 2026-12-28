<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SearchKeyword;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SearchKeyword\ScoredMatchesAggregationSubscriber;
use Shopware\Core\Content\Product\SearchKeyword\ScoredMatchesMarker;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Event\SalesChannelProcessCriteriaEvent;
use Shopware\Core\Test\Generator;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ScoredMatchesAggregationSubscriber::class)]
class ScoredMatchesAggregationSubscriberTest extends TestCase
{
    public function testRunsAfterEveryOtherProductCriteriaListener(): void
    {
        static::assertSame(
            ['sales_channel.product.process.criteria' => ['restrictToScoredMatches', \PHP_INT_MIN]],
            ScoredMatchesAggregationSubscriber::getSubscribedEvents(),
        );
    }

    public function testRequiresARankingInsteadOfTheScoreInAnAggregation(): void
    {
        $criteria = self::createKeywordSearchCriteria();

        $this->process($criteria);

        static::assertSame([], $criteria->getQueries());
        static::assertEquals([self::createRankedKeywordFilter()], $criteria->getFilters());
    }

    public function testRequiresARankingAndKeepsTheScoreInASearch(): void
    {
        $criteria = self::createKeywordSearchCriteria();
        $criteria->removeState(ScoredMatchesMarker::AGGREGATION_STATE);
        $queries = $criteria->getQueries();

        $this->process($criteria);

        static::assertCount(2, $criteria->getQueries());
        static::assertSame($queries, $criteria->getQueries());
        static::assertEquals([self::createRankedKeywordFilter()], $criteria->getFilters());
    }

    public function testRestrictsTheKeywordFilterOnlyOnce(): void
    {
        $criteria = self::createKeywordSearchCriteria();
        $criteria->removeState(ScoredMatchesMarker::AGGREGATION_STATE);

        $this->process($criteria);
        $this->process($criteria);

        static::assertEquals([self::createRankedKeywordFilter()], $criteria->getFilters());
    }

    public function testChecksTheScoreQueriesThatEarlierListenersAdd(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ScoredMatchesAggregationSubscriber());
        $dispatcher->addListener('sales_channel.product.process.criteria', static function (SalesChannelProcessCriteriaEvent $event): void {
            $event->getCriteria()->addQuery(new ScoreQuery(new EqualsFilter('product.manufacturer.name', 'saphir'), 100));
        });
        $criteria = self::createKeywordSearchCriteria();
        $filters = array_map(static fn (Filter $filter): Filter => clone $filter, $criteria->getFilters());

        $dispatcher->dispatch(new SalesChannelProcessCriteriaEvent($criteria, Generator::generateSalesChannelContext()), 'sales_channel.product.process.criteria');

        static::assertCount(3, $criteria->getQueries());
        static::assertEquals($filters, $criteria->getFilters());
    }

    #[DataProvider('unchangedCriteriaProvider')]
    public function testKeepsTheCriteriaUnchanged(Criteria $criteria): void
    {
        $expected = clone $criteria;

        $this->process($criteria);

        static::assertNotSame([], $criteria->getQueries());
        static::assertEquals($expected, $criteria);
    }

    public static function unchangedCriteriaProvider(): \Generator
    {
        $criteria = new Criteria();
        $criteria->addState(ScoredMatchesMarker::AGGREGATION_STATE);
        $criteria->addFilter(new EqualsAnyFilter('product.searchKeywords.keyword', ['saphir']));
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.searchKeywords.keyword', 'saphir'), 0.4, 'product.searchKeywords.ranking'));

        yield 'the search builder did not mark the keyword filter' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $criteria->resetFilters();
        $criteria->addFilter(new EqualsAnyFilter('product.searchKeywords.keyword', ['saphir', 'ruby']));

        yield 'an extension replaced the marked keyword filter' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $queries = $criteria->getQueries();
        $criteria->resetQueries();
        $criteria->addQuery($queries[0]);

        yield 'an extension removed one of the marked score queries' => [$criteria];

        $criteria = self::createKeywordSearchCriteria(score: 0.0);

        yield 'a score query of the search builder cannot reach the cutoff' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.manufacturer.name', 'saphir'), 100));

        yield 'a boost can keep a product whose keywords all have a ranking of 0' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.active', true), 1, 'product.stock'));

        yield 'a score field can make another score query negative' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $criteria->setTerm('ruby');

        yield 'the aggregator adds the score queries of the term' => [$criteria];
    }

    private function process(Criteria $criteria): void
    {
        (new ScoredMatchesAggregationSubscriber())->restrictToScoredMatches(
            new SalesChannelProcessCriteriaEvent($criteria, Generator::generateSalesChannelContext())
        );
    }

    private static function createRankedKeywordFilter(): AndFilter
    {
        return new AndFilter([
            new EqualsAnyFilter('product.searchKeywords.keyword', ['saphir', 'saphir ring']),
            new RangeFilter('product.searchKeywords.ranking', [RangeFilter::GTE => 1]),
        ]);
    }

    private static function createKeywordSearchCriteria(float $score = 0.4): Criteria
    {
        $marker = new ScoredMatchesMarker(2);

        $keywordFilter = new AndFilter([new EqualsAnyFilter('product.searchKeywords.keyword', ['saphir', 'saphir ring'])]);
        $keywordFilter->addExtension(ScoredMatchesMarker::EXTENSION_NAME, $marker);

        $criteria = new Criteria();
        $criteria->addState(ScoredMatchesMarker::AGGREGATION_STATE);
        $criteria->addFilter($keywordFilter);
        foreach (['saphir', 'saphir ring'] as $keyword) {
            $query = new ScoreQuery(new EqualsFilter('product.searchKeywords.keyword', $keyword), $score, 'product.searchKeywords.ranking');
            $query->addExtension(ScoredMatchesMarker::EXTENSION_NAME, $marker);
            $criteria->addQuery($query);
        }

        return $criteria;
    }
}
