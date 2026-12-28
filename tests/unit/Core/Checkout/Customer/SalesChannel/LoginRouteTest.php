<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Extension\LoginRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\AccountService;
use Shopware\Core\Checkout\Customer\SalesChannel\LoginRoute;
use Shopware\Core\Checkout\Customer\Service\CustomerAccountLookup;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(LoginRoute::class)]
class LoginRouteTest extends TestCase
{
    #[DataProvider('provideInvalidEmails')]
    public function testRejectsInvalidEmailBeforeLookupAndRateLimiting(string $field, string $email): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $accountService = $this->createMock(AccountService::class);
        $accountService->expects($this->never())->method('loginByCredentials');
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('ensureAccepted');
        $rateLimiter->expects($this->never())->method('ensureAcceptedIfConfigured');
        $customers = StaticEntityRepository::of(CustomerCollection::class);

        $route = new LoginRoute(
            $accountService,
            $requestStack,
            $rateLimiter,
            new ExtensionDispatcher(new EventDispatcher()),
            new CustomerAccountLookup($customers),
            Validation::createValidator(),
        );

        $this->expectExceptionObject(CustomerException::badCredentials());
        $route->login(new RequestDataBag([$field => $email, 'password' => 'pw']), Generator::generateSalesChannelContext());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidEmails(): iterable
    {
        yield 'blank' => ['email', '  '];
        yield 'invalid syntax' => ['email', 'invalid'];
        yield 'soft hyphen' => ['email', "te\u{00AD}st@example.com"];
        yield 'legacy username' => ['username', 'josé@example.com'];
    }

    public function testRateLimiterIsCalledWithCorrectKeys(): void
    {
        $email = " \u{00A0}Test@Example.COM\u{3000}  ";
        $ip = '192.168.0.1';
        $expectedEmailKey = 'email-' . RateLimitKey::getIdentifierKey('test@example.com');
        $expectedCombinedKey = $expectedEmailKey . '-' . $ip;

        $ensureAcceptedCalls = [];
        $ensureIfConfiguredCalls = [];

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->willReturnCallback(function (string $route, string $key) use (&$ensureAcceptedCalls): void {
                $ensureAcceptedCalls[] = [$route, $key];
            });
        $rateLimiter->expects($this->exactly(2))
            ->method('ensureAcceptedIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$ensureIfConfiguredCalls): void {
                $ensureIfConfiguredCalls[] = [$route, $key];
            });

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects($this->once())->method('loginByCredentials')->willReturn('test-token');

        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['REMOTE_ADDR' => $ip]));

        $route = new LoginRoute(
            $accountService,
            $requestStack,
            $rateLimiter,
            new ExtensionDispatcher(new EventDispatcher()),
            new CustomerAccountLookup(StaticEntityRepository::of(CustomerCollection::class, [[]])),
            Validation::createValidator(),
        );
        $route->login(new RequestDataBag(['email' => $email, 'password' => 'shopware']), static::createStub(SalesChannelContext::class));

        static::assertSame([[RateLimiter::LOGIN_ROUTE, $expectedCombinedKey]], $ensureAcceptedCalls);
        static::assertSame([
            [RateLimiter::LOGIN_USER, $expectedEmailKey],
            [RateLimiter::LOGIN_CLIENT, $ip],
        ], $ensureIfConfiguredCalls);
    }

    public function testRateLimitersAreResetOnSuccessfulLogin(): void
    {
        $email = " \u{00A0}user@example.com  ";
        $ip = '10.0.0.1';
        $combinedKey = 'customer-id-' . $ip;

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('reset')
            ->with(RateLimiter::LOGIN_ROUTE, $combinedKey);

        $resetIfConfiguredCalls = [];
        $rateLimiter->expects($this->exactly(2))
            ->method('resetIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$resetIfConfiguredCalls): void {
                $resetIfConfiguredCalls[] = [$route, $key];
            });

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects($this->once())->method('loginByCredentials')
            ->with($email, 'shopware', static::anything())
            ->willReturn('test-token');

        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['REMOTE_ADDR' => $ip]));
        $customers = StaticEntityRepository::of(CustomerCollection::class, [['customer-id']]);

        $route = new LoginRoute(
            $accountService,
            $requestStack,
            $rateLimiter,
            new ExtensionDispatcher(new EventDispatcher()),
            new CustomerAccountLookup($customers),
            Validation::createValidator(),
        );
        $route->login(new RequestDataBag(['email' => $email, 'password' => 'shopware']), static::createStub(SalesChannelContext::class));

        static::assertContainsEquals(new EqualsFilter('customer.email', 'user@example.com'), $customers->searchedCriteria[0]->getFilters());
        static::assertSame([
            [RateLimiter::LOGIN_CLIENT, $ip],
            [RateLimiter::LOGIN_USER, 'customer-id'],
        ], $resetIfConfiguredCalls);
    }

    public function testRateLimitThrowsCustomerAuthThrottled(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted')
            ->willThrowException(new RateLimitExceededException(time() + 60));

        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['REMOTE_ADDR' => '10.0.0.1']));

        $route = new LoginRoute(
            static::createStub(AccountService::class),
            $requestStack,
            $rateLimiter,
            new ExtensionDispatcher(new EventDispatcher()),
            new CustomerAccountLookup(StaticEntityRepository::of(CustomerCollection::class, [[]])),
            Validation::createValidator(),
        );

        $this->expectException(CustomerException::class);

        $route->login(
            new RequestDataBag(['email' => 'test@example.com', 'password' => 'pw']),
            static::createStub(SalesChannelContext::class),
        );
    }

    public function testNoRateLimitingWithoutMainRequest(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('ensureAccepted');
        $rateLimiter->expects($this->never())->method('ensureAcceptedIfConfigured');
        $rateLimiter->expects($this->never())->method('reset');
        $rateLimiter->expects($this->never())->method('resetIfConfigured');

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects($this->once())->method('loginByCredentials')->willReturn('test-token');

        $route = new LoginRoute(
            $accountService,
            new RequestStack(),
            $rateLimiter,
            new ExtensionDispatcher(new EventDispatcher()),
            new CustomerAccountLookup(StaticEntityRepository::of(CustomerCollection::class, [[]])),
            Validation::createValidator(),
        );

        $response = $route->login(
            new RequestDataBag(['email' => 'test@example.com', 'password' => 'pw']),
            static::createStub(SalesChannelContext::class),
        );

        static::assertSame('test-token', $response->getToken());
    }

    public function testPublishesExtension(): void
    {
        $data = new RequestDataBag();
        $context = Generator::generateSalesChannelContext();
        $response = new ContextTokenResponse('token');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('login-route.login.pre', static function (LoginRouteExtension $extension) use ($data, $context, $response): void {
            static::assertSame(['data' => $data, 'context' => $context], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new LoginRoute(
            static::createStub(AccountService::class),
            static::createStub(RequestStack::class),
            static::createStub(RateLimiter::class),
            new ExtensionDispatcher($dispatcher),
            new CustomerAccountLookup(StaticEntityRepository::of(CustomerCollection::class, [[]])),
            Validation::createValidator(),
        );

        static::assertSame($response, $route->login($data, $context));
    }
}
