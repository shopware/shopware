<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryInformation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Rule\CartRuleScope;
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionLengthRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemScope;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Rule\RuleConfig;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Checkout\CartRuleFixture;
use Shopware\Tests\Unit\Core\Checkout\Customer\Rule\TestRuleScope;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(LineItemDimensionLengthRule::class)]
#[Group('rules')]
class LineItemDimensionLengthRuleTest extends TestCase
{
    private LineItemDimensionLengthRule $rule;

    protected function setUp(): void
    {
        $this->rule = new LineItemDimensionLengthRule();
    }

    public function testGetName(): void
    {
        static::assertSame('cartLineItemDimensionLength', $this->rule->getName());
    }

    public function testGetConstraints(): void
    {
        $ruleConstraints = $this->rule->getConstraints();

        static::assertEquals([
            new NotBlank(),
            new AtLeastOneOf([new Type('float'), new Type('int')]),
        ], $ruleConstraints['amount']);
        static::assertArrayHasKey('operator', $ruleConstraints, 'Rule Constraint operator is not defined');
    }

    #[DataProvider('getMatchingRuleTestData')]
    public function testIfMatchesCorrectWithLineItem(
        string $operator,
        float $amount,
        ?float $lineItemAmount,
        bool $expected,
        bool $lineItemWithoutDeliveryInfo = false
    ): void {
        $this->rule->assign([
            'amount' => $amount,
            'operator' => $operator,
        ]);

        $lineItem = $this->createLineItemWithLength($lineItemAmount);
        if ($lineItemWithoutDeliveryInfo) {
            $lineItem = CartRuleFixture::createDigitalProductLineItem();
        }

        $match = $this->rule->match(new LineItemScope(
            $lineItem,
            static::createStub(SalesChannelContext::class)
        ));

        static::assertSame($expected, $match);
    }

    /**
     * @return \Traversable<string, array<string|int|bool|null>>
     */
    public static function getMatchingRuleTestData(): \Traversable
    {
        // OPERATOR_EQ
        yield 'match / operator equals / same length' => [Rule::OPERATOR_EQ, 100, 100, true];
        yield 'no match / operator equals / different length' => [Rule::OPERATOR_EQ, 200, 100, false];
        yield 'no match / operator equals / without delivery info' => [Rule::OPERATOR_EQ, 200, 100, false, true];
        // OPERATOR_NEQ
        yield 'no match / operator not equals / same length' => [Rule::OPERATOR_NEQ, 100, 100, false];
        yield 'match / operator not equals / different length' => [Rule::OPERATOR_NEQ, 200, 100, true];
        // OPERATOR_GT
        yield 'no match / operator greater than / lower length' => [Rule::OPERATOR_GT, 100, 50, false];
        yield 'no match / operator greater than / same length' => [Rule::OPERATOR_GT, 100, 100, false];
        yield 'match / operator greater than / higher length' => [Rule::OPERATOR_GT, 100, 200, true];
        // OPERATOR_GTE
        yield 'no match / operator greater than equals / lower length' => [Rule::OPERATOR_GTE, 100, 50, false];
        yield 'match / operator greater than equals / same length' => [Rule::OPERATOR_GTE, 100, 100, true];
        yield 'match / operator greater than equals / higher length' => [Rule::OPERATOR_GTE, 100, 200, true];
        // OPERATOR_LT
        yield 'match / operator lower than / lower length' => [Rule::OPERATOR_LT, 100, 50, true];
        yield 'no match / operator lower than / same length' => [Rule::OPERATOR_LT, 100, 100, false];
        yield 'no match / operator lower than / higher length' => [Rule::OPERATOR_LT, 100, 200, false];
        // OPERATOR_LTE
        yield 'match / operator lower than equals / lower length' => [Rule::OPERATOR_LTE, 100, 50, true];
        yield 'match / operator lower than equals / same length' => [Rule::OPERATOR_LTE, 100, 100, true];
        yield 'no match / operator lower than equals / higher length' => [Rule::OPERATOR_LTE, 100, 200, false];
        // OPERATOR_EMPTY
        yield 'match / operator empty / null length' => [Rule::OPERATOR_EMPTY, 100, null, true];
        yield 'no match / operator empty / length' => [Rule::OPERATOR_EMPTY, 100, 200, false];

        yield 'match / operator not equals / without delivery info' => [Rule::OPERATOR_NEQ, 200, 100, true, true];
        yield 'match / operator empty / without delivery info' => [Rule::OPERATOR_EMPTY, 100, 200, true, true];
    }

