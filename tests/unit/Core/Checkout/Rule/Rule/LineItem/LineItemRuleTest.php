<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Rule\Rule\LineItem;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Rule\CartRuleScope;
use Shopware\Core\Checkout\Cart\Rule\LineItemRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemScope;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(LineItemRule::class)]
class LineItemRuleTest extends TestCase
{
    public function testRuleMatch(): void
    {
        $rule = (new LineItemRule())
            ->assign(['identifiers' => ['A']]);

        $context = static::createStub(SalesChannelContext::class);

        $lineItem = new LineItem('A', 'product', 'A');

        static::assertTrue(
            $rule->match(new LineItemScope($lineItem, $context))
        );

        $cart = new Cart('test');
        $cart->add($lineItem);

        static::assertTrue(
            $rule->match(new CartRuleScope($cart, $context))
        );
    }

    public function testRuleNotMatch(): void
    {
        $rule = (new LineItemRule())
            ->assign(['identifiers' => ['A']]);

        $context = static::createStub(SalesChannelContext::class);

        $lineItem = new LineItem('A', 'product', 'B');

        static::assertFalse(
            $rule->match(new LineItemScope($lineItem, $context))
        );

        $cart = new Cart('test');
        $cart->add($lineItem);

        static::assertFalse(
            $rule->match(new CartRuleScope($cart, $context))
        );
    }

    /**
     * @param list<string> $identifiers
     */
    #[DataProvider('variantProvider')]
    public function testVariantIsComparedByItsOwnIdAndItsMainProduct(string $operator, array $identifiers, bool $expected): void
    {
        $rule = new LineItemRule($operator, $identifiers);
        $context = static::createStub(SalesChannelContext::class);

        $variant = (new LineItem('A', LineItem::PRODUCT_LINE_ITEM_TYPE, 'variant'))
            ->setPayloadValue('parentId', 'main-product');

        $cart = new Cart('test');
        $cart->add($variant);

        static::assertSame($expected, $rule->match(new LineItemScope($variant, $context)));
        static::assertSame($expected, $rule->match(new CartRuleScope($cart, $context)));
    }

    public function testCartWithExcludedVariantStillMatchesNoneOfByItsOtherItems(): void
    {
        $rule = new LineItemRule(Rule::OPERATOR_NEQ, ['main-product']);

        $variant = (new LineItem('A', LineItem::PRODUCT_LINE_ITEM_TYPE, 'variant'))
            ->setPayloadValue('parentId', 'main-product');

        $cart = new Cart('test');
        $cart->add($variant);
        $cart->add(new LineItem('B', LineItem::PRODUCT_LINE_ITEM_TYPE, 'other'));

        static::assertTrue($rule->match(new CartRuleScope($cart, static::createStub(SalesChannelContext::class))));
    }

    public static function variantProvider(): \Generator
    {
        yield 'is one of matches when the main product is selected' => [Rule::OPERATOR_EQ, ['main-product'], true];
        yield 'is one of matches when the variant is selected' => [Rule::OPERATOR_EQ, ['variant'], true];
        yield 'is one of does not match when only another product is selected' => [Rule::OPERATOR_EQ, ['other'], false];
        yield 'is none of does not match when the main product is selected' => [Rule::OPERATOR_NEQ, ['main-product'], false];
        yield 'is none of does not match when the variant is selected' => [Rule::OPERATOR_NEQ, ['variant'], false];
        yield 'is none of matches when only another product is selected' => [Rule::OPERATOR_NEQ, ['other'], true];
    }
}
