<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Cms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Cms\Extension\CmsSlotsDataEnrichExtension;
use Shopware\Core\Content\Cms\SalesChannel\Struct\BuyBoxStruct;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductDescriptionReviewsStruct;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewCollection;
use Shopware\Core\Content\Product\Cms\BuyBoxReviewCountSubscriber;
use Shopware\Core\Content\Product\Cms\ProductDescriptionReviewsCmsElementResolver;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewResult;
use Shopware\Core\Content\Product\SalesChannel\Review\RatingMatrix;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(BuyBoxReviewCountSubscriber::class)]
class BuyBoxReviewCountSubscriberTest extends TestCase
{
    public function testGetSubscribedEvents(): void
    {
        static::assertSame([
            CmsSlotsDataEnrichExtension::onPre() => ['onPreEnrich', -1000],
            CmsSlotsDataEnrichExtension::onPost() => ['onPostEnrich', 1000],
            CmsSlotsDataEnrichExtension::onError() => ['onErrorEnrich', -1000],
        ], BuyBoxReviewCountSubscriber::getSubscribedEvents());
    }

    public function testReusesRatingMatrixBucketCountsIncludingZeroAndNullPoints(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => true]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $buyBoxSlot = $this->createSlot('buy-box-slot', 'buy-box');
        $reviewsSlot = $this->createSlot('reviews-slot', ProductDescriptionReviewsCmsElementResolver::TYPE);
        $slots = new CmsSlotCollection([$buyBoxSlot, $reviewsSlot]);
        $extension = new CmsSlotsDataEnrichExtension($slots, [], [], [], $resolverContext);

        $subscriber->onPreEnrich($extension);

        $buyBox = new BuyBoxStruct();
        $buyBox->setTotalReviews(0);
        $buyBoxSlot->setData($buyBox);

        $deferred = $subscriber->defer(
            $resolverContext,
            $buyBoxSlot,
            $buyBox,
            'parent-1',
            static function (): never {
                static::fail('Fallback must not be called when matching ratingMatrix is present');
            },
        );
        static::assertTrue($deferred);

        $variant = new SalesChannelProductEntity();
        $variant->setId('variant-1');
        $variant->setParentId('parent-1');

        $reviewsStruct = new ProductDescriptionReviewsStruct();
        $reviewsStruct->setProduct($variant);
        $reviewsStruct->setReviews($this->createReviewResult(
            'variant-1',
            new AggregationResultCollection([
                new TermsResult('ratingMatrix', [
                    new Bucket('5', 2, null),
                    new Bucket('0', 1, null),
                    new Bucket('', 1, null),
                ]),
            ]),
            2,
        ));
        $reviewsSlot->setData($reviewsStruct);

        $extension->result = $slots;
        $subscriber->onPostEnrich($extension);

