<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SearchKeyword;

use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Event\SalesChannelProcessCriteriaEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('inventory')]
final class ScoredMatchesAggregationSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            'sales_channel.product.process.criteria' => ['restrictToScoredMatches', \PHP_INT_MIN],
        ];
    }

    public function restrictToScoredMatches(SalesChannelProcessCriteriaEvent $event): void
    {
        $criteria = $event->getCriteria();

        $keywordFilter = $this->findKeywordFilter($criteria);
        if ($keywordFilter === null || !$this->scoresOnlyKeywordMatches($criteria, $keywordFilter)) {
            return;
        }

        $keywordFilter->addQuery(new RangeFilter('product.searchKeywords.ranking', [RangeFilter::GTE => 1]));
        $keywordFilter->removeExtension(ScoredMatchesMarker::EXTENSION_NAME);

        if ($criteria->hasState(ScoredMatchesMarker::AGGREGATION_STATE)) {
            $criteria->resetQueries();
        }
    }

    private function findKeywordFilter(Criteria $criteria): ?AndFilter
    {
        foreach ($criteria->getFilters() as $filter) {
            if ($filter instanceof AndFilter && $filter->hasExtensionOfType(ScoredMatchesMarker::EXTENSION_NAME, ScoredMatchesMarker::class)) {
                return $filter;
            }
        }

        return null;
    }

    private function scoresOnlyKeywordMatches(Criteria $criteria, AndFilter $keywordFilter): bool
    {
        if ($criteria->getTerm() !== null) {
            return false;
        }

        foreach ($criteria->getQueries() as $query) {
            if ($query->getScore() <= 0 || !$query->hasExtension(ScoredMatchesMarker::EXTENSION_NAME)) {
                return false;
            }
        }

        $marker = $keywordFilter->getExtensionOfType(ScoredMatchesMarker::EXTENSION_NAME, ScoredMatchesMarker::class);

        return \count($criteria->getQueries()) === $marker?->queryCount;
    }
}
