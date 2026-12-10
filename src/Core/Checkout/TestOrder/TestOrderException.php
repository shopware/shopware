<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('checkout')]
class TestOrderException extends HttpException
{
    final public const TEST_ORDER_MISSING_ORDER_NUMBER = 'CHECKOUT__TEST_ORDER_MISSING_ORDER_NUMBER';

    public static function testOrderWithoutOrderNumber(string $orderId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::TEST_ORDER_MISSING_ORDER_NUMBER,
            'The test order "{{ orderId }}" has no order number to derive its document numbers from.',
            ['orderId' => $orderId],
        );
    }
}
