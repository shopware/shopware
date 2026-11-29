<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\SalesChannel;

use Shopware\Core\Checkout\Cart\Rule\PaymentMethodRule;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Checkout\Promotion\PromotionEntity;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\Container;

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
            $payload = $lineItem->getPayload();
            if (isset($payload['promotionId']) && \is_string($payload['promotionId'])) {
                $promotionIds[] = $payload['promotionId'];
            }
        }

        if (!$promotionIds) {
            return new PromotionCollection();
        }

        $criteria = (new Criteria($promotionIds))
            ->addAssociation('cartRules')
            ->addAssociation('orderRules')
            ->addAssociation('personaRules');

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

        foreach ($rules as $rule) {
            if (!$this->checkRule($rule)) {
                return false;
            }
        }

        return true;
    }

    private function checkRule(RuleEntity $rule): bool
    {
        $payload = $rule->getPayload();
        if (!$payload instanceof Container) {
            return true;
        }

        foreach ($payload->getRules() as $condition) {
            if ($condition instanceof Container && $this->checkRuleType($condition) === false) {
                return false;
            }
        }

        return true;
    }
}
