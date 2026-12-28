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
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionLongestAndShortestRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemScope;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Rule\RuleConfig;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Checkout\CartRuleFixture;
use Shopware\Tests\Unit\Core\Checkout\Customer\Rule\TestRuleScope;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(LineItemDimensionLongestAndShortestRule::class)]
#[Group('rules')]
class LineItemDimensionLongestAndShortestRuleTest extends TestCase
{
    private LineItemDimensionLongestAndShortestRule $rule;

    protected function setUp(): void
    {
        $this->rule = new LineItemDimensionLongestAndShortestRule();
    }

    public function testGetName(): void
    {
        static::assertSame('cartLineItemDimensionLongestAndShortest', $this->rule->getName());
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
        ?float $longestAndShortest,
        float $lineItemHeight,
        float $lineItemWidth,
        float $lineItemLength,
        bool $expected,
        bool $lineItemWithoutDeliveryInfo = false
    ): void {
        $this->rule->assign([
            'amount' => $longestAndShortest,
            'operator' => $operator,
        ]);

        $lineItem = $this->createLineItemWithLongestAndShortest($lineItemHeight, $lineItemWidth, $lineItemLength);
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
        yield 'match / operator equals / same longest and shortest' => [Rule::OPERATOR_EQ, 100, 20, 50, 80, true];
        yield 'no match / operator equals / different longest and shortest' => [Rule::OPERATOR_EQ, 200, 20, 50, 80, false];
        yield 'no match / operator equals / without delivery info' => [Rule::OPERATOR_EQ, 200, 20, 50, 80, false, true];
        // OPERATOR_NEQ
        yield 'no match / operator not equals / same longest and shortest' => [Rule::OPERATOR_NEQ, 100, 20, 50, 80, false];
        yield 'match / operator not equals / different longest and shortest' => [Rule::OPERATOR_NEQ, 200, 20, 50, 80, true];
        // OPERATOR_GT
        yield 'no match / operator greater than / lower longest and shortest' => [Rule::OPERATOR_GT, 100, 20, 50, 30, false];
        yield 'no match / operator greater than / same longest and shortest' => [Rule::OPERATOR_GT, 100, 20, 50, 80, false];
        yield 'match / operator greater than / higher longest and shortest' => [Rule::OPERATOR_GT, 100, 20, 50, 180, true];
        // OPERATOR_GTE
        yield 'no match / operator greater than equals / lower longest and shortest' => [Rule::OPERATOR_GTE, 100, 20, 50, 30, false];
        yield 'match / operator greater than equals / same longest and shortest' => [Rule::OPERATOR_GTE, 100, 20, 50, 80, true];
        yield 'match / operator greater than equals / higher longest and shortest' => [Rule::OPERATOR_GTE, 100, 20, 50, 180, true];
        // OPERATOR_LT
        yield 'match / operator lower than / lower longest and shortest' => [Rule::OPERATOR_LT, 100, 20, 50, 30, true];
        yield 'no match / operator lower than / same longest and shortest' => [Rule::OPERATOR_LT, 100, 20, 50, 80, false];
        yield 'no match / operator lower than / higher longest and shortest' => [Rule::OPERATOR_LT, 100, 20, 50, 180, false];
        // OPERATOR_LTE
        yield 'match / operator lower than equals / lower longest and shortest' => [Rule::OPERATOR_LTE, 100, 20, 50, 30, true];
        yield 'match / operator lower than equals / same longest and shortest' => [Rule::OPERATOR_LTE, 100, 20, 50, 80, true];
        yield 'no match / operator lower than equals / higher longest and shortest' => [Rule::OPERATOR_LTE, 100, 20, 50, 180, false];

        yield 'match / operator not equals / without delivery info' => [Rule::OPERATOR_NEQ, 200, 1, 1, 1, true, true];
        yield 'match / operator empty / without delivery info' => [Rule::OPERATOR_EMPTY, null, 1, 1, 1, true, true];
    }

