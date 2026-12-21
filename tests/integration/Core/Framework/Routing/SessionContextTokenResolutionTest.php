<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Routing;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Event\CustomerLoginEvent;
use Shopware\Core\Checkout\Customer\Event\CustomerLogoutEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Routing\SalesChannelRequestContextResolver;
use Shopware\Core\Framework\Routing\SessionContextTokenAccessor;
use Shopware\Core\Framework\Routing\SessionContextTokenSubscriber;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Store API requests resolve their context token from the storefront session when the caller opts
 * in via `sw-context-source: session` and sends the session cookie but no `sw-context-token`
 * header, and token rotations are written back into that session.
 *
 * @internal
 *
 * @see \Shopware\Core\Framework\Routing\SessionContextTokenAccessor
 */
#[Package('framework')]
class SessionContextTokenResolutionTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const SESSION_ID = 'a-resumable-storefront-session-id';

    private const SUFFIXED_KEY = PlatformRequest::HEADER_CONTEXT_TOKEN . '-' . TestDefaults::SALES_CHANNEL;

    private SalesChannelRequestContextResolver $resolver;

    private SessionContextTokenSubscriber $subscriber;

    private string $sessionName;

    protected function setUp(): void
    {
        $this->resolver = static::getContainer()->get(SalesChannelRequestContextResolver::class);
        $this->subscriber = static::getContainer()->get(SessionContextTokenSubscriber::class);

        /** @var array<string, mixed> $sessionOptions */
        $sessionOptions = static::getContainer()->getParameter('session.storage.options');
        $this->sessionName = (string) ($sessionOptions['name'] ?? PlatformRequest::FALLBACK_SESSION_NAME);
    }

    public function testResolvesTokenFromStorefrontSession(): void
    {
        $sessionToken = Random::getAlphanumericString(32);

        $request = $this->createStoreApiRequest();
        $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => $sessionToken]);

        $this->resolve($request);

        static::assertSame($sessionToken, $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));
        static::assertSame($sessionToken, $this->resolvedContext($request)->getToken());
        static::assertTrue($request->attributes->getBoolean(SessionContextTokenAccessor::ATTRIBUTE_TOKEN_FROM_SESSION));
    }

    public function testAStoreApiRequestResolvesTheCurrencyOfTheStorefrontDomain(): void
    {
        $domainCurrencyId = $this->addCurrencyToTheSalesChannel('USD');

        // the storefront page starts the session on a domain configured for USD, the sales channel default is EUR
        $storefrontRequest = new Request(attributes: [
            SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST => true,
            PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => TestDefaults::SALES_CHANNEL,
            SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID => $domainCurrencyId,
        ]);
        $session = $this->attachSession($storefrontRequest, []);
        $this->onStack($storefrontRequest, function () use ($storefrontRequest): void {
            $this->subscriber->startSession(new RequestEvent(
                static::getContainer()->get('kernel'),
                $storefrontRequest,
                HttpKernelInterface::MAIN_REQUEST
            ));
        });

        $request = $this->createStoreApiRequest();
        $request->setSession($session);
        $request->cookies->set($this->sessionName, self::SESSION_ID);

        $this->resolve($request);

        $context = $this->resolvedContext($request);
        static::assertSame($storefrontRequest->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN), $context->getToken());
        static::assertSame(
            $domainCurrencyId,
            $context->getCurrencyId(),
            'a Store API client embedded in the page sees the prices of the page, not the sales channel default'
        );
    }

    public function testUnderCustomerBindingTheSalesChannelKeyIsAuthoritative(): void
    {
        $this->enableCustomerBinding();
        $suffixedToken = Random::getAlphanumericString(32);

        $request = $this->createStoreApiRequest();
        $this->attachSession($request, [
            self::SUFFIXED_KEY => $suffixedToken,
            PlatformRequest::HEADER_CONTEXT_TOKEN => Random::getAlphanumericString(32),
        ]);

        $this->resolve($request);

        static::assertSame($suffixedToken, $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));
    }

    public function testWithoutCustomerBindingAStaleSalesChannelKeyIsIgnored(): void
    {
        $plainToken = Random::getAlphanumericString(32);

        $request = $this->createStoreApiRequest();
        $this->attachSession($request, [
            self::SUFFIXED_KEY => Random::getAlphanumericString(32),
            PlatformRequest::HEADER_CONTEXT_TOKEN => $plainToken,
        ]);

        $this->resolve($request);

        static::assertSame($plainToken, $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));
    }

    public function testUnderCustomerBindingAPlainOnlySessionHoldsNoTokenForTheSalesChannel(): void
    {
        $this->enableCustomerBinding();

        $request = $this->createStoreApiRequest();
        // a session created before the binding flag was switched on
        $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => Random::getAlphanumericString(32)]);

        $this->expectExceptionObject(RoutingException::sessionContextNotResolvable(
            'the session cookie does not resume a storefront session holding a context token for this sales channel'
        ));

        $this->resolve($request);
    }

    public function testWithoutSessionCookieTheDeclaredSessionSourceFails(): void
    {
        $sessionToken = Random::getAlphanumericString(32);

        $request = $this->createStoreApiRequest();
        $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => $sessionToken]);
        // a session attached to the request object but not backed by the cookie must not be borrowed
        $request->cookies->remove($this->sessionName);

        $this->expectExceptionObject(
            RoutingException::sessionContextNotResolvable('the request carries no storefront session cookie')
        );

        $this->resolve($request);
    }

    public function testDeclaringTheSessionSourceAlongsideATokenHeaderFails(): void
    {
        $request = $this->createStoreApiRequest(Random::getAlphanumericString(32));
        $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => Random::getAlphanumericString(32)]);

        $this->expectExceptionObject(RoutingException::sessionContextNotResolvable(
            'the request also carries a sw-context-token header; declare either the session or an explicit token as context source, not both'
        ));

        $this->resolve($request);
    }

    public function testStorefrontScopedRequestsAreNotSubjectToTheSessionSourceRules(): void
    {
        $headerToken = Random::getAlphanumericString(32);

        // storefront requests always carry a token header, only Store API requests are governed
        $request = $this->createStoreApiRequest($headerToken);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['storefront']);
        $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => Random::getAlphanumericString(32)]);

        $this->resolve($request);

        static::assertSame($headerToken, $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));
        static::assertFalse($request->attributes->getBoolean(SessionContextTokenAccessor::ATTRIBUTE_TOKEN_FROM_SESSION));
    }

    public function testALogoutDestroysTheSessionAndContinuesOnAFreshToken(): void
    {
        $sessionToken = Random::getAlphanumericString(32);

        $request = $this->createStoreApiRequest();
        $session = $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => $sessionToken]);

        $this->resolve($request);
        $this->logout($request, Random::getAlphanumericString(32));

        $token = $session->get(PlatformRequest::HEADER_CONTEXT_TOKEN);
        static::assertIsString($token);
        static::assertSame(32, \strlen($token));
        static::assertNotSame($sessionToken, $token);
        static::assertNotSame(self::SESSION_ID, $session->getId());
    }

    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function missingOptInProvider(): iterable
    {
        yield 'no sw-context-source header at all' => [null];
        yield 'an unrecognized sw-context-source value' => ['token'];
    }

    #[DataProvider('missingOptInProvider')]
    public function testWithoutTheOptInHeaderATokenLessRequestKeepsItsClassicSemantics(?string $contextSource): void
    {
        $sessionToken = Random::getAlphanumericString(32);

        $request = $this->createStoreApiRequest(sessionOptIn: false);
        if ($contextSource !== null) {
            $request->headers->set(PlatformRequest::HEADER_CONTEXT_SOURCE, $contextSource);
        }
        $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => $sessionToken]);

        $this->resolve($request);

        static::assertNotSame(
            $sessionToken,
            $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN),
            'without the explicit opt-in a token-less request must get a fresh throwaway context, never the shoppers session'
        );
        static::assertFalse($request->attributes->getBoolean(SessionContextTokenAccessor::ATTRIBUTE_TOKEN_FROM_SESSION));
    }

    public function testACookieThatDoesNotResumeASessionFails(): void
    {
        $sessionToken = Random::getAlphanumericString(32);

        $request = $this->createStoreApiRequest();
        // strict mode: an unknown cookie ends up on a session with a fresh ID
        $this->attachSession(
            $request,
            [PlatformRequest::HEADER_CONTEXT_TOKEN => $sessionToken],
            cookieValue: 'a-stale-or-forged-session-id'
        );

        $this->expectExceptionObject(RoutingException::sessionContextNotResolvable(
            'the session cookie does not resume a storefront session holding a context token for this sales channel'
        ));

        $this->resolve($request);
    }

    public function testASessionWithoutAContextTokenFails(): void
    {
        $request = $this->createStoreApiRequest();
        // resumable, but not started by the storefront
        $this->attachSession($request, []);

        $this->expectExceptionObject(RoutingException::sessionContextNotResolvable(
            'the session cookie does not resume a storefront session holding a context token for this sales channel'
        ));

        $this->resolve($request);
    }

    public function testATokenHeaderWithoutTheSessionSourceLeavesTheSessionAlone(): void
    {
        $sessionToken = Random::getAlphanumericString(32);
        $foreignToken = Random::getAlphanumericString(32);

        $request = $this->createStoreApiRequest($foreignToken, sessionOptIn: false);
        $session = $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => $sessionToken]);

        $this->resolve($request);
        $this->login($request, Random::getAlphanumericString(32));

        static::assertSame($foreignToken, $this->resolvedContext($request)->getToken());
        static::assertSame(
            $sessionToken,
            $session->get(PlatformRequest::HEADER_CONTEXT_TOKEN),
            'a caller that brought its own token must not repoint the shoppers session'
        );
        static::assertSame(self::SESSION_ID, $session->getId());
    }

    public function testAResponseWithoutSessionInvolvementKeepsItsContextToken(): void
    {
        $request = $this->createStoreApiRequest(Random::getAlphanumericString(32), sessionOptIn: false);
        $this->attachSession($request, [PlatformRequest::HEADER_CONTEXT_TOKEN => Random::getAlphanumericString(32)]);

        $this->resolve($request);

        $response = $this->respond($request);

        static::assertTrue($response->headers->has(PlatformRequest::HEADER_CONTEXT_TOKEN), 'a client that manages its own token keeps getting it back');
    }

    private function createStoreApiRequest(?string $contextToken = null, bool $sessionOptIn = true): Request
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, TestDefaults::SALES_CHANNEL);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StoreApiRouteScope::ID]);

        if ($sessionOptIn) {
            $request->headers->set(
                PlatformRequest::HEADER_CONTEXT_SOURCE,
                SessionContextTokenAccessor::CONTEXT_SOURCE_SESSION
            );
        }

        if ($contextToken !== null) {
            $request->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $contextToken);
        }

        return $request;
    }

    /**
     * @param array<string, string> $data
     */
    private function attachSession(Request $request, array $data, string $cookieValue = self::SESSION_ID): SessionInterface
    {
        $storage = new MockArraySessionStorage();
        // the accessor only trusts a session whose ID matches the cookie
        $storage->setId(self::SESSION_ID);
        $session = new Session($storage);

        foreach ($data as $key => $value) {
            $session->set($key, $value);
        }

        $request->setSession($session);
        $request->cookies->set($this->sessionName, $cookieValue);

        return $session;
    }

    /**
     * @return string the id of the currency, which is now available in the test sales channel
     */
    private function addCurrencyToTheSalesChannel(string $isoCode): string
    {
        $currencyId = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT LOWER(HEX(id)) FROM currency WHERE iso_code = :isoCode', ['isoCode' => $isoCode]);
        static::assertIsString($currencyId);

        static::getContainer()->get('sales_channel.repository')->update([[
            'id' => TestDefaults::SALES_CHANNEL,
            'currencies' => [['id' => $currencyId]],
        ]], Context::createDefaultContext());

        return $currencyId;
    }

    private function enableCustomerBinding(): void
    {
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.systemWideLoginRegistration.isCustomerBoundToSalesChannel', true);
    }

    private function resolve(Request $request): void
    {
        $this->onStack($request, function () use ($request): void {
            $this->subscriber->resolveFromSession(new ControllerEvent(
                static::getContainer()->get('kernel'),
                static fn (): null => null,
                $request,
                HttpKernelInterface::MAIN_REQUEST
            ));

            $this->resolver->resolve($request);
        });
    }

    private function login(Request $request, string $token): void
    {
        $this->onStack($request, fn () => $this->subscriber->onCustomerLogin(
            new CustomerLoginEvent($this->resolvedContext($request), new CustomerEntity(), $token)
        ));
    }

    /**
     * The logout route rebuilds the context on a fresh token before it dispatches.
     */
    private function logout(Request $request, string $newToken): void
    {
        $context = clone $this->resolvedContext($request);
        $context->assign(['token' => $newToken]);

        $this->onStack($request, fn () => $this->subscriber->onCustomerLogout(
            new CustomerLogoutEvent($context, new CustomerEntity())
        ));
    }

    /**
     * A response as it reaches the last listener: with the context token echoed onto it.
     */
    private function respond(Request $request): Response
    {
        $response = new Response();
        $response->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, (string) $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));

        $this->subscriber->stripContextToken(new ResponseEvent(
            static::getContainer()->get('kernel'),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response
        ));

        return $response;
    }

    private function onStack(Request $request, callable $action): void
    {
        $requestStack = static::getContainer()->get('request_stack');
        $requestStack->push($request);

        try {
            $action();
        } finally {
            $requestStack->pop();
        }
    }

    private function resolvedContext(Request $request): SalesChannelContext
    {
        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

        static::assertInstanceOf(SalesChannelContext::class, $context);

        return $context;
    }
}
