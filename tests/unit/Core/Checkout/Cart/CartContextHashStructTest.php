<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\CartContextHashStruct;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CartContextHashStruct::class)]
class CartContextHashStructTest extends TestCase
{
    public function testLineItemsAndDeliveriesDefaultToEmptyArray(): void
    {
        $struct = new CartContextHashStruct();

        static::assertSame([], $struct->getLineItems());
        static::assertSame([], $struct->getDeliveries());
    }

    public function testAddLineItem(): void
    {
        $struct = new CartContextHashStruct();
        $struct->addLineItem('foo', ['quantity' => 1]);

        static::assertSame(['foo' => ['quantity' => 1]], $struct->getLineItems());
    }
}
