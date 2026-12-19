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

    private readonly int $batchSize;

    private bool $sparse = false;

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
        private bool $withoutUpperBound = false,
    ) {
        $this->criteria->addSorting(new FieldSorting('autoIncrement', FieldSorting::ASCENDING));
        $this->criteria->setOffset(0);
        $this->criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);
        $this->batchSize = (int) $this->criteria->getLimit();
    }

    /**
     * @return EntitySearchResult<SalesChannelProductCollection>|null
     */
    public function fetch(): ?EntitySearchResult
    {
        if ($this->offset >= $this->lastAutoIncrement) {
            return null;
        }

        if ($this->withoutUpperBound) {
            return $this->searchFrom($this->offset);
        }

        $windowEnd = $this->offset + $this->windowSize;
        $result = $this->search([
            RangeFilter::GT => $this->offset,
            RangeFilter::LTE => $windowEnd,
        ]);
        $last = $result->getEntities()->last();

        if ($last !== null && $this->isFull($result)) {
            $this->offset = $last->getAutoIncrement();

            return $result;
        }

        if ($last === null && $windowEnd >= $this->lastAutoIncrement) {
            return null;
        }

        $this->withoutUpperBound = true;

        if ($last === null) {
            return $this->searchFrom($windowEnd);
        }

        $this->offset = $windowEnd;

        return $result;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }

    public function isSparse(): bool
    {
        return $this->sparse;
    }

    /**
     * @return EntitySearchResult<SalesChannelProductCollection>|null
     */
    private function searchFrom(int $cursor): ?EntitySearchResult
    {
        $result = $this->search([RangeFilter::GT => $cursor]);
        $products = $result->getEntities();
        $first = $products->first();
        $last = $products->last();

        if ($first === null || $last === null) {
            return null;
        }

        $this->sparse = ($last->getAutoIncrement() - $first->getAutoIncrement()) * $this->batchSize > $products->count() * $this->windowSize;

        $this->offset = $this->isFull($result)
            ? $last->getAutoIncrement()
            : max($last->getAutoIncrement(), $this->lastAutoIncrement);

        return $result;
    }

    /**
     * @param array<'gt'|'lte', int> $range
     *
     * @return EntitySearchResult<SalesChannelProductCollection>
     */
    private function search(array $range): EntitySearchResult
    {
        $this->criteria->setFilter('increment', new RangeFilter('autoIncrement', $range));

        return $this->repository->search($this->criteria, $this->context);
    }

    /**
     * @param EntitySearchResult<SalesChannelProductCollection> $result
     */
    private function isFull(EntitySearchResult $result): bool
    {
        $limit = $this->criteria->getLimit();

        return $limit !== null && $result->getEntities()->count() >= $limit;
    }
}
