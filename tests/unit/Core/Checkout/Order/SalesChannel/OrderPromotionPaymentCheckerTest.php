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
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Checkout\Promotion\PromotionDefinition;
use Shopware\Core\Checkout\Promotion\PromotionEntity;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\Framework\Rule\Container\OrRule;
use Shopware\Core\Framework\Rule\Rule;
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

    public function testLoadsTheRulesOfTheOrderPromotions(): void
    {
        $promotion = self::createPromotion([]);
        $order = self::createOrder($promotion);

        $repository = new StaticEntityRepository([new PromotionCollection([$promotion])], new PromotionDefinition());

        (new OrderPromotionPaymentChecker($repository))->isPaymentChangeable($order, Context::createDefaultContext());

        static::assertCount(1, $repository->searchedCriteria);
        $criteria = $repository->searchedCriteria[0];
        static::assertSame([$promotion->getId()], $criteria->getIds());
        static::assertSame(['cartRules', 'orderRules', 'personaRules'], array_keys($criteria->getAssociations()));
    }

    /**
     * @param list<Rule> $conditions
     */
    #[DataProvider('ruleProvider')]
    public function testPaymentChangeableByRuleConditions(array $conditions, bool $expectedChangeable): void
    {
        $promotion = self::createPromotion($conditions);

        $checker = new OrderPromotionPaymentChecker(new StaticEntityRepository([new PromotionCollection([$promotion])], new PromotionDefinition()));

        static::assertSame($expectedChangeable, $checker->isPaymentChangeable(self::createOrder($promotion), Context::createDefaultContext()));
    }

    /**
     * @return iterable<string, array{list<Rule>, bool}>
     */
    public static function ruleProvider(): iterable
    {
        yield 'rule without payment method condition' => [[new CustomerGroupRule(), new CartAmountRule()], true];
        yield 'payment method condition next to other conditions' => [[new CustomerGroupRule(), new PaymentMethodRule()], false];
    }

    /**
     * @param list<Rule> $conditions
     */
    private static function createPromotion(array $conditions): PromotionEntity
    {
        $rule = new RuleEntity();
        $rule->setId(Uuid::randomHex());
        $rule->setPayload(new AndRule([new OrRule([new AndRule($conditions)])]));

        $promotion = new PromotionEntity();
        $promotion->setId(Uuid::randomHex());
        $promotion->setCartRules(new RuleCollection([$rule]));

        return $promotion;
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
