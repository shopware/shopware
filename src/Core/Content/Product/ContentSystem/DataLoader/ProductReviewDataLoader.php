<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\ContentSystem\DataLoader;

use Shopware\Core\Content\Product\SalesChannel\Review\AbstractProductReviewLoader;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewResult;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoader;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeyKind;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeySpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ContentDataLoaderResult;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderConfigSpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderInputs;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

use function Symfony\Component\String\u;

/**
 * @internal
 *
 * @final
 *
 * @extends AbstractContentDataLoader<ProductReviewResult>
 */
#[Package('after-sales')]
class ProductReviewDataLoader extends AbstractContentDataLoader
{
    public const SOURCE = 'product_review';

    /**
     * The highest rating a review can have. Ratings start at 1.
     */
    private const MAX_POINTS = 5;

    /**
     * A rating no review can have. The review loader builds a filter for it that matches no review.
     */
    private const NO_RATING = '0';

    public function __construct(
        private readonly AbstractProductReviewLoader $productReviewLoader
    ) {
    }

    public static function getRequirementType(): string
    {
        return self::SOURCE;
    }

    public function configSpecification(): LoaderConfigSpecification
    {
        return new LoaderConfigSpecification([
            new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: false, hasDefault: true, default: 'productId'),
        ]);
    }

    public function load(
        LoaderInputs $inputs,
        DataRequirement $requirement,
        SalesChannelContext $context,
        Request $request
    ): ContentDataLoaderResult {
        $productId = $inputs->stringOrNull('property');

        if ($productId === null) {
            return ContentDataLoaderResult::notFound();
        }

        $productId = u($productId)->lower()->toString();

        // An unsubstituted placeholder such as "{{productId}}" passes LoaderInputResolver::dereference()
        // untouched; guard after the lowercase (Uuid::VALID_PATTERN is lowercase-only) before it reaches the
        // review loader's `product.id` equals filter.
        if (!Uuid::isValid($productId)) {
            return ContentDataLoaderResult::notFound();
        }

        // The review filters send several ratings in one value, like the options of a listing filter: "5|2".
        // The review loader only reads a list of ratings, so it gets a copy of the request that carries one.
        $points = $request->query->all()['points'] ?? null;
        if (\is_string($points)) {
            $points = $points === '' ? [] : explode('|', $points);
        }

        if (\is_array($points)) {
            $request = clone $request;
            $request->query->set('points', $this->filterRatings($points));
        }

        // Any ShopwareHttpException (e.g. reviews switched off for the sales channel) degrades the element to
        // notFound(); anything else propagates, matching the degradation boundary in
        // Framework/ContentSystem/Hydration/DataLoader/README.md.
        try {
            $result = $this->productReviewLoader->load($request, $context, $productId);
        } catch (ShopwareHttpException) {
            return ContentDataLoaderResult::notFound();
        }

        if ($context->getCustomer() !== null) {
            return ContentDataLoaderResult::uncacheable($result);
        }

        return ContentDataLoaderResult::cachedExternally($result);
    }

    /**
     * Keeps each rating of the scale once. The review loader builds one filter per rating it gets,
     * so the number of filters must not follow the length of a request value.
     * If a value was sent but no valid rating (1 to 5) is left, it returns NO_RATING, so the result is empty
     * instead of showing all reviews.
     *
     * @param array<mixed> $points
     *
     * @return list<string>
     */
    private function filterRatings(array $points): array
    {
        $ratings = [];
        $hasValue = false;
        foreach ($points as $point) {
            if ($point !== '') {
                $hasValue = true;
            }

            if (!\is_string($point) || !ctype_digit($point)) {
                continue;
            }

            $rating = (int) $point;
            if ($rating >= 1 && $rating <= self::MAX_POINTS) {
                $ratings[$rating] = (string) $rating;
            }
        }

        // An empty list means "no filter" to the review loader and would return all reviews.
        if ($ratings === [] && $hasValue) {
            return [self::NO_RATING];
        }

        return array_values($ratings);
    }
}