    #[DataProvider('getCartRuleScopeTestData')]
    public function testIfMatchesCorrectWithCartRuleScope(
        string $operator,
        ?float $longestAndShortest,
        float $lineItemHeight1,
        float $lineItemWidth1,
        float $lineItemLength1,
        float $lineItemHeight2,
        float $lineItemWidth2,
        float $lineItemLength2,
        bool $expected,
        bool $lineItem1WithoutDeliveryInfo = false,
        bool $lineItem2WithoutDeliveryInfo = false,
        ?float $containerLineItemHeight = null,
        ?float $containerLineItemWidth = null,
        ?float $containerLineItemLength = null
    ): void {
        $this->rule->assign([
            'amount' => $longestAndShortest,
            'operator' => $operator,
        ]);

        $lineItem1 = $this->createLineItemWithLongestAndShortest($lineItemHeight1, $lineItemWidth1, $lineItemLength1);
        if ($lineItem1WithoutDeliveryInfo) {
            $lineItem1 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItem2 = $this->createLineItemWithLongestAndShortest($lineItemHeight2, $lineItemWidth2, $lineItemLength2);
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
        ?float $longestAndShortest,
        float $lineItemHeight1,
        float $lineItemWidth1,
        float $lineItemLength1,
        float $lineItemHeight2,
        float $lineItemWidth2,
        float $lineItemLength2,
        bool $expected,
        bool $lineItem1WithoutDeliveryInfo = false,
        bool $lineItem2WithoutDeliveryInfo = false,
        ?float $containerLineItemHeight = null,
        ?float $containerLineItemWidth = null,
        ?float $containerLineItemLength = null
    ): void {
        $this->rule->assign([
            'amount' => $longestAndShortest,
            'operator' => $operator,
        ]);

        $lineItem1 = $this->createLineItemWithLongestAndShortest($lineItemHeight1, $lineItemWidth1, $lineItemLength1);
        if ($lineItem1WithoutDeliveryInfo) {
            $lineItem1 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItem2 = $this->createLineItemWithLongestAndShortest($lineItemHeight2, $lineItemWidth2, $lineItemLength2);
        if ($lineItem2WithoutDeliveryInfo) {
            $lineItem2 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItemCollection = new LineItemCollection([
            $lineItem1,
            $lineItem2,
        ]);
        $containerLineItem = CartRuleFixture::createLineItem();
        if ($containerLineItemHeight !== null && $containerLineItemWidth !== null && $containerLineItemLength !== null) {
            $containerLineItem = $this->createLineItemWithLongestAndShortest($containerLineItemHeight, $containerLineItemWidth, $containerLineItemLength);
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
        yield 'match / operator equals / same longest and shortest' => [
            'operator' => Rule::OPERATOR_EQ,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 180,
            'expected' => true,
        ];
        yield 'no match / operator equals / different longest and shortest' => [
            'operator' => Rule::OPERATOR_EQ,
            'longestAndShortest' => 200,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 280,
            'expected' => false,
        ];
        yield 'no match / operator equals / item 1 without delivery info' => [
            'operator' => Rule::OPERATOR_EQ,
            'longestAndShortest' => 200,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 280,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => true,
        ];
        yield 'no match / operator equals / item 2 without delivery info' => [
            'operator' => Rule::OPERATOR_EQ,
            'longestAndShortest' => 200,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 280,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
        yield 'no match / operator equals / item 1 and 2 without delivery info' => [
            'operator' => Rule::OPERATOR_EQ,
            'longestAndShortest' => 200,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 280,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => true,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
        // OPERATOR_NEQ
        yield 'no match / operator not equals / same longest and shortest' => [
            'operator' => Rule::OPERATOR_NEQ,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 80,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => false,
            'containerLineItemHeight' => 20,
            'containerLineItemWidth' => 50,
            'containerLineItemLength' => 80,
        ];
        yield 'match / operator not equals / different longest and shortest' => [
            'operator' => Rule::OPERATOR_NEQ,
            'longestAndShortest' => 200,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 180,
            'expected' => true,
        ];
        yield 'match / operator not equals / different longest and shortest 2' => [
            'operator' => Rule::OPERATOR_NEQ,
            'longestAndShortest' => 200,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 280,
            'expected' => true,
        ];
        // OPERATOR_GT
        yield 'no match / operator greater than / lower longest and shortest' => [
            'operator' => Rule::OPERATOR_GT,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 30,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 50,
            'expected' => false,
        ];
        yield 'no match / operator greater than / same longest and shortest' => [
            'operator' => Rule::OPERATOR_GT,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 50,
            'expected' => false,
        ];
        yield 'match / operator greater than / higher longest and shortest' => [
            'operator' => Rule::OPERATOR_GT,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 180,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 50,
            'expected' => true,
        ];
        // OPERATOR_GTE
        yield 'no match / operator greater than equals / lower longest and shortest' => [
            'operator' => Rule::OPERATOR_GTE,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 30,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 50,
            'expected' => false,
        ];
        yield 'match / operator greater than equals / same longest and shortest' => [
            'operator' => Rule::OPERATOR_GTE,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 50,
            'expected' => true,
        ];
        yield 'match / operator greater than equals / higher longest and shortest' => [
            'operator' => Rule::OPERATOR_GTE,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 180,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 50,
            'expected' => true,
        ];
        // OPERATOR_LT
        yield 'match / operator lower than / lower longest and shortest' => [
            'operator' => Rule::OPERATOR_LT,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 30,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 100,
            'expected' => true,
        ];
        yield 'no match / operator lower than / same longest and shortest' => [
            'operator' => Rule::OPERATOR_LT,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 100,
            'expected' => false,
        ];
        yield 'no match / operator lower than / higher longest and shortest' => [
            'operator' => Rule::OPERATOR_LT,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 180,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 100,
            'expected' => false,
        ];
        // OPERATOR_LTE
        yield 'match / operator lower than equals / lower longest and shortest' => [
            'operator' => Rule::OPERATOR_LTE,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 30,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 100,
            'expected' => true,
        ];
        yield 'match / operator lower than equals / same longest and shortest' => [
            'operator' => Rule::OPERATOR_LTE,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 100,
            'expected' => true,
        ];
        yield 'no match / operator lower than equals / higher longest and shortest' => [
            'operator' => Rule::OPERATOR_LTE,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 180,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 100,
            'expected' => false,
        ];

        yield 'match / operator not equals / item 1 and 2 without delivery info' => [
            'operator' => Rule::OPERATOR_NEQ,
            'longestAndShortest' => 200,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 280,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => true,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
        yield 'match / operator not equals / item 1 without delivery info' => [
            'operator' => Rule::OPERATOR_NEQ,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 80,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => true,
        ];
        yield 'match / operator not equals / item 2 without delivery info' => [
            'operator' => Rule::OPERATOR_NEQ,
            'longestAndShortest' => 100,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 80,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => true,
        ];

        yield 'match / operator empty / item 1 and 2 without delivery info' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'longestAndShortest' => null,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 280,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => true,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
        yield 'match / operator empty / item 1 without delivery info' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'longestAndShortest' => null,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 80,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => true,
        ];
        yield 'match / operator empty / item 2 without delivery info' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'longestAndShortest' => null,
            'lineItemHeight1' => 20,
            'lineItemWidth1' => 50,
            'lineItemLength1' => 80,
            'lineItemHeight2' => 20,
            'lineItemWidth2' => 50,
            'lineItemLength2' => 80,
            'expected' => true,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => true,
        ];
    }

    public function testMatchWithUnsupportedScopeShouldReturnFalse(): void
    {
        $scope = new TestRuleScope(static::createStub(SalesChannelContext::class));

        $lineItemDimensionLongestAndShortestRule = new LineItemDimensionLongestAndShortestRule();

        static::assertFalse($lineItemDimensionLongestAndShortestRule->match($scope));
    }

    public function testGetConfig(): void
    {
        $lineItemDimensionLongestAndShortestRule = new LineItemDimensionLongestAndShortestRule();
        $result = $lineItemDimensionLongestAndShortestRule->getConfig();

        $expectedOperatorSet = array_merge(RuleConfig::OPERATOR_SET_NUMBER, [Rule::OPERATOR_EMPTY]);

        static::assertSame($expectedOperatorSet, $result->getData()['operatorSet']['operators']);
        static::assertSame(RuleConfig::UNIT_DIMENSION, $result->getData()['fields']['amount']['config']['unit']);
    }

    #[DataProvider('getIncompleteDimensionsTestData')]
    public function testMatchWithIncompleteDimensionsIsTreatedAsMissingLongestAndShortest(string $operator, bool $expected): void
    {
        // Only height is set; width/length are missing, so getShortestDimension() returns 0
        // and the rule falls back to isNegativeOperator() semantics.
        $lineItem = CartRuleFixture::createLineItemWithDeliveryInfo(false, 1, 50.0, 500.0, null, null);
        $context = static::createStub(SalesChannelContext::class);

        $rule = new LineItemDimensionLongestAndShortestRule($operator, 0.0);

        static::assertSame($expected, $rule->match(new LineItemScope($lineItem, $context)));
    }

    /**
     * @return \Traversable<string, array{0: string, 1: bool}>
     */
    public static function getIncompleteDimensionsTestData(): \Traversable
    {
        yield 'operator equals does not match' => [Rule::OPERATOR_EQ, false];
        yield 'operator greater than does not match' => [Rule::OPERATOR_GT, false];
        yield 'operator not equals matches' => [Rule::OPERATOR_NEQ, true];
        yield 'operator empty matches' => [Rule::OPERATOR_EMPTY, true];
    }

    #[DataProviderExternal(CartRuleFixture::class, 'lineItemWithoutProductDataProvider')]
    public function testLineItemWithoutProductData(string $type, bool $lineItemScope, bool $expected): void
    {
        $rule = new LineItemDimensionLongestAndShortestRule(Rule::OPERATOR_NEQ, 5.0);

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
        $rule = new LineItemDimensionLongestAndShortestRule(Rule::OPERATOR_EQ, 100.0);
        $lineItem = CartRuleFixture::createLineItem($type)->setDeliveryInformation(
            CartRuleFixture::createLineItemWithDeliveryInfo(false, 1, 50.0, 20.0, 50.0, 80.0)->getDeliveryInformation()
        );
        $context = static::createStub(SalesChannelContext::class);

        $scope = $lineItemScope
            ? new LineItemScope($lineItem, $context)
            : new CartRuleScope(CartRuleFixture::createCart(new LineItemCollection([$lineItem])), $context);

        static::assertTrue($rule->match($scope));
    }

    public function testCustomLineItemWithDeliveryInformationIsEvaluatedInCart(): void
    {
        $rule = new LineItemDimensionLongestAndShortestRule(Rule::OPERATOR_NEQ, 5.0);
        $lineItem = CartRuleFixture::createLineItem(LineItem::CUSTOM_LINE_ITEM_TYPE)->setDeliveryInformation(new DeliveryInformation(1, 0, false));
        $scope = new CartRuleScope(
            CartRuleFixture::createCart(new LineItemCollection([$lineItem])),
            static::createStub(SalesChannelContext::class),
        );

        static::assertTrue($rule->match($scope));
    }

    private function createLineItemWithLongestAndShortest(float $lineItemHeight, float $lineItemWidth, float $lineItemLength): LineItem
    {
        return CartRuleFixture::createLineItemWithDeliveryInfo(false, 1, 50, $lineItemHeight, $lineItemWidth, $lineItemLength);
    }
}
