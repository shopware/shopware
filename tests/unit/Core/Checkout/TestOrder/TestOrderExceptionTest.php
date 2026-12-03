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
    public function testInvalidTestSessionToken(): void
    {
        $previous = new \RuntimeException('Token expired');

        $exception = TestOrderException::invalidTestSessionToken($previous);

        static::assertSame(Response::HTTP_UNAUTHORIZED, $exception->getStatusCode());
        static::assertSame(TestOrderException::TEST_SESSION_TOKEN_INVALID, $exception->getErrorCode());
        static::assertSame('The test session token is invalid or has expired. Request a new one to continue the test session.', $exception->getMessage());
        static::assertSame($previous, $exception->getPrevious());
    }

    public function testTestSessionSalesChannelNotFound(): void
    {
        $exception = TestOrderException::testSessionSalesChannelNotFound('sales-channel-id');

        static::assertSame(Response::HTTP_NOT_FOUND, $exception->getStatusCode());
        static::assertSame(TestOrderException::TEST_SESSION_SALES_CHANNEL_NOT_FOUND, $exception->getErrorCode());
        static::assertSame('The sales channel "sales-channel-id" was not found.', $exception->getMessage());
        static::assertSame(['salesChannelId' => 'sales-channel-id'], $exception->getParameters());
    }

    public function testTestSessionSalesChannelWithoutCheckout(): void
    {
        $exception = TestOrderException::testSessionSalesChannelWithoutCheckout('sales-channel-id');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(TestOrderException::TEST_SESSION_SALES_CHANNEL_WITHOUT_CHECKOUT, $exception->getErrorCode());
        static::assertSame('The sales channel "sales-channel-id" has no checkout, so it gets no test session. Only Storefront and Headless sales channels do.', $exception->getMessage());
        static::assertSame(['salesChannelId' => 'sales-channel-id'], $exception->getParameters());
    }

    public function testInvalidTestSessionTtl(): void
    {
        $previous = new \RuntimeException('Unknown or bad format');

        $exception = TestOrderException::invalidTestSessionTtl('15 minutes', $previous);

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
        static::assertSame(TestOrderException::TEST_SESSION_TTL_INVALID, $exception->getErrorCode());
        static::assertSame('The test session token lifetime "15 minutes" is not a positive ISO 8601 duration, e.g. "PT15M".', $exception->getMessage());
        static::assertSame(['ttl' => '15 minutes'], $exception->getParameters());
        static::assertSame($previous, $exception->getPrevious());
    }

    public function testTestOrderWithoutOrderNumber(): void
    {
        $exception = TestOrderException::testOrderWithoutOrderNumber('order-id');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(TestOrderException::TEST_ORDER_MISSING_ORDER_NUMBER, $exception->getErrorCode());
        static::assertSame('The test order "order-id" has no order number to derive its document numbers from.', $exception->getMessage());
        static::assertSame(['orderId' => 'order-id'], $exception->getParameters());
    }
}
