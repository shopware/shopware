<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Checkout\TestOrder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Checkout\TestOrder\TestSessionMarkerCookie;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionMarkerCookie::class)]
class TestSessionMarkerCookieTest extends TestCase
{
    /**
     * Storefront JavaScript reads the cookie on every page until the browser closes.
     */
    #[DataProvider('requestProvider')]
    public function testTheMarkerIsAPlainSessionCookieForTheWholeShop(Request $request, bool $secure): void
    {
        $response = new Response();

        TestSessionMarkerCookie::set($request, $response);

        $cookie = $this->markerCookie($response);
        static::assertSame('1', $cookie->getValue());
        static::assertSame(0, $cookie->getExpiresTime());
        static::assertSame('/', $cookie->getPath());
        static::assertNull($cookie->getDomain());
        static::assertFalse($cookie->isHttpOnly());
        static::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        static::assertSame($secure, $cookie->isSecure());
    }

    #[DataProvider('requestProvider')]
    public function testExpiringRemovesTheMarkerFromTheBrowser(Request $request, bool $secure): void
    {
        $response = new Response();

        TestSessionMarkerCookie::expire($request, $response);

        $cookie = $this->markerCookie($response);
        static::assertTrue($cookie->isCleared());
        static::assertSame('/', $cookie->getPath());
        static::assertNull($cookie->getDomain());
        static::assertSame($secure, $cookie->isSecure());
    }

    public static function requestProvider(): \Generator
    {
        yield 'a secure request gets a secure cookie' => [Request::create('https://shop.test/'), true];
        yield 'a plain request gets a cookie it can send back' => [Request::create('http://shop.test/'), false];
    }

    private function markerCookie(Response $response): Cookie
    {
        $cookies = $response->headers->getCookies();
        static::assertCount(1, $cookies);

        $cookie = current($cookies);
        static::assertInstanceOf(Cookie::class, $cookie);
        static::assertSame(CheckoutTestMode::MARKER_COOKIE, $cookie->getName());

        return $cookie;
    }
}
