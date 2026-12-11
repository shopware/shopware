<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\Service;

use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
#[Package('inventory')]
final class ProductExportWindowIterator
{
    public const WINDOW_SIZE = 5000;

    /**
     * @param SalesChannelRepository<SalesChannelProductCollection> $repository
     */
    public function __construct(
        private readonly SalesChannelRepository $repository,
        private readonly SalesChannelContext $context,
        private readonly Criteria $criteria,
        private int $offset,
        private readonly int $lastAutoIncrement,
        private readonly int $windowSize = self::WINDOW_SIZE,
    ) {
        $this->criteria->addSorting(new FieldSorting('autoIncrement', FieldSorting::ASCENDING));
        $this->criteria->setOffset(0);
        $this->criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);
    }

    /**
     * @return EntitySearchResult<SalesChannelProductCollection>|null
     */
    public function fetch(): ?EntitySearchResult
    {
        $cursor = $this->offset;

        while ($cursor < $this->lastAutoIncrement) {
            $windowEnd = $cursor + $this->windowSize;

            $this->criteria->setFilter('increment', new RangeFilter('autoIncrement', [
                RangeFilter::GT => $cursor,
                RangeFilter::LTE => $windowEnd,
            ]));

            $result = $this->repository->search($this->criteria, $this->context);
            $last = $result->getEntities()->last();

            if ($last === null) {
                $cursor = $windowEnd;

                continue;
            }

            $limit = $this->criteria->getLimit();
            $this->offset = $limit !== null && $result->getEntities()->count() >= $limit
                ? $last->getAutoIncrement()
                : $windowEnd;

            return $result;
        }

        return null;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }
}
