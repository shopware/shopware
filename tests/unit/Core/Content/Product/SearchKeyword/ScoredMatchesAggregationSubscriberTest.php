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
            ['sales_channel.product.process.criteria' => ['removeScoreQueries', \PHP_INT_MIN]],
            ScoredMatchesAggregationSubscriber::getSubscribedEvents(),
        );
    }

    public function testRemovesTheScoreQueriesOfAnAggregationWhoseFilterSelectsTheScoredMatches(): void
    {
        $criteria = self::createKeywordSearchCriteria();
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.manufacturer.name', 'saphir'), 100));

        $this->process($criteria);

        static::assertSame([], $criteria->getQueries());
    }

    public function testChecksTheScoreQueriesThatEarlierListenersAdd(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ScoredMatchesAggregationSubscriber());
        $dispatcher->addListener('sales_channel.product.process.criteria', static function (SalesChannelProcessCriteriaEvent $event): void {
            $event->getCriteria()->addQuery(new ScoreQuery(new EqualsFilter('product.manufacturer.name', 'saphir'), 100));
        });
        $boosted = self::createKeywordSearchCriteria();

        $dispatcher->dispatch(new SalesChannelProcessCriteriaEvent($boosted, Generator::generateSalesChannelContext()), 'sales_channel.product.process.criteria');

        static::assertSame([], $boosted->getQueries());

        $dispatcher->addListener('sales_channel.product.process.criteria', static function (SalesChannelProcessCriteriaEvent $event): void {
            $event->getCriteria()->addQuery(new ScoreQuery(new EqualsFilter('product.active', true), 1, 'product.stock'));
        });
        $weighted = self::createKeywordSearchCriteria();

        $dispatcher->dispatch(new SalesChannelProcessCriteriaEvent($weighted, Generator::generateSalesChannelContext()), 'sales_channel.product.process.criteria');

        static::assertCount(4, $weighted->getQueries());
    }

    #[DataProvider('scoreQueriesKeptProvider')]
    public function testKeepsTheScoreQueries(Criteria $criteria): void
    {
        $queries = $criteria->getQueries();

        $this->process($criteria);

        static::assertNotSame([], $criteria->getQueries());
        static::assertEquals($queries, $criteria->getQueries());
    }

    public static function scoreQueriesKeptProvider(): \Generator
    {
        $criteria = self::createKeywordSearchCriteria();
        $criteria->removeState(ScoredMatchesMarker::AGGREGATION_STATE);

        yield 'the criteria does not belong to the listing aggregation' => [$criteria];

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

        $criteria = self::createKeywordSearchCriteria();
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.manufacturer.name', 'saphir'), -10));

        yield 'a non-positive score query can still drop a filtered product' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.active', true), 1, 'product.stock'));

        yield 'a score field can make another score query negative' => [$criteria];

        $criteria = self::createKeywordSearchCriteria();
        $criteria->setTerm('ruby');

        yield 'the aggregator adds the score queries of the term' => [$criteria];
    }

    private function process(Criteria $criteria): void
    {
        (new ScoredMatchesAggregationSubscriber())->removeScoreQueries(
            new SalesChannelProcessCriteriaEvent($criteria, Generator::generateSalesChannelContext())
        );
    }

    private static function createKeywordSearchCriteria(): Criteria
    {
        $marker = new ScoredMatchesMarker(2);

        $keywordFilter = new AndFilter([
            new EqualsAnyFilter('product.searchKeywords.keyword', ['saphir', 'saphir ring']),
            new RangeFilter('product.searchKeywords.ranking', [RangeFilter::GTE => 1]),
        ]);
        $keywordFilter->addExtension(ScoredMatchesMarker::EXTENSION_NAME, $marker);

        $criteria = new Criteria();
        $criteria->addState(ScoredMatchesMarker::AGGREGATION_STATE);
        $criteria->addFilter($keywordFilter);
        foreach (['saphir', 'saphir ring'] as $keyword) {
            $query = new ScoreQuery(new EqualsFilter('product.searchKeywords.keyword', $keyword), 0.4, 'product.searchKeywords.ranking');
            $query->addExtension(ScoredMatchesMarker::EXTENSION_NAME, $marker);
            $criteria->addQuery($query);
        }

        return $criteria;
    }
}