        static::assertSame(4, $buyBox->getTotalReviews());
    }

    public function testFallsBackWhenProductDoesNotMatch(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => true]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $buyBoxSlot = $this->createSlot('buy-box-slot', 'buy-box');
        $reviewsSlot = $this->createSlot('reviews-slot', ProductDescriptionReviewsCmsElementResolver::TYPE);
        $slots = new CmsSlotCollection([$buyBoxSlot, $reviewsSlot]);
        $extension = new CmsSlotsDataEnrichExtension($slots, [], [], [], $resolverContext);

        $subscriber->onPreEnrich($extension);

        $buyBox = new BuyBoxStruct();
        $buyBox->setTotalReviews(0);
        $buyBoxSlot->setData($buyBox);

        $fallbackCalls = 0;
        static::assertTrue($subscriber->defer(
            $resolverContext,
            $buyBoxSlot,
            $buyBox,
            'product-a',
            static function () use (&$fallbackCalls): int {
                ++$fallbackCalls;

                return 7;
            },
        ));

        $otherProduct = new SalesChannelProductEntity();
        $otherProduct->setId('product-b');

        $reviewsStruct = new ProductDescriptionReviewsStruct();
        $reviewsStruct->setProduct($otherProduct);
        $reviewsStruct->setReviews($this->createReviewResult(
            'product-b',
            new AggregationResultCollection([new TermsResult('ratingMatrix', [new Bucket('5', 1, null)])]),
            1,
        ));
        $reviewsSlot->setData($reviewsStruct);

        $extension->result = $slots;
        $subscriber->onPostEnrich($extension);

        static::assertSame(1, $fallbackCalls);
        static::assertSame(7, $buyBox->getTotalReviews());
    }

    public function testFallsBackWhenRatingMatrixAggregationIsMissing(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => true]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $buyBoxSlot = $this->createSlot('buy-box-slot', 'buy-box');
        $reviewsSlot = $this->createSlot('reviews-slot', ProductDescriptionReviewsCmsElementResolver::TYPE);
        $slots = new CmsSlotCollection([$buyBoxSlot, $reviewsSlot]);
        $extension = new CmsSlotsDataEnrichExtension($slots, [], [], [], $resolverContext);

        $subscriber->onPreEnrich($extension);

        $buyBox = new BuyBoxStruct();
        $buyBox->setTotalReviews(0);
        $buyBoxSlot->setData($buyBox);

        static::assertTrue($subscriber->defer($resolverContext, $buyBoxSlot, $buyBox, 'product-1', static fn (): int => 6));

        $product = new SalesChannelProductEntity();
        $product->setId('product-1');

        $reviewsStruct = new ProductDescriptionReviewsStruct();
        $reviewsStruct->setProduct($product);
        $reviewsStruct->setReviews($this->createReviewResult('product-1', new AggregationResultCollection(), 2));
        $reviewsSlot->setData($reviewsStruct);

        $extension->result = $slots;
        $subscriber->onPostEnrich($extension);

        static::assertSame(6, $buyBox->getTotalReviews());
    }

    public function testDoesNotDeferWhenReviewsSlotIsMissing(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => true]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $buyBoxSlot = $this->createSlot('buy-box-slot', 'buy-box');
        $extension = new CmsSlotsDataEnrichExtension(new CmsSlotCollection([$buyBoxSlot]), [], [], [], $resolverContext);

        $subscriber->onPreEnrich($extension);

        $buyBox = new BuyBoxStruct();
        static::assertFalse($subscriber->defer($resolverContext, $buyBoxSlot, $buyBox, 'product-1', static fn (): int => 1));
    }

    public function testDoesNotDeferWhenReviewsDisabledInConfig(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => false]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $buyBoxSlot = $this->createSlot('buy-box-slot', 'buy-box');
        $reviewsSlot = $this->createSlot('reviews-slot', ProductDescriptionReviewsCmsElementResolver::TYPE);
        $extension = new CmsSlotsDataEnrichExtension(new CmsSlotCollection([$buyBoxSlot, $reviewsSlot]), [], [], [], $resolverContext);

        $subscriber->onPreEnrich($extension);

        $buyBox = new BuyBoxStruct();
        static::assertFalse($subscriber->defer($resolverContext, $buyBoxSlot, $buyBox, 'product-1', static fn (): int => 1));
    }

    public function testRespectsDecoratorOverrideOfTotalReviewsAndSlotData(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => true]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $overriddenSlot = $this->createSlot('buy-box-overridden', 'buy-box');
        $replacedSlot = $this->createSlot('buy-box-replaced', 'buy-box');
        $reviewsSlot = $this->createSlot('reviews-slot', ProductDescriptionReviewsCmsElementResolver::TYPE);
        $slots = new CmsSlotCollection([$overriddenSlot, $replacedSlot, $reviewsSlot]);
        $extension = new CmsSlotsDataEnrichExtension($slots, [], [], [], $resolverContext);

        $subscriber->onPreEnrich($extension);

        $overriddenBuyBox = new BuyBoxStruct();
        $overriddenBuyBox->setTotalReviews(0);
        $overriddenSlot->setData($overriddenBuyBox);

        $replacedBuyBox = new BuyBoxStruct();
        $replacedBuyBox->setTotalReviews(0);
        $replacedSlot->setData($replacedBuyBox);

        $failFallback = static function (): never {
            static::fail('Fallback must not be called for overridden or replaced slot data');
        };

        static::assertTrue($subscriber->defer($resolverContext, $overriddenSlot, $overriddenBuyBox, 'product-1', $failFallback));
        static::assertTrue($subscriber->defer($resolverContext, $replacedSlot, $replacedBuyBox, 'product-2', $failFallback));

        // Simulate decorators modifying totalReviews or replacing the slot struct
        $overriddenBuyBox->setTotalReviews(99);
        $replacementBuyBox = new BuyBoxStruct();
        $replacementBuyBox->setTotalReviews(0);
        $replacedSlot->setData($replacementBuyBox);

        $extension->result = $slots;
        $subscriber->onPostEnrich($extension);

        static::assertSame(99, $overriddenBuyBox->getTotalReviews());
        static::assertSame(0, $replacedBuyBox->getTotalReviews());
        static::assertSame(0, $replacementBuyBox->getTotalReviews());
    }

    public function testHandlesNestedEnrichmentWithSameResolverContext(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => true]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $outerBuyBoxSlot = $this->createSlot('outer-buy-box', 'buy-box');
        $outerReviewsSlot = $this->createSlot('outer-reviews', ProductDescriptionReviewsCmsElementResolver::TYPE);
        $outerSlots = new CmsSlotCollection([$outerBuyBoxSlot, $outerReviewsSlot]);
        $outerExtension = new CmsSlotsDataEnrichExtension($outerSlots, [], [], [], $resolverContext);

        $subscriber->onPreEnrich($outerExtension);

        // Nested enrichment without product-description-reviews using the same ResolverContext
        $innerBuyBoxSlot = $this->createSlot('inner-buy-box', 'buy-box');
        $innerSlots = new CmsSlotCollection([$innerBuyBoxSlot]);
        $innerExtension = new CmsSlotsDataEnrichExtension($innerSlots, [], [], [], $resolverContext);

        $subscriber->onPreEnrich($innerExtension);

        $innerBuyBox = new BuyBoxStruct();
        static::assertFalse($subscriber->defer($resolverContext, $innerBuyBoxSlot, $innerBuyBox, 'inner-product', static fn (): int => 1));

        $innerExtension->result = $innerSlots;
        $subscriber->onPostEnrich($innerExtension);

        // Outer frame must still be active
        $outerBuyBox = new BuyBoxStruct();
        $outerBuyBox->setTotalReviews(0);
        $outerBuyBoxSlot->setData($outerBuyBox);
        static::assertTrue($subscriber->defer($resolverContext, $outerBuyBoxSlot, $outerBuyBox, 'outer-product', static fn (): int => 9));

        $outerExtension->result = $outerSlots;
        $subscriber->onPostEnrich($outerExtension);

        static::assertSame(9, $outerBuyBox->getTotalReviews());
    }

    public function testErrorClearsFrameWhenUnrecoveredAndKeepsFrameWhenRecovered(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => true]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $buyBoxSlot = $this->createSlot('buy-box-slot', 'buy-box');
        $reviewsSlot = $this->createSlot('reviews-slot', ProductDescriptionReviewsCmsElementResolver::TYPE);
        $slots = new CmsSlotCollection([$buyBoxSlot, $reviewsSlot]);

        // Unrecovered error pops the frame immediately
        $failedExtension = new CmsSlotsDataEnrichExtension($slots, [], [], [], $resolverContext);
        $subscriber->onPreEnrich($failedExtension);
        $subscriber->onErrorEnrich($failedExtension);
        static::assertFalse($subscriber->defer($resolverContext, $buyBoxSlot, new BuyBoxStruct(), 'product-1', static fn (): int => 1));

        // Recovered error keeps the frame for onPostEnrich
        $recoveredExtension = new CmsSlotsDataEnrichExtension($slots, [], [], [], $resolverContext);
        $subscriber->onPreEnrich($recoveredExtension);
        $buyBox = new BuyBoxStruct();
        $buyBox->setTotalReviews(0);
        $buyBoxSlot->setData($buyBox);
        static::assertTrue($subscriber->defer($resolverContext, $buyBoxSlot, $buyBox, 'product-1', static fn (): int => 5));

        $recoveredExtension->result = $slots;
        $subscriber->onErrorEnrich($recoveredExtension);
        $subscriber->onPostEnrich($recoveredExtension);

        static::assertSame(5, $buyBox->getTotalReviews());
    }

    public function testResetClearsDeferredState(): void
    {
        $subscriber = new BuyBoxReviewCountSubscriber(new StaticSystemConfigService(['core.listing.showReview' => true]));
        $resolverContext = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $buyBoxSlot = $this->createSlot('buy-box-slot', 'buy-box');
        $reviewsSlot = $this->createSlot('reviews-slot', ProductDescriptionReviewsCmsElementResolver::TYPE);
        $extension = new CmsSlotsDataEnrichExtension(new CmsSlotCollection([$buyBoxSlot, $reviewsSlot]), [], [], [], $resolverContext);

        $subscriber->onPreEnrich($extension);
        $subscriber->reset();

        static::assertFalse($subscriber->defer($resolverContext, $buyBoxSlot, new BuyBoxStruct(), 'product-1', static fn (): int => 1));
    }

    private function createSlot(string $id, string $type): CmsSlotEntity
    {
        $slot = new CmsSlotEntity();
        $slot->setId($id);
        $slot->setUniqueIdentifier($id);
        $slot->setSlot($id);
        $slot->setType($type);

        return $slot;
    }

    private function createReviewResult(string $productId, AggregationResultCollection $aggregations, int $total): ProductReviewResult
    {
        $searchResult = new EntitySearchResult(
            'product_review',
            $total,
            new ProductReviewCollection(),
            $aggregations,
            new Criteria(),
            Context::createDefaultContext(),
        );

        return ProductReviewResult::fromSearchResult($searchResult, new RatingMatrix([]), $productId, $total);
    }
}
