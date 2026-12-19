<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Checkout\TestOrder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheResponseSubscriber;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Checkout\TestOrder\TestSessionMarkerCookieSubscriber;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionMarkerCookieSubscriber::class)]
class TestSessionMarkerCookieSubscriberTest extends TestCase
{
    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    private const OTHER_SALES_CHANNEL_ID = '0b1f8a6c2c9b4a5f9d3e7f1a2b3c4d5e';

    /**
     * The mark is read before Symfony's session listener saves the session (-1000),
     * the cookie is set after {@see CacheResponseSubscriber::setResponseCache()} (-1500) made the response cacheable or not.
     */
    public function testReadsTheMarkBeforeTheSessionIsSavedAndSetsTheCookieAfterTheCacheDecision(): void
    {
        static::assertSame(
            [KernelEvents::RESPONSE => [['readSessionMark', -900], ['syncMarkerCookie', -1600]]],
            TestSessionMarkerCookieSubscriber::getSubscribedEvents()
        );
    }

    #[DataProvider('markProvider')]
    public function testTheCookieFollowsTheSessionMarkOnAnUncachedResponse(?string $mark, bool $cookieSent, ?string $expected): void
    {
        $request = $this->storefrontRequest($mark, $cookieSent);

        $response = $this->respond($request, new Response());

        static::assertSame($expected, $this->markerCookieState($response));
        static::assertFalse($request->getSession()->isStarted(), 'the saved session must not be started again');
    }

    public static function markProvider(): \Generator
    {
        yield 'a marked session without the cookie gets it' => [self::SALES_CHANNEL_ID, false, 'set'];
        yield 'a marked session with the cookie keeps it' => [self::SALES_CHANNEL_ID, true, null];
        yield 'an unmarked session with the cookie loses it' => [null, true, 'expired'];
        yield 'an unmarked session without the cookie gets none' => [null, false, null];
        yield 'a session marked for another sales channel loses the cookie' => [self::OTHER_SALES_CHANNEL_ID, true, 'expired'];
        yield 'a session marked for another sales channel gets no cookie' => [self::OTHER_SALES_CHANNEL_ID, false, null];
    }

    #[DataProvider('uncacheableResponseProvider')]
    public function testTheCookieIsSetOnResponsesNoSharedCacheStores(Response $response): void
    {
        $response = $this->respond($this->storefrontRequest(self::SALES_CHANNEL_ID, false), $response);

        static::assertSame('set', $this->markerCookieState($response));
    }

    public static function uncacheableResponseProvider(): \Generator
    {
        yield 'a response without cache headers' => [new Response()];
        yield 'the uncacheable storefront policy' => [new Response(headers: ['Cache-Control' => 'private, no-cache, max-age=0, s-maxage=0'])];
        yield 'a no-store response' => [new Response(headers: ['Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0'])];
    }

    /**
     * A cached page would hand the cookie, or its removal, to every visitor of the page.
     */
    #[DataProvider('cacheableResponseProvider')]
    public function testCacheableResponsesNeverCarryTheCookie(Response $response): void
    {
        $marked = $this->respond($this->storefrontRequest(self::SALES_CHANNEL_ID, false), clone $response);
        $unmarked = $this->respond($this->storefrontRequest(null, true), clone $response);

        static::assertNull($this->markerCookieState($marked));
        static::assertNull($this->markerCookieState($unmarked));
    }

    public static function cacheableResponseProvider(): \Generator
    {
        yield 'a shared max age' => [new Response(headers: ['Cache-Control' => 'public, s-maxage=7200'])];
        yield 'the cacheable storefront policy' => [new Response(headers: ['Cache-Control' => 'public, max-age=0, s-maxage=7200'])];
        yield 'a public response a reverse proxy may keep' => [new Response(headers: ['Cache-Control' => 'public'])];
        yield 'a shared max age without public' => [new Response(headers: ['Cache-Control' => 's-maxage=7200'])];
    }

    /**
     * Storefront JavaScript reads the cookie on every page until the browser closes.
     */
    #[DataProvider('schemeProvider')]
    public function testTheMarkerIsAPlainSessionCookieForTheWholeShop(bool $secure): void
    {
        $cookie = $this->markerCookie($this->respond($this->storefrontRequest(self::SALES_CHANNEL_ID, false, $secure), new Response()));

        static::assertSame('1', $cookie->getValue());
        static::assertSame(0, $cookie->getExpiresTime());
        static::assertSame('/', $cookie->getPath());
        static::assertNull($cookie->getDomain());
        static::assertFalse($cookie->isHttpOnly());
        static::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        static::assertSame($secure, $cookie->isSecure());
    }

