<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Order\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Rule\CartAmountRule;
use Shopware\Core\Checkout\Cart\Rule\PaymentMethodRule;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\SalesChannel\OrderPromotionPaymentChecker;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountCollection;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionSetGroup\PromotionSetGroupCollection;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionSetGroup\PromotionSetGroupEntity;
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Checkout\Promotion\PromotionDefinition;
use Shopware\Core\Checkout\Promotion\PromotionEntity;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\Framework\Rule\Container\Container;
use Shopware\Core\Framework\Rule\Container\NotRule;
use Shopware\Core\Framework\Rule\Container\OrRule;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(OrderPromotionPaymentChecker::class)]
class OrderPromotionPaymentCheckerTest extends TestCase
{
    public function testOrderWithoutPromotionsDoesNotLoadPromotions(): void
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setLineItems(new OrderLineItemCollection());

        $repository = new StaticEntityRepository([], new PromotionDefinition());

        static::assertTrue((new OrderPromotionPaymentChecker($repository))->isPaymentChangeable($order, Context::createDefaultContext()));
        static::assertSame([], $repository->searchedCriteria);
    }

    #[DataProvider('invalidPromotionIdProvider')]
    public function testLineItemWithoutAValidPromotionIdDoesNotLoadPromotions(mixed $promotionId): void
    {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setPayload(['promotionId' => $promotionId]);

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setLineItems(new OrderLineItemCollection([$lineItem]));

        $repository = new StaticEntityRepository([], new PromotionDefinition());

        static::assertTrue((new OrderPromotionPaymentChecker($repository))->isPaymentChangeable($order, Context::createDefaultContext()));
        static::assertSame([], $repository->searchedCriteria);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidPromotionIdProvider(): iterable
    {
        yield 'promotion id that is not a uuid' => ['not-a-uuid'];
        yield 'promotion id that is not a string' => [42];
    }

    public function testLoadsTheRulesOfTheOrderPromotions(): void
    {
        $promotion = self::createPromotion(new AndRule());
        $order = self::createOrder($promotion);

        $repository = new StaticEntityRepository([new PromotionCollection([$promotion])], new PromotionDefinition());

        (new OrderPromotionPaymentChecker($repository))->isPaymentChangeable($order, Context::createDefaultContext());

        static::assertCount(1, $repository->searchedCriteria);
        $criteria = $repository->searchedCriteria[0];
        static::assertSame([$promotion->getId()], $criteria->getIds());
        static::assertSame(['cartRules', 'orderRules', 'personaRules', 'discounts', 'setgroups'], array_keys($criteria->getAssociations()));
        static::assertTrue($criteria->getAssociation('discounts')->hasAssociation('discountRules'));
        static::assertTrue($criteria->getAssociation('setgroups')->hasAssociation('setGroupRules'));
    }

    #[DataProvider('payloadProvider')]
    public function testPaymentChangeableByRulePayload(Container $payload, bool $expectedChangeable): void
    {
        $promotion = self::createPromotion($payload);

        $checker = new OrderPromotionPaymentChecker(new StaticEntityRepository([new PromotionCollection([$promotion])], new PromotionDefinition()));

        static::assertSame($expectedChangeable, $checker->isPaymentChangeable(self::createOrder($promotion), Context::createDefaultContext()));
    }

    /**
     * @return iterable<string, array{Container, bool}>
     */
    public static function payloadProvider(): iterable
    {
        yield 'no payment method condition' => [new AndRule([new OrRule([new AndRule([new CustomerGroupRule(), new CartAmountRule()])])]), true];
        yield 'payment method condition next to other conditions' => [new AndRule([new OrRule([new AndRule([new CustomerGroupRule(), new PaymentMethodRule()])])]), false];
        yield 'payment method condition at the root' => [new AndRule([new PaymentMethodRule()]), false];
        yield 'negated payment method condition' => [new AndRule([new OrRule([new AndRule([new NotRule([new PaymentMethodRule()])])])]), false];
    }

    public function testPaymentBoundPromotionNextToAPlainPromotion(): void
    {
        $plainPromotion = self::createPromotion(new AndRule([new OrRule([new AndRule([new CustomerGroupRule()])])]));
        $paymentBoundPromotion = self::createPromotion(new AndRule([new OrRule([new AndRule([new PaymentMethodRule()])])]));

        $order = self::createOrder($plainPromotion);
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setPayload(['promotionId' => $paymentBoundPromotion->getId()]);
        $order->getLineItems()?->add($lineItem);

        $checker = new OrderPromotionPaymentChecker(new StaticEntityRepository([new PromotionCollection([$plainPromotion, $paymentBoundPromotion])], new PromotionDefinition()));

        static::assertFalse($checker->isPaymentChangeable($order, Context::createDefaultContext()));
    }

    #[DataProvider('discountRuleProvider')]
    public function testPaymentChangeableByDiscountRule(bool $considerAdvancedRules, bool $expectedChangeable): void
    {
        $discount = new PromotionDiscountEntity();
        $discount->setId(Uuid::randomHex());
        $discount->setConsiderAdvancedRules($considerAdvancedRules);
        $discount->setDiscountRules(new RuleCollection([self::createRule(new AndRule([new OrRule([new AndRule([new PaymentMethodRule()])])]))]));

        $promotion = self::createPromotion(new AndRule());
        $promotion->setDiscounts(new PromotionDiscountCollection([$discount]));

        $checker = new OrderPromotionPaymentChecker(new StaticEntityRepository([new PromotionCollection([$promotion])], new PromotionDefinition()));

        static::assertSame($expectedChangeable, $checker->isPaymentChangeable(self::createOrder($promotion), Context::createDefaultContext()));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function discountRuleProvider(): iterable
    {
        yield 'payment method condition in an advanced discount rule' => [true, false];
        yield 'discount rules are not applied without advanced rules' => [false, true];
    }

    public function testPaymentMethodConditionInASetGroupRule(): void
    {
        $setGroup = new PromotionSetGroupEntity();
        $setGroup->setId(Uuid::randomHex());
        $setGroup->setSetGroupRules(new RuleCollection([self::createRule(new AndRule([new OrRule([new AndRule([new PaymentMethodRule()])])]))]));

        $promotion = self::createPromotion(new AndRule());
        $promotion->setSetgroups(new PromotionSetGroupCollection([$setGroup]));

        $checker = new OrderPromotionPaymentChecker(new StaticEntityRepository([new PromotionCollection([$promotion])], new PromotionDefinition()));

        static::assertFalse($checker->isPaymentChangeable(self::createOrder($promotion), Context::createDefaultContext()));
    }

    private static function createPromotion(Container $payload): PromotionEntity
    {
        $promotion = new PromotionEntity();
        $promotion->setId(Uuid::randomHex());
        $promotion->setCartRules(new RuleCollection([self::createRule($payload)]));

        return $promotion;
    }

    private static function createRule(Container $payload): RuleEntity
    {
        $rule = new RuleEntity();
        $rule->setId(Uuid::randomHex());
        $rule->setPayload($payload);

        return $rule;
    }

    private static function createOrder(PromotionEntity $promotion): OrderEntity
    {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setPayload(['promotionId' => $promotion->getId()]);

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setLineItems(new OrderLineItemCollection([$lineItem]));

        return $order;
    }
}
