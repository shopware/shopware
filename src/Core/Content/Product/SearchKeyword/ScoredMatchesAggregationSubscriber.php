<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SearchKeyword;

use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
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
            'sales_channel.product.process.criteria' => ['removeScoreQueries', \PHP_INT_MIN],
        ];
    }

    public function removeScoreQueries(SalesChannelProcessCriteriaEvent $event): void
    {
        $criteria = $event->getCriteria();

        if ($criteria->hasState(ScoredMatchesMarker::AGGREGATION_STATE) && $this->filtersSelectScoredMatches($criteria)) {
            $criteria->resetQueries();
        }
    }

    private function filtersSelectScoredMatches(Criteria $criteria): bool
    {
        if ($criteria->getTerm() !== null) {
            return false;
        }

        $marker = null;
        foreach ($criteria->getFilters() as $filter) {
            $marker ??= $filter->getExtensionOfType(ScoredMatchesMarker::EXTENSION_NAME, ScoredMatchesMarker::class);
        }

        if ($marker === null) {
            return false;
        }

        $markedQueries = 0;
        foreach ($criteria->getQueries() as $query) {
            if ($query->getScore() <= 0) {
                return false;
            }

            if ($query->hasExtension(ScoredMatchesMarker::EXTENSION_NAME)) {
                ++$markedQueries;

                continue;
            }

            if ($query->getScoreField() !== null) {
                return false;
            }
        }

        return $markedQueries === $marker->queryCount;
    }
}
