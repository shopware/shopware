<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Flow\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Flow\Rule\FlowRuleScope;
use Shopware\Core\Content\Flow\Rule\OrderIsTestRule;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Tests\Unit\Core\Checkout\Customer\Rule\TestRuleScope;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Type;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(OrderIsTestRule::class)]
#[Group('rules')]
class OrderIsTestRuleTest extends TestCase
{
    public function testGetName(): void
    {
        static::assertSame('orderIsTest', (new OrderIsTestRule())->getName());
    }

    public function testRuleConfig(): void
    {
        static::assertSame([
            'operatorSet' => null,
            'fields' => [
                'isTest' => [
                    'name' => 'isTest',
                    'type' => 'bool',
                    'config' => [],
                ],
            ],
        ], (new OrderIsTestRule())->getConfig()->getData());
    }

    public function testGetConstraints(): void
    {
        static::assertEquals(
            ['isTest' => [new NotNull(), new Type(type: 'bool')]],
            (new OrderIsTestRule())->getConstraints()
        );
    }

    public function testDoesNotMatchOutsideOfAFlow(): void
    {
        static::assertFalse((new OrderIsTestRule())->match(static::createStub(TestRuleScope::class)));
    }

    #[DataProvider('matchProvider')]
    public function testMatch(bool $isTest, bool $orderIsTest, bool $expected): void
    {
        $order = new OrderEntity();
        $order->setIsTest($orderIsTest);

        $scope = new FlowRuleScope($order, new Cart('test'), static::createStub(SalesChannelContext::class));

        static::assertSame($expected, (new OrderIsTestRule($isTest))->match($scope));
    }

    /**
     * @return iterable<string, array{isTest: bool, orderIsTest: bool, expected: bool}>
     */
    public static function matchProvider(): iterable
    {
        yield 'matches a test order when the condition asks for test orders' => ['isTest' => true, 'orderIsTest' => true, 'expected' => true];
        yield 'does not match a live order when the condition asks for test orders' => ['isTest' => true, 'orderIsTest' => false, 'expected' => false];
        yield 'matches a live order when the condition asks for live orders' => ['isTest' => false, 'orderIsTest' => false, 'expected' => true];
        yield 'does not match a test order when the condition asks for live orders' => ['isTest' => false, 'orderIsTest' => true, 'expected' => false];
    }
}