    #[DataProvider('schemeProvider')]
    public function testExpiringRemovesTheMarkerFromTheBrowser(bool $secure): void
    {
        $cookie = $this->markerCookie($this->respond($this->storefrontRequest(null, true, $secure), new Response()));

        static::assertTrue($cookie->isCleared());
        static::assertSame('/', $cookie->getPath());
        static::assertNull($cookie->getDomain());
        static::assertSame($secure, $cookie->isSecure());
    }

    public static function schemeProvider(): \Generator
    {
        yield 'a secure request gets a secure cookie' => [true];
        yield 'a plain request gets a cookie it can send back' => [false];
    }

    public function testSubRequestsAreLeftAlone(): void
    {
        $response = $this->respond($this->storefrontRequest(self::SALES_CHANNEL_ID, false), new Response(), HttpKernelInterface::SUB_REQUEST);

        static::assertNull($this->markerCookieState($response));
    }

    public function testOtherRouteScopesAreLeftAlone(): void
    {
        $request = $this->storefrontRequest(self::SALES_CHANNEL_ID, false);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StoreApiRouteScope::ID]);

        static::assertNull($this->markerCookieState($this->respond($request, new Response())));
    }

    /**
     * Reading a closed session would start it again, so its mark stays unknown and the cookie as it is.
     */
    public function testASessionThatIsNoLongerOpenKeepsTheCookie(): void
    {
        $request = $this->storefrontRequest(null, true);
        $request->getSession()->save();

        $response = $this->respond($request, new Response());

        static::assertNull($this->markerCookieState($response));
        static::assertFalse($request->getSession()->isStarted());
    }

    public function testARequestWithoutAnInitializedSessionStartsNone(): void
    {
        $sessionCreated = false;
        $request = new Request(
            cookies: [CheckoutTestMode::MARKER_COOKIE => '1'],
            attributes: [
                PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID],
                PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => self::SALES_CHANNEL_ID,
            ],
        );
        $request->setSessionFactory(static function () use (&$sessionCreated): Session {
            $sessionCreated = true;

            return new Session(new MockArraySessionStorage());
        });

        $response = $this->respond($request, new Response());

        static::assertNull($this->markerCookieState($response));
        static::assertFalse($sessionCreated);
    }

    private function storefrontRequest(?string $mark, bool $cookieSent, bool $secure = false): Request
    {
        $request = new Request(
            cookies: $cookieSent ? [CheckoutTestMode::MARKER_COOKIE => '1'] : [],
            attributes: [
                PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID],
                PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => self::SALES_CHANNEL_ID,
            ],
            server: $secure ? ['HTTPS' => 'on'] : [],
        );

        $session = new Session(new MockArraySessionStorage());
        $session->start();

        if ($mark !== null) {
            $session->set(CheckoutTestMode::SESSION_KEY, $mark);
        }

        $request->setSession($session);

        return $request;
    }

    /**
     * Runs both listeners like the kernel does, with Symfony's session listener saving the session in between.
     */
    private function respond(Request $request, Response $response, int $type = HttpKernelInterface::MAIN_REQUEST): Response
    {
        $subscriber = new TestSessionMarkerCookieSubscriber();
        $event = new ResponseEvent(static::createStub(HttpKernelInterface::class), $request, $type, $response);

        $subscriber->readSessionMark($event);

        if ($request->hasSession(true) && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $subscriber->syncMarkerCookie($event);

        return $event->getResponse();
    }

    private function markerCookie(Response $response): Cookie
    {
        $cookies = $response->headers->getCookies();
        static::assertCount(1, $cookies);
        static::assertSame(CheckoutTestMode::MARKER_COOKIE, $cookies[0]->getName());

        return $cookies[0];
    }

    /**
     * @return 'set'|'expired'|null
     */
    private function markerCookieState(Response $response): ?string
    {
        $cookies = array_filter(
            $response->headers->getCookies(),
            static fn (Cookie $cookie): bool => $cookie->getName() === CheckoutTestMode::MARKER_COOKIE,
        );

        $cookie = current($cookies);

        if ($cookie === false) {
            return null;
        }

        return $cookie->isCleared() ? 'expired' : 'set';
    }
}
