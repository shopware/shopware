<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SalesChannel\Listing\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Listing\Filter;
use Shopware\Core\Content\Product\SalesChannel\Listing\Filter\RatingListingFilterHandler;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MaxResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(RatingListingFilterHandler::class)]
class RatingFilterHandlerTest extends TestCase
{
    public function testFilterCanBeSkipped(): void
    {
        $result = (new RatingListingFilterHandler())->create(
            new Request([], ['rating-filter' => false]),
            static::createStub(SalesChannelContext::class)
        );

        static::assertNull($result);
    }

    /**
     * @param array{rating?: int} $params
     */
    #[DataProvider('filterProvider')]
    public function testFilterCanBeCreated(array $params, bool $active, int $minimum): void
    {
        $result = (new RatingListingFilterHandler())->create(
            new Request($params),
            static::createStub(SalesChannelContext::class)
        );

        $expected = new Filter(
            'rating',
            $active,
            [new MaxAggregation('rating', 'product.ratingAverage')],
            new RangeFilter('product.ratingAverage', [
                RangeFilter::GTE => $minimum,
            ]),
            $params['rating'] ?? null
        );

        static::assertEquals($expected, $result);
    }

    public static function filterProvider(): \Generator
    {
        yield 'maximum rating without an active filter' => [[], false, 0];
        yield 'minimum rating of four' => [['rating' => 4], true, 4];
        yield 'minimum rating of three' => [['rating' => 3], true, 3];
    }

    #[DataProvider('maximumProvider')]
    public function testRatingMaximum(?float $maximum, ?float $expected, bool $enabled = true, string $field = 'product.ratingAverage'): void
    {
        $result = new ProductListingResult(
            'product',
            0,
            new ProductCollection(),
            new AggregationResultCollection([new MaxResult('rating', $maximum)]),
            (new Criteria())->addAggregation(new MaxAggregation('rating', $field)),
            Context::createDefaultContext()
        );

        $request = new Request([], ['rating-filter' => $enabled]);
        (new RatingListingFilterHandler())->process($request, $result, static::createStub(SalesChannelContext::class));

        $rating = $result->getAggregations()->get('rating');
        static::assertInstanceOf(MaxResult::class, $rating);
        static::assertSame($expected, $rating->getMax());
    }

    public static function maximumProvider(): \Generator
    {
        yield 'only negative ratings' => [-1.0, null];
        yield 'unrated products' => [0.0, 0.0];
        yield 'positive rating' => [4.5, 4.5];
        yield 'empty listing' => [null, null];
        yield 'disabled filter leaves a custom maximum intact' => [-1.0, -1.0, false];
        yield 'extension replaced the rating field' => [-1.0, -1.0, true, 'product.customFields.score'];
    }
}
