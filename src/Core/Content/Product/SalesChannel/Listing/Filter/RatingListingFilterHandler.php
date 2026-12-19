<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SalesChannel\Listing\Filter;

use Shopware\Core\Content\Product\SalesChannel\Listing\Filter;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MaxResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

#[Package('inventory')]
class RatingListingFilterHandler extends AbstractListingFilterHandler
{
    final public const FILTER_ENABLED_REQUEST_PARAM = 'rating-filter';

    public function getDecorated(): AbstractListingFilterHandler
    {
        throw new DecorationPatternException(self::class);
    }

    public function create(Request $request, SalesChannelContext $context): ?Filter
    {
        if (!$request->request->get(self::FILTER_ENABLED_REQUEST_PARAM, true)) {
            return null;
        }

        $filtered = RequestParamHelper::get($request, 'rating');

        return new Filter(
            'rating',
            $filtered !== null,
            [new MaxAggregation('rating', 'product.ratingAverage')],
            new RangeFilter('product.ratingAverage', [
                RangeFilter::GTE => (int) $filtered,
            ]),
            $filtered
        );
    }

    public function process(Request $request, ProductListingResult $result, SalesChannelContext $context): void
    {
        $rating = $result->getAggregations()->get('rating');

        // Legacy reviews can have negative scores. If the maximum is negative, no rating qualifies.
        if ($rating instanceof MaxResult
            && $rating->getMax() < 0
            && $request->request->get(self::FILTER_ENABLED_REQUEST_PARAM, true)
            && $result->getCriteria()->getAggregation('rating')?->getField() === 'product.ratingAverage'
        ) {
            $result->getAggregations()->add(new MaxResult('rating', null));
        }
    }
}
