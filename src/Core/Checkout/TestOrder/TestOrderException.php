<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('checkout')]
class TestOrderException extends HttpException
{
    final public const TEST_SESSION_TOKEN_INVALID = 'CHECKOUT__TEST_SESSION_TOKEN_INVALID';

    final public const TEST_SESSION_TTL_INVALID = 'CHECKOUT__TEST_SESSION_TTL_INVALID';

    final public const TEST_SESSION_SALES_CHANNEL_NOT_FOUND = 'CHECKOUT__TEST_SESSION_SALES_CHANNEL_NOT_FOUND';

    final public const TEST_SESSION_SALES_CHANNEL_WITHOUT_CHECKOUT = 'CHECKOUT__TEST_SESSION_SALES_CHANNEL_WITHOUT_CHECKOUT';

    final public const TEST_ORDER_MISSING_ORDER_NUMBER = 'CHECKOUT__TEST_ORDER_MISSING_ORDER_NUMBER';

    public static function invalidTestSessionToken(?\Throwable $previous = null): self
    {
        return new self(
            Response::HTTP_UNAUTHORIZED,
            self::TEST_SESSION_TOKEN_INVALID,
            'The test session token is invalid or has expired. Request a new one to continue the test session.',
            [],
            $previous,
        );
    }

    public static function testSessionSalesChannelNotFound(string $salesChannelId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::TEST_SESSION_SALES_CHANNEL_NOT_FOUND,
            'The sales channel "{{ salesChannelId }}" was not found.',
            ['salesChannelId' => $salesChannelId],
        );
    }

    public static function testSessionSalesChannelWithoutCheckout(string $salesChannelId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::TEST_SESSION_SALES_CHANNEL_WITHOUT_CHECKOUT,
            'The sales channel "{{ salesChannelId }}" has no checkout, so it gets no test session. Only Storefront and Headless sales channels do.',
            ['salesChannelId' => $salesChannelId],
        );
    }

    public static function invalidTestSessionTtl(string $ttl, ?\Throwable $previous = null): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::TEST_SESSION_TTL_INVALID,
            'The test session token lifetime "{{ ttl }}" is not a positive ISO 8601 duration, e.g. "PT15M".',
            ['ttl' => $ttl],
            $previous,
        );
    }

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
