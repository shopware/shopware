<?php declare(strict_types=1);

namespace Shopware\Storefront\Checkout\TestOrder;

use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The {@see CheckoutTestMode::MARKER_COOKIE} of a storefront test session: a plain session cookie that storefront
 * JavaScript reads to show the test session bar on cached pages.
 * It is a display hint only, the session mark decides whether an order becomes a test order.
 *
 * @internal
 */
#[Package('checkout')]
final class TestSessionMarkerCookie
{
    public static function set(Request $request, Response $response): void
    {
        $response->headers->setCookie(Cookie::create(
            CheckoutTestMode::MARKER_COOKIE,
            '1',
            secure: $request->isSecure(),
            httpOnly: false,
            sameSite: Cookie::SAMESITE_LAX,
        ));
    }

    public static function expire(Request $request, Response $response): void
    {
        $response->headers->clearCookie(
            CheckoutTestMode::MARKER_COOKIE,
            secure: $request->isSecure(),
            httpOnly: false,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }
}
