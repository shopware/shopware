<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Controller\TestSessionController;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Tests\Unit\Storefront\Controller\Stub\TestSessionControllerStub;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionController::class)]
class TestSessionControllerTest extends TestCase
{
    /**
     * The target the controller stub's redirects to a route carry.
     */
    private const HOME = 'frontend.home.page';

    private const OTHER_SALES_CHANNEL_ID = '0b1f8a6c2c9b4a5f9d3e7f1a2b3c4d5e';

    private SalesChannelContext $context;

    private TestSessionTokenGenerator $tokenGenerator;

    private TestSessionControllerStub $controller;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->tokenGenerator = $this->createTokenGenerator();
        $this->controller = new TestSessionControllerStub($this->tokenGenerator);
    }

    /**
     * The Administration posts the token to the start, so it never ends up in a URL, and every visitor of a test session,
     * logged in or not, can end it. Neither response may be stored by a cache.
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
        // a POST cannot follow the maintenance redirect, which only answers GET
        static::assertTrue($route->getDefault(PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE));
    }

    public static function routeProvider(): \Generator
    {
        yield 'start' => ['frontend.test-session.start', '/test-session/start'];
        yield 'end' => ['frontend.test-session.end', '/test-session/end'];
    }

    public function testAValidTokenStartsATestSessionInItsSalesChannel(): void
    {
        $request = $this->startRequest($this->tokenGenerator->create($this->context->getSalesChannelId())['token']);

        $response = $this->controller->start($request, $this->context);

        static::assertSame($this->context->getSalesChannelId(), $request->getSession()->get(CheckoutTestMode::SESSION_KEY));
        // the home page may come from the HTTP cache, whose responses never carry the cookie
        static::assertSame('set', $this->markerCookieState($response));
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
        static::assertNull($this->markerCookieState($response));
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
        $request = $this->endRequest(marked: true);
        $request->getSession()->set('other', 'kept');

        $response = $this->controller->end($request);

        static::assertFalse($request->getSession()->has(CheckoutTestMode::SESSION_KEY));
        static::assertSame('kept', $request->getSession()->get('other'));
        static::assertSame('expired', $this->markerCookieState($response));
        static::assertSame([StorefrontController::SUCCESS => ['checkout.testSession.endSuccess']], $this->controller->recorder()->flashBag);
        static::assertSame(self::HOME, $this->redirectTarget($response));
    }

    /**
     * The bar of a cached page can outlive the session it was shown for, so it ends without a test session too.
     */
    public function testEndingWithoutATestSessionRemovesTheBar(): void
    {
        $request = $this->endRequest(marked: false);

        $response = $this->controller->end($request);

        static::assertFalse($request->getSession()->has(CheckoutTestMode::SESSION_KEY));
        static::assertSame('expired', $this->markerCookieState($response));
        static::assertSame([StorefrontController::SUCCESS => ['checkout.testSession.endSuccess']], $this->controller->recorder()->flashBag);
        static::assertSame(self::HOME, $this->redirectTarget($response));
    }

    #[DataProvider('refererProvider')]
    public function testEndingReturnsOnlyToAPageOfThisStorefront(?string $storefrontUrl, ?string $referer, string $expectedTarget): void
    {
        $response = $this->controller->end($this->endRequest(marked: true, storefrontUrl: $storefrontUrl, referer: $referer));

        static::assertSame($expectedTarget, $this->redirectTarget($response));
    }

    public static function refererProvider(): \Generator
    {
        yield 'a page of this storefront' => ['https://shop.test/en', 'https://shop.test/en/checkout/cart', 'https://shop.test/en/checkout/cart'];
        yield 'the home page of this storefront' => ['https://shop.test/en', 'https://shop.test/en', 'https://shop.test/en'];
        yield 'the home page of this storefront with a query' => ['https://shop.test/en', 'https://shop.test/en?utm=mail', 'https://shop.test/en?utm=mail'];
        yield 'no referer' => ['https://shop.test/en', null, self::HOME];
        yield 'another site' => ['https://shop.test', 'https://evil.example/', self::HOME];
        yield 'a host that starts like this one' => ['https://shop.test', 'https://shop.test.evil.example/', self::HOME];
        yield 'a user name that looks like this host' => ['https://shop.test', 'https://shop.test@evil.example/', self::HOME];
        yield 'a request without storefront URL' => [null, 'https://shop.test/', self::HOME];
    }

    private function createTokenGenerator(): TestSessionTokenGenerator
    {
        $key = InMemory::plainText(str_repeat('test-secret-', 6));

        // tokens are issued with the system clock, so the validating clock gets a little leeway
        $configuration = Configuration::forSymmetricSigner(new Sha256(), $key)
            ->withValidationConstraints(new SignedWith(new Sha256(), $key), new StrictValidAt(new MockClock(), new \DateInterval('PT5S')));

        return new TestSessionTokenGenerator($configuration, new DataValidator(Validation::createValidator()), 'PT15M');
    }

    /**
     * The Administration posts the token from another site, so the start runs in a new storefront session.
     */
    private function startRequest(?string $token): Request
    {
        $request = Request::create('https://shop.test/test-session/start', Request::METHOD_POST, $token === null ? [] : ['token' => $token]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function endRequest(bool $marked, ?string $storefrontUrl = 'https://shop.test', ?string $referer = null): Request
    {
        $request = Request::create(
            'https://shop.test/test-session/end',
            Request::METHOD_POST,
            cookies: [CheckoutTestMode::MARKER_COOKIE => '1'],
            server: $referer === null ? [] : ['HTTP_REFERER' => $referer],
        );

        if ($storefrontUrl !== null) {
            $request->attributes->set(RequestTransformer::STOREFRONT_URL, $storefrontUrl);
        }

        $session = new Session(new MockArraySessionStorage());

        if ($marked) {
            $session->set(CheckoutTestMode::SESSION_KEY, $this->context->getSalesChannelId());
        }

        $request->setSession($session);

        return $request;
    }

    private function redirectTarget(Response $response): string
    {
        static::assertInstanceOf(RedirectResponse::class, $response);

        return $response->getTargetUrl();
    }

    /**
     * @return 'set'|'expired'|null
     */
    private function markerCookieState(Response $response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === CheckoutTestMode::MARKER_COOKIE) {
                return $cookie->isCleared() ? 'expired' : 'set';
            }
        }

        return null;
    }
}
