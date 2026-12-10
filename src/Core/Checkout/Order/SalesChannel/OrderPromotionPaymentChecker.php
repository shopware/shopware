<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\SalesChannel;

use Shopware\Core\Checkout\Cart\Rule\PaymentMethodRule;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Checkout\Promotion\PromotionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\Container;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('checkout')]
final readonly class OrderPromotionPaymentChecker
{
    /**
     * @param EntityRepository<PromotionCollection> $promotionRepository
     */
    public function __construct(
        private EntityRepository $promotionRepository,
    ) {
    }

    public function isPaymentChangeable(OrderEntity $order, Context $context): bool
    {
        foreach ($this->getActivePromotions($order, $context) as $promotion) {
            if (!$this->checkPromotion($promotion)) {
                return false;
            }
        }

        return true;
    }

    private function getActivePromotions(OrderEntity $order, Context $context): PromotionCollection
    {
        $promotionIds = [];
        foreach ($order->getLineItems() ?? [] as $lineItem) {
            $promotionId = $lineItem->getPayloadValue('promotionId');
            if (\is_string($promotionId) && Uuid::isValid($promotionId)) {
                $promotionIds[] = $promotionId;
            }
        }

        if (!$promotionIds) {
            return new PromotionCollection();
        }

        $criteria = (new Criteria($promotionIds))
            ->addAssociation('cartRules')
            ->addAssociation('orderRules')
            ->addAssociation('personaRules')
            ->addAssociation('discounts.discountRules')
            ->addAssociation('setgroups.setGroupRules');

        return $this->promotionRepository->search($criteria, $context)->getEntities();
    }

    private function checkRuleType(Container $rule): bool
    {
        foreach ($rule->getRules() as $nestedRule) {
            if ($nestedRule instanceof Container && $this->checkRuleType($nestedRule) === false) {
                return false;
            }
            if ($nestedRule instanceof PaymentMethodRule) {
                return false;
            }
        }

        return true;
    }

    private function checkPromotion(PromotionEntity $promotion): bool
    {
        $rules = [...($promotion->getCartRules() ?? []), ...($promotion->getOrderRules() ?? []), ...($promotion->getPersonaRules() ?? [])];

        foreach ($promotion->getDiscounts() ?? [] as $discount) {
            if ($discount->isConsiderAdvancedRules()) {
                $rules = [...$rules, ...($discount->getDiscountRules() ?? [])];
            }
        }

        foreach ($promotion->getSetgroups() ?? [] as $setGroup) {
            $rules = [...$rules, ...($setGroup->getSetGroupRules() ?? [])];
        }

        foreach ($rules as $rule) {
            $payload = $rule->getPayload();
            if ($payload instanceof Container && !$this->checkRuleType($payload)) {
                return false;
            }
        }

        return true;
    }
}