    #[DataProvider('getCartRuleScopeTestData')]
    public function testIfMatchesCorrectWithCartRuleScope(
        string $operator,
        float $amount,
        ?float $lineItemAmount1,
        ?float $lineItemAmount2,
        bool $expected,
        bool $lineItem1WithoutDeliveryInfo = false,
        bool $lineItem2WithoutDeliveryInfo = false,
        ?float $containerLineItemAmount = null
    ): void {
        $this->rule->assign([
            'amount' => $amount,
            'operator' => $operator,
        ]);

        $lineItem1 = $this->createLineItemWithLength($lineItemAmount1);
        if ($lineItem1WithoutDeliveryInfo) {
            $lineItem1 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItem2 = $this->createLineItemWithLength($lineItemAmount2);
        if ($lineItem2WithoutDeliveryInfo) {
            $lineItem2 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItemCollection = new LineItemCollection([
            $lineItem1,
            $lineItem2,
        ]);

        $cart = CartRuleFixture::createCart($lineItemCollection);

        $match = $this->rule->match(new CartRuleScope(
            $cart,
            static::createStub(SalesChannelContext::class)
        ));

        static::assertSame($expected, $match);
    }

    #[DataProvider('getCartRuleScopeTestData')]
    public function testIfMatchesCorrectWithCartRuleScopeNested(
        string $operator,
        float $amount,
        ?float $lineItemAmount1,
        ?float $lineItemAmount2,
        bool $expected,
        bool $lineItem1WithoutDeliveryInfo = false,
        bool $lineItem2WithoutDeliveryInfo = false,
        ?float $containerLineItemAmount = null
    ): void {
        $this->rule->assign([
            'amount' => $amount,
            'operator' => $operator,
        ]);

        $lineItem1 = $this->createLineItemWithLength($lineItemAmount1);
        if ($lineItem1WithoutDeliveryInfo) {
            $lineItem1 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItem2 = $this->createLineItemWithLength($lineItemAmount2);
        if ($lineItem2WithoutDeliveryInfo) {
            $lineItem2 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItemCollection = new LineItemCollection([
            $lineItem1,
            $lineItem2,
        ]);

        $containerLineItem = CartRuleFixture::createLineItem();
        if ($containerLineItemAmount !== null) {
            $containerLineItem = $this->createLineItemWithLength($containerLineItemAmount);
        }
        $containerLineItem->setChildren($lineItemCollection);
        $cart = CartRuleFixture::createCart(new LineItemCollection([$containerLineItem]));

        $match = $this->rule->match(new CartRuleScope(
            $cart,
            static::createStub(SalesChannelContext::class)
        ));

        static::assertSame($expected, $match);
    }

    /**
     * @return \Traversable<string, array<string|int|bool|null>>
     */
    public static function getCartRuleScopeTestData(): \Traversable
    {
        // OPERATOR_EQ
        yield 'match / operator equals / same length' => [
            'operator' => Rule::OPERATOR_EQ,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 200,
            'expected' => true,
        ];
        yield 'no match / operator equals / different length' => [
            'operator' => Rule::OPERATOR_EQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 300,
            'expected' => false,
        ];
        yield 'no match / operator equals / item 1 without delivery info' => [
            'operator' => Rule::OPERATOR_EQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 300,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => true,
        ];
        yield 'no match / operator equals / item 2 without delivery info' => [
            'operator' => Rule::OPERATOR_EQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 300,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
        yield 'no match / operator equals / item 1 and 2 without delivery info' => [
            'operator' => Rule::OPERATOR_EQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 300,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => true,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
        // OPERATOR_NEQ
        yield 'no match / operator not equals / same length' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 100,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => false,
            'containerLineItemAmount' => 100,
        ];
        yield 'match / operator not equals / different length' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 200,
            'expected' => true,
        ];
        yield 'match / operator not equals / different length 2' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 300,
            'expected' => true,
        ];
        // OPERATOR_GT
        yield 'no match / operator greater than / lower length' => [
            'operator' => Rule::OPERATOR_GT,
            'amount' => 100,
            'lineItemAmount1' => 50,
            'lineItemAmount2' => 70,
            'expected' => false,
        ];
        yield 'no match / operator greater than / same length' => [
            'operator' => Rule::OPERATOR_GT,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 70,
            'expected' => false,
        ];
        yield 'match / operator greater than / higher length' => [
            'operator' => Rule::OPERATOR_GT,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 70,
            'expected' => true,
        ];
        // OPERATOR_GTE
        yield 'no match / operator greater than equals / lower length' => [
            'operator' => Rule::OPERATOR_GTE,
            'amount' => 100,
            'lineItemAmount1' => 50,
            'lineItemAmount2' => 70,
            'expected' => false,
        ];
        yield 'match / operator greater than equals / same length' => [
            'operator' => Rule::OPERATOR_GTE,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 70,
            'expected' => true,
        ];
        yield 'match / operator greater than equals / higher length' => [
            'operator' => Rule::OPERATOR_GTE,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 70,
            'expected' => true,
        ];
        // OPERATOR_LT
        yield 'match / operator lower than / lower length' => [
            'operator' => Rule::OPERATOR_LT,
            'amount' => 100,
            'lineItemAmount1' => 50,
            'lineItemAmount2' => 120,
            'expected' => true,
        ];
        yield 'no match / operator lower than / same length' => [
            'operator' => Rule::OPERATOR_LT,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 120,
            'expected' => false,
        ];
        yield 'no match / operator lower than / higher length' => [
            'operator' => Rule::OPERATOR_LT,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 120,
            'expected' => false,
        ];
        // OPERATOR_LTE
        yield 'match / operator lower than equals / lower length' => [
            'operator' => Rule::OPERATOR_LTE,
            'amount' => 100,
            'lineItemAmount1' => 50,
            'lineItemAmount2' => 120,
            'expected' => true,
        ];
        yield 'match / operator lower than equals / same length' => [
            'operator' => Rule::OPERATOR_LTE,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 120,
            'expected' => true,
        ];
        yield 'no match / operator lower than equals / higher length' => [
            'operator' => Rule::OPERATOR_LTE,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 120,
            'expected' => false,
        ];
        // OPERATOR_EMPTY
        yield 'match / operator empty / null length 1' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 100,
            'lineItemAmount1' => null,
            'lineItemAmount2' => 120,
            'expected' => true,
        ];
        yield 'match / operator empty / null length 2' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => null,
            'expected' => true,
        ];
        yield 'no match / operator empty / length' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 120,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => false,
            'containerLineItemAmount' => 200,
        ];

        yield 'match / operator not equals / item 1 and 2 without delivery info' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 300,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => true,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
        yield 'match / operator not equals / item 1 without delivery info' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 100,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => true,
        ];
        yield 'match / operator not equals / item 2 without delivery info' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 100,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => true,
        ];

        yield 'match / operator empty / item 1 and 2 without delivery info' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 300,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => true,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
        yield 'match / operator empty / item 1 without delivery info' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 100,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => true,
        ];
        yield 'match / operator empty / item 2 without delivery info' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 100,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
    }

    public function testMatchWithUnsupportedScopeShouldReturnFalse(): void
    {
        $scope = new TestRuleScope(static::createStub(SalesChannelContext::class));

        $lineItemDimensionLengthRule = new LineItemDimensionLengthRule();

        static::assertFalse($lineItemDimensionLengthRule->match($scope));
    }

    public function testGetConstraintsWithEmptyOperator(): void
    {
        $lineItemDimensionLengthRule = new LineItemDimensionLengthRule(Rule::OPERATOR_EMPTY);

        $result = $lineItemDimensionLengthRule->getConstraints();

        static::assertInstanceOf(NotBlank::class, $result['operator'][0]);
        static::assertInstanceOf(Choice::class, $result['operator'][1]);
        static::assertIsArray($result['operator'][1]->choices);
        static::assertContains('empty', $result['operator'][1]->choices);
    }

    public function testGetConfig(): void
    {
        $lineItemDimensionLengthRule = new LineItemDimensionLengthRule();
        $result = $lineItemDimensionLengthRule->getConfig();

        $expectedOperatorSet = array_merge(RuleConfig::OPERATOR_SET_NUMBER, [Rule::OPERATOR_EMPTY]);

        static::assertSame($expectedOperatorSet, $result->getData()['operatorSet']['operators']);
        static::assertSame(RuleConfig::UNIT_DIMENSION, $result->getData()['fields']['amount']['config']['unit']);
    }

    #[DataProviderExternal(CartRuleFixture::class, 'lineItemWithoutProductDataProvider')]
    public function testLineItemWithoutProductData(string $type, bool $lineItemScope, bool $expected): void
    {
        $rule = new LineItemDimensionLengthRule(Rule::OPERATOR_NEQ, 5.0);

        $lineItem = CartRuleFixture::createLineItem($type);
        $context = static::createStub(SalesChannelContext::class);

        $scope = $lineItemScope
            ? new LineItemScope($lineItem, $context)
            : new CartRuleScope(CartRuleFixture::createCart(new LineItemCollection([$lineItem])), $context);

        static::assertSame($expected, $rule->match($scope));
    }

    #[DataProviderExternal(CartRuleFixture::class, 'lineItemTypeProvider')]
    public function testLineItemWithDeliveryInformationIsEvaluated(string $type, bool $lineItemScope): void
    {
        $rule = new LineItemDimensionLengthRule(Rule::OPERATOR_EQ, 5.0);
        $lineItem = CartRuleFixture::createLineItem($type)->setDeliveryInformation(CartRuleFixture::createLineItemWithDeliveryInfo(false, 1, 50.0, null, null, 5.0)->getDeliveryInformation());
        $context = static::createStub(SalesChannelContext::class);

        $scope = $lineItemScope
            ? new LineItemScope($lineItem, $context)
            : new CartRuleScope(CartRuleFixture::createCart(new LineItemCollection([$lineItem])), $context);

        static::assertTrue($rule->match($scope));
    }

    public function testCustomLineItemWithDeliveryInformationIsEvaluatedInCart(): void
    {
        $rule = new LineItemDimensionLengthRule(Rule::OPERATOR_NEQ, 5.0);
        $lineItem = CartRuleFixture::createLineItem(LineItem::CUSTOM_LINE_ITEM_TYPE)->setDeliveryInformation(new DeliveryInformation(1, 0, false));
        $scope = new CartRuleScope(
            CartRuleFixture::createCart(new LineItemCollection([$lineItem])),
            static::createStub(SalesChannelContext::class),
        );

        static::assertTrue($rule->match($scope));
    }

    private function createLineItemWithLength(?float $length): LineItem
    {
        return CartRuleFixture::createLineItemWithDeliveryInfo(false, 1, 50.0, null, null, $length);
    }
}
