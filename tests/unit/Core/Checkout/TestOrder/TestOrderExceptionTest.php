<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\TestOrder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestOrderException::class)]
class TestOrderExceptionTest extends TestCase
{
    public function testTestOrderWithoutOrderNumber(): void
    {
        $exception = TestOrderException::testOrderWithoutOrderNumber('order-id');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(TestOrderException::TEST_ORDER_MISSING_ORDER_NUMBER, $exception->getErrorCode());
        static::assertSame('The test order "order-id" has no order number to derive its document numbers from.', $exception->getMessage());
        static::assertSame(['orderId' => 'order-id'], $exception->getParameters());
    }
}
