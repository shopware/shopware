<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Checkout\TestOrder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheResponseSubscriber;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RouteEventSubscriber;
use Shopware\Storefront\Checkout\TestOrder\TestSessionMarkerCookieSubscriber;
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
    /**
     * {@see RouteEventSubscriber} dispatches the storefront event at -10, the session is saved at -1000,
     * and {@see CacheResponseSubscriber::setResponseCache()} sets the cache headers at -1500.
     */
    public function testReadsTheMarkBeforeTheSessionIsSavedAndSetsTheCookieAfterTheCacheDecision(): void
    {
        static::assertSame(
            ['storefront.scope.response' => 'readSessionMark', KernelEvents::RESPONSE => ['syncMarkerCookie', -1600]],
            TestSessionMarkerCookieSubscriber::getSubscribedEvents()
        );
    }

    #[DataProvider('markProvider')]
    public function testTheCookieFollowsTheSessionMarkOnAnUncachedResponse(bool $marked, bool $cookieSent, ?string $expected): void
    {
        $request = $this->storefrontRequest($marked, $cookieSent);

        $response = $this->respond($request, new Response());

        static::assertSame($expected, $this->markerCookieState($response));
        static::assertFalse($request->getSession()->isStarted(), 'the saved session must not be started again');
    }

    public static function markProvider(): \Generator
    {
        yield 'a marked session without the cookie gets it' => [true, false, 'set'];
        yield 'a marked session with the cookie keeps it' => [true, true, null];
        yield 'an unmarked session with the cookie loses it' => [false, true, 'expired'];
        yield 'an unmarked session without the cookie gets none' => [false, false, null];
    }

    #[DataProvider('uncacheableResponseProvider')]
    public function testTheCookieIsSetOnResponsesNoSharedCacheStores(Response $response): void
    {
        $response = $this->respond($this->storefrontRequest(true, false), $response);

        static::assertSame('set', $this->markerCookieState($response));
    }

    public static function uncacheableResponseProvider(): \Generator
    {
        yield 'a response without cache headers' => [new Response()];
        yield 'the uncacheable storefront policy' => [new Response(headers: ['Cache-Control' => 'private, no-cache, max-age=0, s-maxage=0'])];
        yield 'a no-store response' => [new Response(headers: ['Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0'])];
    }

    /**
     * A cached page would hand the cookie or its removal to every visitor.
     */
    #[DataProvider('cacheableResponseProvider')]
    public function testCacheableResponsesNeverCarryTheCookie(Response $response): void
    {
        $marked = $this->respond($this->storefrontRequest(true, false), clone $response);
        $unmarked = $this->respond($this->storefrontRequest(false, true), clone $response);

        static::assertNull($this->markerCookieState($marked));
        static::assertNull($this->markerCookieState($unmarked));
    }

    public static function cacheableResponseProvider(): \Generator
    {
        yield 'a shared max age' => [new Response(headers: ['Cache-Control' => 'public, s-maxage=7200'])];
        yield 'the cacheable storefront policy' => [new Response(headers: ['Cache-Control' => 'public, max-age=0, s-maxage=7200'])];
        yield 'a public response a reverse proxy may keep' => [new Response(headers: ['Cache-Control' => 'public'])];
        yield 'a shared max age without public' => [new Response(headers: ['Cache-Control' => 's-maxage=7200'])];
        yield 'the 404 page the storefront keeps for all visitors' => [new Response(status: Response::HTTP_NOT_FOUND)];
    }

    /**
     * Storefront JavaScript reads it on every page until the browser closes.
     */
    #[DataProvider('schemeProvider')]
    public function testTheMarkerIsAPlainSessionCookieForTheWholeShop(bool $secure): void
    {
        $cookie = $this->markerCookie($this->respond($this->storefrontRequest(true, false, $secure), new Response()));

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
        $cookie = $this->markerCookie($this->respond($this->storefrontRequest(false, true, $secure), new Response()));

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
        $response = $this->respond($this->storefrontRequest(true, false), new Response(), HttpKernelInterface::SUB_REQUEST);

        static::assertNull($this->markerCookieState($response));
    }

    /**
     * Reading a closed session would start it again, so the cookie stays as it is.
     */
    public function testASessionThatIsNoLongerOpenKeepsTheCookie(): void
    {
        $request = $this->storefrontRequest(false, true);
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
        );
        $request->setSessionFactory(static function () use (&$sessionCreated): Session {
            $sessionCreated = true;

            return new Session(new MockArraySessionStorage());
        });

        $response = $this->respond($request, new Response());

        static::assertNull($this->markerCookieState($response));
        static::assertFalse($sessionCreated);
    }

    private function storefrontRequest(bool $marked, bool $cookieSent, bool $secure = false): Request
    {
        $request = new Request(
            cookies: $cookieSent ? [CheckoutTestMode::MARKER_COOKIE => '1'] : [],
            server: $secure ? ['HTTPS' => 'on'] : [],
        );

        $session = new Session(new MockArraySessionStorage());
        $session->start();

        if ($marked) {
            $session->set(CheckoutTestMode::SESSION_KEY, true);
        }

        $request->setSession($session);

        return $request;
    }

    /**
     * Runs both listeners like the kernel, with the session saved in between.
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
