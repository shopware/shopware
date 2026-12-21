<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\Exception\BadCredentialsException;
use Shopware\Core\Checkout\Customer\SalesChannel\AccountService;
use Shopware\Core\Checkout\Customer\SalesChannel\LoginRoute;
use Shopware\Core\Checkout\Customer\Service\CustomerAccountLookup;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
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
    public function testInvalidLegacyEmailIsRejectedBeforeAccountLookup(): void
    {
        $stack = new RequestStack();
        $stack->push(new Request());
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->never())->method('ensureAccepted');
        /** @var StaticEntityRepository<CustomerCollection> $customers */
        $customers = new StaticEntityRepository([]);
        $route = new LoginRoute($this->createMock(AccountService::class), $stack, $limiter, new CustomerAccountLookup($customers), Validation::createValidator());

        $this->expectException(BadCredentialsException::class);
        $route->login(new RequestDataBag(['username' => 'invalid']), $this->createMock(SalesChannelContext::class));
    }

    public function testNormalizesLimiterKey(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['REMOTE_ADDR' => '10.0.0.1']));
        $rateLimiter = $this->createMock(RateLimiter::class);
        $key = 'email-' . RateLimitKey::getIdentifierKey('user@example.com') . '-10.0.0.1';
        $rateLimiter->expects($this->once())->method('ensureAccepted')->with(RateLimiter::LOGIN_ROUTE, $key);
        $rateLimiter->expects($this->once())->method('reset')->with(RateLimiter::LOGIN_ROUTE, $key);

        $accountService = $this->createMock(AccountService::class);
        $accountService->method('loginByCredentials')->willReturn('token');
        /** @var StaticEntityRepository<CustomerCollection> $customers */
        $customers = new StaticEntityRepository([[]]);
        $route = new LoginRoute($accountService, $requestStack, $rateLimiter, new CustomerAccountLookup($customers), Validation::createValidator());

        $route->login(new RequestDataBag(['email' => " \u{00A0}User@Example.COM\u{3000}  ", 'password' => 'password']), $this->createMock(SalesChannelContext::class));
    }
}
