<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Cms;

use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Cms\Extension\CmsSlotsDataEnrichExtension;
use Shopware\Core\Content\Cms\SalesChannel\Struct\BuyBoxStruct;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductDescriptionReviewsStruct;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Coordinates deferred review-count resolution for buy-box slots when the same
 * CMS page also enriches a product-description-reviews slot, avoiding a
 * redundant product_review count query.
 *
 * @internal
 *
 * @phpstan-type DeferredEntry array{
 *     slot: CmsSlotEntity,
 *     buyBox: BuyBoxStruct,
 *     productParentId: string,
 *     fallback: \Closure(): int
 * }
 * @phpstan-type DeferFrame array{
 *     event: CmsSlotsDataEnrichExtension,
 *     entries: list<DeferredEntry>|null
 * }
 */
#[Package('discovery')]
final class BuyBoxReviewCountSubscriber implements EventSubscriberInterface, ResetInterface
{
    private const BUY_BOX_TYPE = 'buy-box';

    /**
     * @var \WeakMap<ResolverContext, list<DeferFrame>>
     */
    private \WeakMap $deferred;

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
    ) {
        $this->deferred = new \WeakMap();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CmsSlotsDataEnrichExtension::onPre() => ['onPreEnrich', -1000],
            CmsSlotsDataEnrichExtension::onPost() => ['onPostEnrich', 1000],
            CmsSlotsDataEnrichExtension::onError() => ['onErrorEnrich', -1000],
        ];
    }

    public function onPreEnrich(CmsSlotsDataEnrichExtension $event): void
    {
        $hasBuyBox = false;
        $hasReviews = false;

        foreach ($event->slots as $slot) {
            $type = $slot->getType();
            if ($type === self::BUY_BOX_TYPE) {
                $hasBuyBox = true;
            } elseif ($type === ProductDescriptionReviewsCmsElementResolver::TYPE) {
                $hasReviews = true;
            }

            if ($hasBuyBox && $hasReviews) {
                break;
            }
        }

        $resolverContext = $event->resolverContext;
        $canDefer = $hasBuyBox
            && $hasReviews
            && $this->systemConfigService->getBool('core.listing.showReview', $resolverContext->getSalesChannelContext()->getSalesChannelId());

        if (!$canDefer && !isset($this->deferred[$resolverContext])) {
            return;
        }

        $stack = $this->deferred[$resolverContext] ?? [];
        $stack[] = [
            'event' => $event,
            'entries' => $canDefer ? [] : null,
        ];
        $this->deferred[$resolverContext] = $stack;
    }

    /**
     * @param \Closure(): int $fallback
     */
    public function defer(
        ResolverContext $resolverContext,
        CmsSlotEntity $slot,
        BuyBoxStruct $buyBox,
        string $productParentId,
        \Closure $fallback,
    ): bool {
        $stack = $this->deferred[$resolverContext] ?? null;
        if ($stack === null || $stack === []) {
            return false;
        }

        $topIndex = \count($stack) - 1;
        if ($stack[$topIndex]['entries'] === null) {
            return false;
        }

        $stack[$topIndex]['entries'][] = [
            'slot' => $slot,
            'buyBox' => $buyBox,
            'productParentId' => $productParentId,
            'fallback' => $fallback,
        ];
        $this->deferred[$resolverContext] = $stack;

        return true;
    }

    public function onPostEnrich(CmsSlotsDataEnrichExtension $event): void
    {
        $entries = $this->popFrame($event);
        if ($entries === null || $entries === []) {
            return;
        }

        $slots = $event->result;
        $reviewTotalsByParentId = [];

        foreach ($slots as $slot) {
            $data = $slot->getData();
            if (!$data instanceof ProductDescriptionReviewsStruct) {
                continue;
            }

            $product = $data->getProduct();
            $reviews = $data->getReviews();
            if ($product === null || $reviews === null) {
                continue;
            }

            $ratingMatrix = $reviews->getAggregations()->get('ratingMatrix');
            if (!$ratingMatrix instanceof TermsResult) {
                continue;
            }

            $total = 0;
            foreach ($ratingMatrix->getBuckets() as $bucket) {
                $total += $bucket->getCount();
            }

            $reviewTotalsByParentId[$product->getParentId() ?? $product->getId()] = $total;
        }

        foreach ($entries as $entry) {
            $buyBox = $entry['buyBox'];
            if ($entry['slot']->getData() !== $buyBox || $buyBox->getTotalReviews() !== 0) {
                continue;
            }

            $parentId = $entry['productParentId'];
            $buyBox->setTotalReviews($reviewTotalsByParentId[$parentId] ?? ($entry['fallback'])());
        }
    }

    public function onErrorEnrich(CmsSlotsDataEnrichExtension $event): void
    {
        if ($event->result === null) {
            $this->popFrame($event);
        }
    }

    public function reset(): void
    {
        $this->deferred = new \WeakMap();
    }

    /**
     * @return list<DeferredEntry>|null
     */
    private function popFrame(CmsSlotsDataEnrichExtension $event): ?array
    {
        $resolverContext = $event->resolverContext;
        $stack = $this->deferred[$resolverContext] ?? null;
        if ($stack === null || $stack === []) {
            return null;
        }

        $topIndex = \count($stack) - 1;
        if ($stack[$topIndex]['event'] !== $event) {
            return null;
        }

        $frame = array_pop($stack);

        if ($stack === []) {
            unset($this->deferred[$resolverContext]);
        } else {
            $this->deferred[$resolverContext] = $stack;
        }

        return $frame['entries'];
    }
}
