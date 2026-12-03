<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\TestOrder\Subscriber;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\SalesChannelRequestContextResolver;
use Shopware\Core\Framework\Routing\SessionContextTokenAccessor;
use Shopware\Core\Framework\Routing\SessionContextTokenSubscriber;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelFunctionalTestBehaviour;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[Package('checkout')]
class TestSessionSubscriberTest extends TestCase
{
    use SalesChannelFunctionalTestBehaviour;

    public function testAStoreApiRequestWithATokenOfItsSalesChannelIsInTestMode(): void
    {
        $browser = $this->getSalesChannelBrowser();
        $token = static::getContainer()->get(TestSessionTokenGenerator::class)->create($this->getSalesChannelApiSalesChannelId())['token'];

        $browser->request('GET', '/store-api/context', server: ['HTTP_SW_TEST_SESSION' => $token]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertContains(CheckoutTestMode::STATE, json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['context']['states']);
    }

    public function testAStoreApiRequestWithAnInvalidTokenIsRejected(): void
    {
        $browser = $this->getSalesChannelBrowser();

        $browser->request('GET', '/store-api/context', server: ['HTTP_SW_TEST_SESSION' => 'not-a-token']);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(
            TestOrderException::TEST_SESSION_TOKEN_INVALID,
            json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0]['code'] ?? null,
        );
    }

    public function testAStoreApiRequestWithoutTokenIsNoTestSession(): void
    {
        $browser = $this->getSalesChannelBrowser();

        $browser->request('GET', '/store-api/context');

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertNotContains(CheckoutTestMode::STATE, json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['context']['states']);
    }

    public function testAStoreApiRequestThatTakesItsContextFromAStorefrontTestSessionIsInTestMode(): void
    {
        /** @var array<string, mixed> $sessionOptions */
        $sessionOptions = static::getContainer()->getParameter('session.storage.options');
        $sessionName = (string) ($sessionOptions['name'] ?? PlatformRequest::FALLBACK_SESSION_NAME);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, TestDefaults::SALES_CHANNEL);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StoreApiRouteScope::ID]);
        $request->headers->set(PlatformRequest::HEADER_CONTEXT_SOURCE, SessionContextTokenAccessor::CONTEXT_SOURCE_SESSION);

        // the storefront session of a test session, which the Store API resumes by its cookie
        $storage = new MockArraySessionStorage();
        $storage->setId('a-storefront-session-in-test-mode');
        $session = new Session($storage);
        $session->set(PlatformRequest::HEADER_CONTEXT_TOKEN, Random::getAlphanumericString(32));
        $session->set(CheckoutTestMode::SESSION_KEY, TestDefaults::SALES_CHANNEL);
        $request->setSession($session);
        $request->cookies->set($sessionName, 'a-storefront-session-in-test-mode');

        $requestStack = static::getContainer()->get('request_stack');
        $requestStack->push($request);

        try {
            // the Store API reads the context token from the session first and resolves the context afterwards
            static::getContainer()->get(SessionContextTokenSubscriber::class)->resolveFromSession(new ControllerEvent(
                static::getContainer()->get('kernel'),
                static fn () => null,
                $request,
                HttpKernelInterface::MAIN_REQUEST,
            ));
            static::getContainer()->get(SalesChannelRequestContextResolver::class)->resolve($request);
        } finally {
            $requestStack->pop();
        }

        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        static::assertInstanceOf(SalesChannelContext::class, $context);
        static::assertTrue($context->hasState(CheckoutTestMode::STATE));
    }
}
