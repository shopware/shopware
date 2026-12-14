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
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionWidthRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemScope;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\MatchAllLineItemsRule;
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
#[CoversClass(LineItemDimensionWidthRule::class)]
#[Group('rules')]
class LineItemDimensionWidthRuleTest extends TestCase
{
    private LineItemDimensionWidthRule $rule;

    protected function setUp(): void
    {
        $this->rule = new LineItemDimensionWidthRule();
    }

    public function testGetName(): void
    {
        static::assertSame('cartLineItemDimensionWidth', $this->rule->getName());
    }

    public function testGetConstraints(): void
    {
        $ruleConstraints = $this->rule->getConstraints();

        static::assertArrayHasKey('amount', $ruleConstraints, 'Rule Constraint amount is not defined');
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

        $lineItem = self::createLineItemWithWidth($lineItemAmount);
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
        yield 'match / operator equals / same width' => [Rule::OPERATOR_EQ, 100, 100, true];
        yield 'no match / operator equals / different width' => [Rule::OPERATOR_EQ, 200, 100, false];
        yield 'no match / operator equals / without delivery info' => [Rule::OPERATOR_EQ, 200, 100, false, true];
        // OPERATOR_NEQ
        yield 'no match / operator not equals / same width' => [Rule::OPERATOR_NEQ, 100, 100, false];
        yield 'match / operator not equals / different width' => [Rule::OPERATOR_NEQ, 200, 100, true];
        // OPERATOR_GT
        yield 'no match / operator greater than / lower width' => [Rule::OPERATOR_GT, 100, 50, false];
        yield 'no match / operator greater than / same width' => [Rule::OPERATOR_GT, 100, 100, false];
        yield 'match / operator greater than / higher width' => [Rule::OPERATOR_GT, 100, 200, true];
        // OPERATOR_GTE
        yield 'no match / operator greater than equals / lower width' => [Rule::OPERATOR_GTE, 100, 50, false];
        yield 'match / operator greater than equals / same width' => [Rule::OPERATOR_GTE, 100, 100, true];
        yield 'match / operator greater than equals / higher width' => [Rule::OPERATOR_GTE, 100, 200, true];
        // OPERATOR_LT
        yield 'match / operator lower than / lower width' => [Rule::OPERATOR_LT, 100, 50, true];
        yield 'no match / operator lower than / same width' => [Rule::OPERATOR_LT, 100, 100, false];
        yield 'no match / operator lower than / higher width' => [Rule::OPERATOR_LT, 100, 200, false];
        // OPERATOR_LTE
        yield 'match / operator lower than equals / lower width' => [Rule::OPERATOR_LTE, 100, 50, true];
        yield 'match / operator lower than equals / same width' => [Rule::OPERATOR_LTE, 100, 100, true];
        yield 'no match / operator lower than equals / higher width' => [Rule::OPERATOR_LTE, 100, 200, false];
        // OPERATOR_EMPTY
        yield 'match / operator empty / null width' => [Rule::OPERATOR_EMPTY, 100, null, true];
        yield 'no match / operator empty / width' => [Rule::OPERATOR_EMPTY, 100, 200, false];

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
        ?float $containerLineItemWidth = null
    ): void {
        $this->rule->assign([
            'amount' => $amount,
            'operator' => $operator,
        ]);

        $lineItem1 = self::createLineItemWithWidth($lineItemAmount1);
        if ($lineItem1WithoutDeliveryInfo) {
            $lineItem1 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItem2 = self::createLineItemWithWidth($lineItemAmount2);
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
        ?float $containerLineItemWidth = null
    ): void {
        $this->rule->assign([
            'amount' => $amount,
            'operator' => $operator,
        ]);

        $lineItem1 = self::createLineItemWithWidth($lineItemAmount1);
        if ($lineItem1WithoutDeliveryInfo) {
            $lineItem1 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItem2 = self::createLineItemWithWidth($lineItemAmount2);
        if ($lineItem2WithoutDeliveryInfo) {
            $lineItem2 = CartRuleFixture::createDigitalProductLineItem();
        }

        $lineItemCollection = new LineItemCollection([
            $lineItem1,
            $lineItem2,
        ]);

        $containerLineItem = CartRuleFixture::createLineItem();
        if ($containerLineItemWidth !== null) {
            $containerLineItem = self::createLineItemWithWidth($containerLineItemWidth);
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
        yield 'match / operator equals / same width' => [
            'operator' => Rule::OPERATOR_EQ,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 200,
            'expected' => true,
        ];
        yield 'no match / operator equals / different width' => [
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
        yield 'no match / operator not equals / same width' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 100,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => false,
            'containerLineItemWidth' => 100,
        ];
        yield 'match / operator not equals / different width' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 200,
            'expected' => true,
        ];
        yield 'match / operator not equals / different width 2' => [
            'operator' => Rule::OPERATOR_NEQ,
            'amount' => 200,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 300,
            'expected' => true,
        ];
        // OPERATOR_GT
        yield 'no match / operator greater than / lower width' => [
            'operator' => Rule::OPERATOR_GT,
            'amount' => 100,
            'lineItemAmount1' => 50,
            'lineItemAmount2' => 70,
            'expected' => false,
        ];
        yield 'no match / operator greater than / same width' => [
            'operator' => Rule::OPERATOR_GT,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 70,
            'expected' => false,
        ];
        yield 'match / operator greater than / higher width' => [
            'operator' => Rule::OPERATOR_GT,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 70,
            'expected' => true,
        ];
        // OPERATOR_GTE
        yield 'no match / operator greater than equals / lower width' => [
            'operator' => Rule::OPERATOR_GTE,
            'amount' => 100,
            'lineItemAmount1' => 50,
            'lineItemAmount2' => 70,
            'expected' => false,
        ];
        yield 'match / operator greater than equals / same width' => [
            'operator' => Rule::OPERATOR_GTE,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 70,
            'expected' => true,
        ];
        yield 'match / operator greater than equals / higher width' => [
            'operator' => Rule::OPERATOR_GTE,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 70,
            'expected' => true,
        ];
        // OPERATOR_LT
        yield 'match / operator lower than / lower width' => [
            'operator' => Rule::OPERATOR_LT,
            'amount' => 100,
            'lineItemAmount1' => 50,
            'lineItemAmount2' => 120,
            'expected' => true,
        ];
        yield 'no match / operator lower than / same width' => [
            'operator' => Rule::OPERATOR_LT,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 120,
            'expected' => false,
        ];
        yield 'no match / operator lower than / higher width' => [
            'operator' => Rule::OPERATOR_LT,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 120,
            'expected' => false,
        ];
        // OPERATOR_LTE
        yield 'match / operator lower than equals / lower width' => [
            'operator' => Rule::OPERATOR_LTE,
            'amount' => 100,
            'lineItemAmount1' => 50,
            'lineItemAmount2' => 120,
            'expected' => true,
        ];
        yield 'match / operator lower than equals / same width' => [
            'operator' => Rule::OPERATOR_LTE,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => 120,
            'expected' => true,
        ];
        yield 'no match / operator lower than equals / higher width' => [
            'operator' => Rule::OPERATOR_LTE,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 120,
            'expected' => false,
        ];
        // OPERATOR_EMPTY
        yield 'match / operator empty / lower width' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 100,
            'lineItemAmount1' => null,
            'lineItemAmount2' => 120,
            'expected' => true,
        ];
        yield 'match / operator empty / same width' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 100,
            'lineItemAmount1' => 100,
            'lineItemAmount2' => null,
            'expected' => true,
        ];
        yield 'no match / operator empty / higher width' => [
            'operator' => Rule::OPERATOR_EMPTY,
            'amount' => 100,
            'lineItemAmount1' => 200,
            'lineItemAmount2' => 120,
            'expected' => false,
            'lineItem1WithoutDeliveryInfo' => false,
            'lineItem2WithoutDeliveryInfo' => false,
            'containerLineItemWidth' => 200,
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

    /**
     * @param array<LineItem> $lineItems
     */
    #[DataProvider('getDataWithMatchAllLineItemsRule')]
    public function testIfMatchesWithMatchAllLineItemsRule(
        array $lineItems,
        string $operator,
        bool $expected
    ): void {
        $this->rule->assign([
            'operator' => $operator,
            'amount' => 100,
        ]);
        $allLineItemsRule = new MatchAllLineItemsRule([], null, ['product']);
        $allLineItemsRule->addRule($this->rule);

        $lineItemCollection = new LineItemCollection($lineItems);

        $cart = CartRuleFixture::createCart($lineItemCollection);

        $match = $allLineItemsRule->match(new CartRuleScope(
            $cart,
            static::createStub(SalesChannelContext::class)
        ));

        static::assertSame($expected, $match);
    }

    /**
     * @return \Traversable<string, array<string|bool|array<LineItem>>>
     */
    public static function getDataWithMatchAllLineItemsRule(): \Traversable
    {
        yield 'only matching products / equals / match' => [
            [
                self::createLineItemWithWidth(100),
                self::createLineItemWithWidth(100),
            ],
            MatchAllLineItemsRule::OPERATOR_EQ, true,
        ];

        yield 'only matching products / not equals / no match' => [
            [
                self::createLineItemWithWidth(100),
                self::createLineItemWithWidth(100),
            ],
            MatchAllLineItemsRule::OPERATOR_NEQ, false,
        ];

        yield 'only one matching product / equals / match' => [
            [
                self::createLineItemWithWidth(100),
            ],
            MatchAllLineItemsRule::OPERATOR_EQ, true,
        ];

        yield 'only one matching product / not equals / no match' => [
            [
                self::createLineItemWithWidth(100),
            ],
            MatchAllLineItemsRule::OPERATOR_NEQ, false,
        ];

        yield 'matching and not matching products / equals / not match' => [
            [
                self::createLineItemWithWidth(100),
                self::createLineItemWithWidth(100),
                self::createLineItemWithWidth(500),
            ],
            MatchAllLineItemsRule::OPERATOR_EQ, false,
        ];

        yield 'matching and not matching products / not equals / not match' => [
            [
                self::createLineItemWithWidth(100),
                self::createLineItemWithWidth(100),
                self::createLineItemWithWidth(500),
            ],
            MatchAllLineItemsRule::OPERATOR_NEQ, false,
        ];

        yield 'matching products and one promotion / equals / match' => [
            [
                self::createLineItemWithWidth(100),
                self::createLineItemWithWidth(100),
                CartRuleFixture::createLineItem(LineItem::PROMOTION_LINE_ITEM_TYPE, 1, 'PROMO')->setPayloadValue('promotionId', 'A'),
            ],
            MatchAllLineItemsRule::OPERATOR_EQ, true,
        ];
    }

    public function testConstraints(): void
    {
        $expectedOperators = [
            Rule::OPERATOR_EQ,
            Rule::OPERATOR_LTE,
            Rule::OPERATOR_GTE,
            Rule::OPERATOR_NEQ,
            Rule::OPERATOR_GT,
            Rule::OPERATOR_LT,
            Rule::OPERATOR_EMPTY,
        ];

        $ruleConstraints = $this->rule->getConstraints();

        static::assertArrayHasKey('operator', $ruleConstraints, 'Constraint operator not found in Rule');
        $operators = $ruleConstraints['operator'];
        static::assertEquals(new NotBlank(), $operators[0]);
        static::assertEquals(new Choice(choices: $expectedOperators), $operators[1]);

        $this->rule->assign(['operator' => Rule::OPERATOR_EQ]);
        static::assertArrayHasKey('amount', $ruleConstraints, 'Constraint amount not found in Rule');
        $amount = $ruleConstraints['amount'];
        static::assertEquals(new NotBlank(), $amount[0]);
        static::assertEquals(new AtLeastOneOf([new Type('float'), new Type('int')]), $amount[1]);
    }

    public function testMatchWithUnsupportedScopeShouldReturnFalse(): void
    {
        $scope = new TestRuleScope(static::createStub(SalesChannelContext::class));

        $lineItemDimensionWidthRule = new LineItemDimensionWidthRule();

        static::assertFalse($lineItemDimensionWidthRule->match($scope));
    }

    public function testGetConstraintsWithEmptyOperator(): void
    {
        $lineItemDimensionWidthRule = new LineItemDimensionWidthRule(Rule::OPERATOR_EMPTY);

        $result = $lineItemDimensionWidthRule->getConstraints();

        static::assertInstanceOf(NotBlank::class, $result['operator'][0]);
        static::assertInstanceOf(Choice::class, $result['operator'][1]);
        static::assertIsArray($result['operator'][1]->choices);
        static::assertContains(Rule::OPERATOR_EMPTY, $result['operator'][1]->choices);
    }

    public function testGetConfig(): void
    {
        $lineItemDimensionWidthRule = new LineItemDimensionWidthRule();

        $result = $lineItemDimensionWidthRule->getConfig();

        $expectedOperators = RuleConfig::OPERATOR_SET_NUMBER;
        $expectedOperators[] = Rule::OPERATOR_EMPTY;

        static::assertSame($expectedOperators, $result->getData()['operatorSet']['operators']);
        static::assertSame(RuleConfig::UNIT_DIMENSION, $result->getData()['fields']['amount']['config']['unit']);
        static::assertSame('amount', $result->getData()['fields']['amount']['name']);
    }

    #[DataProviderExternal(CartRuleFixture::class, 'lineItemWithoutProductDataProvider')]
    public function testLineItemWithoutProductData(string $type, bool $lineItemScope, bool $expected): void
    {
        $rule = new LineItemDimensionWidthRule(Rule::OPERATOR_NEQ, 5.0);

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
        $rule = new LineItemDimensionWidthRule(Rule::OPERATOR_EQ, 5.0);
        $lineItem = CartRuleFixture::createLineItem($type)->setDeliveryInformation(CartRuleFixture::createLineItemWithDeliveryInfo(false, 1, 50.0, null, 5.0, null)->getDeliveryInformation());
        $context = static::createStub(SalesChannelContext::class);

        $scope = $lineItemScope
            ? new LineItemScope($lineItem, $context)
            : new CartRuleScope(CartRuleFixture::createCart(new LineItemCollection([$lineItem])), $context);

        static::assertTrue($rule->match($scope));
    }

    public function testCustomLineItemWithDeliveryInformationIsEvaluatedInCart(): void
    {
        $rule = new LineItemDimensionWidthRule(Rule::OPERATOR_NEQ, 5.0);
        $lineItem = CartRuleFixture::createLineItem(LineItem::CUSTOM_LINE_ITEM_TYPE)->setDeliveryInformation(new DeliveryInformation(1, 0, false));
        $scope = new CartRuleScope(
            CartRuleFixture::createCart(new LineItemCollection([$lineItem])),
            static::createStub(SalesChannelContext::class),
        );

        static::assertTrue($rule->match($scope));
    }

    private static function createLineItemWithWidth(?float $width): LineItem
    {
        return CartRuleFixture::createLineItemWithDeliveryInfo(false, 1, 50.0, null, $width);
    }
}
