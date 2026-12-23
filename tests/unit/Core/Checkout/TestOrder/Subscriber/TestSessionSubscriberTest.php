<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\TestOrder\Subscriber;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartContextHasher;
use Shopware\Core\Checkout\Cart\Event\CartContextHashEvent;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Checkout\TestOrder\Subscriber\TestSessionSubscriber;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\SessionContextTokenAccessor;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Event\SalesChannelContextCreatedEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionSubscriber::class)]
class TestSessionSubscriberTest extends TestCase
{
    private TestSessionTokenGenerator $tokenGenerator;

    private RequestStack $requestStack;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $key = InMemory::plainText(str_repeat('test-secret-', 6));

        $this->tokenGenerator = new TestSessionTokenGenerator(
            Configuration::forSymmetricSigner(new Sha256(), $key)
                ->withValidationConstraints(new SignedWith(new Sha256(), $key), new StrictValidAt(new NativeClock())),
            new DataValidator(Validation::createValidator()),
            'PT15M',
        );
        $this->requestStack = new RequestStack();
        $this->context = Generator::generateSalesChannelContext();
    }

    public function testListensToTheCreationOfSalesChannelContextsAndToTheCartHash(): void
    {
        static::assertSame(
            [
                SalesChannelContextCreatedEvent::class => 'onContextCreated',
                CartContextHashEvent::class => 'onCartContextHash',
            ],
            TestSessionSubscriber::getSubscribedEvents(),
        );
    }

    public function testTheCartHashOfATestSessionDiffersFromTheLiveOne(): void
    {
        $cart = new Cart('cart-token');
        $hasher = $this->hasherWithSubscriber();

        $liveHash = $hasher->generate($cart, $this->context);
        $this->context->addState(CheckoutTestMode::STATE);

        static::assertNotSame($liveHash, $hasher->generate($cart, $this->context));
    }

    public function testTheCartHashOfALiveContextStaysAsItWas(): void
    {
        $cart = new Cart('cart-token');

        static::assertSame(
            (new CartContextHasher(new EventDispatcher()))->generate($cart, $this->context),
            $this->hasherWithSubscriber()->generate($cart, $this->context),
        );
    }

    public function testASessionMarkedForTheSalesChannelAddsTheState(): void
    {
        $request = new Request();
        $request->setSession($this->startedSession(TestDefaults::SALES_CHANNEL));
        $this->requestStack->push($request);

        $this->createContext();

        static::assertTrue($this->context->hasState(CheckoutTestMode::STATE));
    }

    #[DataProvider('foreignMarkProvider')]
    public function testASessionMarkedForAnythingElseAddsNoState(mixed $mark): void
    {
        $request = new Request();
        $request->setSession($this->startedSession($mark));
        $this->requestStack->push($request);

        $this->createContext();

        static::assertFalse($this->context->hasState(CheckoutTestMode::STATE));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function foreignMarkProvider(): iterable
    {
        yield 'a test session of another sales channel' => ['0198b3e3a1b47a5fa3bc9e4e7c0d6f21'];
        yield 'a mark that names no sales channel' => [true];
    }

    public function testARequestWithoutSessionOrTokenAddsNoState(): void
    {
        $this->requestStack->push(new Request());

        $this->createContext();

        static::assertFalse($this->context->hasState(CheckoutTestMode::STATE));
    }

    public function testASessionThatWasNeverInitializedIsNotStarted(): void
    {
        $request = new Request();
        $request->setSessionFactory(static function (): Session {
            throw new \RuntimeException('The session must not be initialized.');
        });
        $this->requestStack->push($request);

        $this->createContext();

        static::assertFalse($request->hasSession(true));
        static::assertFalse($this->context->hasState(CheckoutTestMode::STATE));
    }

    public function testAClosedSessionIsNotReopened(): void
    {
        $session = $this->startedSession(TestDefaults::SALES_CHANNEL);
        $session->save();
        $request = new Request();
        $request->setSession($session);
        $this->requestStack->push($request);

        $this->createContext();

        static::assertFalse($session->isStarted());
        static::assertFalse($this->context->hasState(CheckoutTestMode::STATE));
    }

    public function testAStoreApiRequestThatTakesItsContextFromTheSessionReadsTheClosedSession(): void
    {
        // the Store API closes the storefront session after reading the context token from it
        $session = $this->startedSession(TestDefaults::SALES_CHANNEL);
        $session->save();
        $request = new Request();
        $request->setSession($session);
        $request->attributes->set(SessionContextTokenAccessor::ATTRIBUTE_TOKEN_FROM_SESSION, true);
        $this->requestStack->push($request);

        $this->createContext();

        static::assertTrue($this->context->hasState(CheckoutTestMode::STATE));
        // an open session holds the lock of the native save handler
        static::assertFalse($session->isStarted());
    }

    public function testAStoreApiRequestThatRotatedTheSessionKeepsItOpen(): void
    {
        // a login rotates the session and leaves it open, so the new session cookie is sent
        $session = $this->startedSession(TestDefaults::SALES_CHANNEL);
        $request = new Request();
        $request->setSession($session);
        $request->attributes->set(SessionContextTokenAccessor::ATTRIBUTE_TOKEN_FROM_SESSION, true);
        $this->requestStack->push($request);

        $this->createContext();

        static::assertTrue($this->context->hasState(CheckoutTestMode::STATE));
        static::assertTrue($session->isStarted());
    }

    public function testASessionMarkedForTheSalesChannelIgnoresTheHeader(): void
    {
        $request = new Request();
        $request->setSession($this->startedSession(TestDefaults::SALES_CHANNEL));
        $request->headers->set(PlatformRequest::HEADER_TEST_SESSION, 'not-a-token');
        $this->requestStack->push($request);

        $this->createContext();

        static::assertTrue($this->context->hasState(CheckoutTestMode::STATE));
    }

    #[DataProvider('sessionWithoutMarkProvider')]
    public function testASessionNotMarkedForTheSalesChannelLeavesTheHeaderToDecide(?string $mark): void
    {
        $request = new Request();
        $request->setSession($this->startedSession($mark));
        $request->headers->set(PlatformRequest::HEADER_TEST_SESSION, $this->tokenGenerator->create(TestDefaults::SALES_CHANNEL)['token']);
        $this->requestStack->push($request);

        $this->createContext();

        static::assertTrue($this->context->hasState(CheckoutTestMode::STATE));
    }

    #[DataProvider('sessionWithoutMarkProvider')]
    public function testASessionNotMarkedForTheSalesChannelDoesNotExcuseAnInvalidToken(?string $mark): void
    {
        $request = new Request();
        $request->setSession($this->startedSession($mark));
        $request->headers->set(PlatformRequest::HEADER_TEST_SESSION, 'not-a-token');
        $this->requestStack->push($request);

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $this->createContext();
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function sessionWithoutMarkProvider(): iterable
    {
        yield 'a session without test session' => [null];
        yield 'a test session of another sales channel' => ['0198b3e3a1b47a5fa3bc9e4e7c0d6f21'];
    }

    public function testATokenOfTheSalesChannelInTheHeaderAddsTheState(): void
    {
        $request = new Request();
        $request->headers->set(PlatformRequest::HEADER_TEST_SESSION, $this->tokenGenerator->create(TestDefaults::SALES_CHANNEL)['token']);
        $this->requestStack->push($request);

        $this->createContext();

        static::assertTrue($this->context->hasState(CheckoutTestMode::STATE));
    }

    public function testAnInvalidTokenInTheHeaderIsRejected(): void
    {
        $request = new Request();
        $request->headers->set(PlatformRequest::HEADER_TEST_SESSION, 'not-a-token');
        $this->requestStack->push($request);

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $this->createContext();
    }

    public function testATokenOfAnotherSalesChannelInTheHeaderIsRejected(): void
    {
        $request = new Request();
        $request->headers->set(PlatformRequest::HEADER_TEST_SESSION, $this->tokenGenerator->create('0198b3e3a1b47a5fa3bc9e4e7c0d6f21')['token']);
        $this->requestStack->push($request);

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $this->createContext();
    }

    public function testTheMainRequestDecidesForItsSubRequests(): void
    {
        $mainRequest = new Request();
        $mainRequest->headers->set(PlatformRequest::HEADER_TEST_SESSION, $this->tokenGenerator->create(TestDefaults::SALES_CHANNEL)['token']);
        $this->requestStack->push($mainRequest);
        $this->requestStack->push(new Request());

        $this->createContext();

        static::assertTrue($this->context->hasState(CheckoutTestMode::STATE));
    }

    public function testAContextCreatedWithoutRequestGetsNoState(): void
    {
        $this->createContext();

        static::assertFalse($this->context->hasState(CheckoutTestMode::STATE));
    }

    private function createContext(): void
    {
        (new TestSessionSubscriber($this->requestStack, $this->tokenGenerator))
            ->onContextCreated(new SalesChannelContextCreatedEvent($this->context, $this->context->getToken()));
    }

    private function hasherWithSubscriber(): CartContextHasher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TestSessionSubscriber($this->requestStack, $this->tokenGenerator));

        return new CartContextHasher($dispatcher);
    }

    private function startedSession(mixed $mark): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        if ($mark !== null) {
            $session->set(CheckoutTestMode::SESSION_KEY, $mark);
        }

        return $session;
    }
}
