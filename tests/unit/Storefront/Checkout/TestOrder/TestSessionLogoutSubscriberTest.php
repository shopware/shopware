<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Checkout\TestOrder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Event\CustomerLogoutEvent;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\Translator\StaticTranslator;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Checkout\TestOrder\TestSessionLogoutSubscriber;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionLogoutSubscriber::class)]
class TestSessionLogoutSubscriberTest extends TestCase
{
    private const OTHER_SALES_CHANNEL_ID = '0b1f8a6c2c9b4a5f9d3e7f1a2b3c4d5e';

    private const ENDED_BY_LOGOUT = 'Your test session ended when you logged out. New orders are real orders again.';

    public function testListensToCustomerLogouts(): void
    {
        static::assertSame(
            [CustomerLogoutEvent::class => 'onCustomerLogout'],
            TestSessionLogoutSubscriber::getSubscribedEvents()
        );
    }

    /**
     * The next order, even a guest's, is a real order again, so the visitor is told.
     */
    public function testALogoutEndsTheTestSessionAndTellsTheVisitor(): void
    {
        $session = $this->session(mark: TestDefaults::SALES_CHANNEL);
        $session->set('other', 'kept');

        $this->subscriber($this->request($session))->onCustomerLogout($this->logoutOf(guest: false));

        static::assertFalse($session->has(CheckoutTestMode::SESSION_KEY));
        static::assertSame('kept', $session->get('other'));
        static::assertSame(['info' => [self::ENDED_BY_LOGOUT]], $session->getFlashBag()->peekAll());
    }

    public function testTheSessionOfTheMainRequestEndsTheTestSession(): void
    {
        $session = $this->session(mark: TestDefaults::SALES_CHANNEL);

        $this->subscriber($this->request($session), new Request())->onCustomerLogout($this->logoutOf(guest: false));

        static::assertFalse($session->has(CheckoutTestMode::SESSION_KEY));
    }

    /**
     * Its message would only turn up later on an unrelated storefront page.
     */
    public function testAStoreApiLogoutEndsTheTestSessionWithoutAMessage(): void
    {
        $session = $this->session(mark: TestDefaults::SALES_CHANNEL);

        $this->subscriber($this->request($session, StoreApiRouteScope::ID))->onCustomerLogout($this->logoutOf(guest: false));

        static::assertFalse($session->has(CheckoutTestMode::SESSION_KEY));
        static::assertSame([], $session->getFlashBag()->peekAll());
    }

    /**
     * The bar shows only a test session of its own sales channel.
     */
    #[DataProvider('noTestSessionOfThisSalesChannelProvider')]
    public function testALogoutWithoutATestSessionOfThisSalesChannelSaysNothing(?string $mark): void
    {
        $session = $this->session($mark);

        $this->subscriber($this->request($session))->onCustomerLogout($this->logoutOf(guest: false));

        static::assertSame([], $session->getFlashBag()->peekAll());
    }

    public static function noTestSessionOfThisSalesChannelProvider(): \Generator
    {
        yield 'no test session' => [null];
        yield 'a test session of another sales channel' => [self::OTHER_SALES_CHANNEL_ID];
    }

    public function testASessionWithoutFlashMessagesStillEndsTheTestSession(): void
    {
        $session = $this->createMock(SessionInterface::class);
        $session->expects($this->once())
            ->method('remove')
            ->with(CheckoutTestMode::SESSION_KEY)
            ->willReturn(TestDefaults::SALES_CHANNEL);

        $this->subscriber($this->request($session))->onCustomerLogout($this->logoutOf(guest: false));
    }

    /**
     * A Store API logout with a context token has no session and must not start one.
     */
    public function testALogoutWithoutAnInitializedSessionStartsNone(): void
    {
        $sessionCreated = false;
        $request = new Request();
        $request->setSessionFactory(static function () use (&$sessionCreated): Session {
            $sessionCreated = true;

            return new Session(new MockArraySessionStorage());
        });

        $this->subscriber($request)->onCustomerLogout($this->logoutOf(guest: false));

        static::assertFalse($sessionCreated);
    }

    #[DoesNotPerformAssertions]
    public function testALogoutWithoutARequestDoesNothing(): void
    {
        $this->subscriber()->onCustomerLogout($this->logoutOf(guest: false));
    }

    /**
     * With core.cart.logoutGuestAfterCheckout the finish page logs every guest out.
     */
    public function testAGuestLogoutKeepsTheTestSession(): void
    {
        $session = $this->session(mark: TestDefaults::SALES_CHANNEL);

        $this->subscriber($this->request($session))->onCustomerLogout($this->logoutOf(guest: true));

        static::assertSame(TestDefaults::SALES_CHANNEL, $session->get(CheckoutTestMode::SESSION_KEY));
        static::assertSame([], $session->getFlashBag()->peekAll());
    }

    /**
     * An admin switches customers: the imitation logs the current customer out before it logs the next one in.
     */
    public function testACustomerImitationKeepsTheTestSession(): void
    {
        $session = $this->session(mark: TestDefaults::SALES_CHANNEL);
        $request = $this->request($session);
        $request->attributes->set('_route', 'frontend.account.login.imitate-customer');

        $this->subscriber($request)->onCustomerLogout($this->logoutOf(guest: false));

        static::assertSame(TestDefaults::SALES_CHANNEL, $session->get(CheckoutTestMode::SESSION_KEY));
        static::assertSame([], $session->getFlashBag()->peekAll());
    }

    private function subscriber(Request ...$requests): TestSessionLogoutSubscriber
    {
        return new TestSessionLogoutSubscriber(
            new RequestStack($requests),
            new StaticTranslator(['checkout.testSession.endedByLogout' => self::ENDED_BY_LOGOUT]),
        );
    }

    private function session(?string $mark): Session
    {
        $session = new Session(new MockArraySessionStorage());

        if ($mark !== null) {
            $session->set(CheckoutTestMode::SESSION_KEY, $mark);
        }

        return $session;
    }

    private function request(SessionInterface $session, string $routeScope = StorefrontRouteScope::ID): Request
    {
        $request = new Request(attributes: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [$routeScope]]);
        $request->setSession($session);

        return $request;
    }

    /**
     * A logout in the {@see TestDefaults::SALES_CHANNEL}.
     */
    private function logoutOf(bool $guest): CustomerLogoutEvent
    {
        $customer = new CustomerEntity();
        $customer->setId('customer-id');
        $customer->setGuest($guest);

        return new CustomerLogoutEvent(Generator::generateSalesChannelContext(), $customer);
    }
}
