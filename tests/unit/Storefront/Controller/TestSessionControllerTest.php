<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Controller\TestSessionController;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Tests\Unit\Storefront\Controller\Stub\TestSessionControllerStub;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionController::class)]
class TestSessionControllerTest extends TestCase
{
    /**
     * The stub redirects to the route name instead of its URL.
     */
    private const HOME = 'frontend.home.page';

    private const OTHER_SALES_CHANNEL_ID = '0b1f8a6c2c9b4a5f9d3e7f1a2b3c4d5e';

    private SalesChannelContext $context;

    private TestSessionTokenGenerator $tokenGenerator;

    private TestSessionControllerStub $controller;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->tokenGenerator = new TestSessionTokenGenerator('test-secret', new NativeClock(), 'PT15M');
        $this->controller = new TestSessionControllerStub($this->tokenGenerator);
    }

    /**
     * Posting keeps the token out of URLs, and no cache may store either response.
     */
    #[DataProvider('routeProvider')]
    public function testTheRoutesAcceptOnlyPostsAndAreNeverStored(string $name, string $path): void
    {
        $route = (new AttributeRouteControllerLoader())->load(TestSessionController::class)->get($name);

        static::assertNotNull($route, \sprintf('Route "%s" is not defined on %s', $name, TestSessionController::class));
        static::assertSame($path, $route->getPath());
        static::assertSame([Request::METHOD_POST], $route->getMethods());
        static::assertSame([StorefrontRouteScope::ID], $route->getDefault(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE));
        static::assertTrue($route->getDefault(PlatformRequest::ATTRIBUTE_NO_STORE));
    }

    public static function routeProvider(): \Generator
    {
        yield 'start' => ['frontend.test-session.start', '/test-session/start'];
        yield 'end' => ['frontend.test-session.end', '/test-session/end'];
    }

    public function testAValidTokenStartsATestSession(): void
    {
        $request = $this->startRequest($this->tokenGenerator->create($this->context->getSalesChannelId())['token']);

        $response = $this->controller->start($request, $this->context);

        static::assertTrue($request->getSession()->has(CheckoutTestMode::SESSION_KEY));
        static::assertSame(self::HOME, $this->redirectTarget($response));
        static::assertSame([], $this->controller->recorder()->flashBag);
    }

    /**
     * @param \Closure(TestSessionTokenGenerator, string): ?string $token
     */
    #[DataProvider('invalidTokenProvider')]
    public function testAnInvalidTokenStartsNoTestSession(\Closure $token): void
    {
        $request = $this->startRequest($token($this->tokenGenerator, $this->context->getSalesChannelId()));

        $response = $this->controller->start($request, $this->context);

        static::assertFalse($request->getSession()->has(CheckoutTestMode::SESSION_KEY));
        static::assertSame([StorefrontController::DANGER => ['checkout.testSession.startError']], $this->controller->recorder()->flashBag);
        static::assertSame(self::HOME, $this->redirectTarget($response));
    }

    public static function invalidTokenProvider(): \Generator
    {
        yield 'a token of another sales channel' => [
            static fn (TestSessionTokenGenerator $tokens): string => $tokens->create(self::OTHER_SALES_CHANNEL_ID)['token'],
        ];
        yield 'a tampered token' => [
            static fn (TestSessionTokenGenerator $tokens, string $salesChannelId): string => $tokens->create($salesChannelId)['token'] . 'x',
        ];
        yield 'no token' => [static fn (): ?string => null];
    }

    public function testEndingATestSessionMakesNewOrdersRealOrdersAgain(): void
    {
        $request = Request::create('https://shop.test/test-session/end', Request::METHOD_POST, server: ['HTTP_REFERER' => 'https://shop.test/checkout/order']);
        $request->attributes->set(RequestTransformer::STOREFRONT_URL, 'https://shop.test');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->getSession()->set(CheckoutTestMode::SESSION_KEY, true);
        $request->getSession()->set('other', 'kept');

        $response = $this->controller->end($request);

        static::assertFalse($request->getSession()->has(CheckoutTestMode::SESSION_KEY));
        static::assertSame('kept', $request->getSession()->get('other'));
        static::assertSame([StorefrontController::SUCCESS => ['checkout.testSession.endSuccess']], $this->controller->recorder()->flashBag);
        // the previous page may only answer a POST, like the confirm page after a cart error
        static::assertSame(self::HOME, $this->redirectTarget($response));
    }

    private function startRequest(?string $token): Request
    {
        $request = Request::create('https://shop.test/test-session/start', Request::METHOD_POST, $token === null ? [] : ['token' => $token]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function redirectTarget(Response $response): string
    {
        static::assertInstanceOf(RedirectResponse::class, $response);

        return $response->getTargetUrl();
    }
}
