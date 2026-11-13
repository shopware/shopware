<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Extension\ResetPasswordRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\ResetPasswordRoute;
use Shopware\Core\Checkout\Customer\Service\CustomerRecoveryService;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\DataValidationFactoryInterface;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\System\SalesChannel\SuccessResponse;
use Shopware\Core\Test\Generator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ResetPasswordRoute::class)]
class ResetPasswordRouteTest extends TestCase
{
    private const TOKEN = 'Ynp1oKlXNlLRnjTHVCXBSLnFmQCLLbNe';

    public function testResetsAllRateLimitersOnPasswordReset(): void
    {
        $email = " \u{00A0}Customer@Example.com\u{3000}  ";
        $ip = '10.0.0.1';
        $expectedEmailKey = 'customer@example.com';
        $expectedCombinedKey = $expectedEmailKey . '-' . $ip;
        $context = Generator::generateSalesChannelContext();

        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setEmail($email);

        $recoveryService = $this->createMock(CustomerRecoveryService::class);
        $recoveryService->expects($this->once())
            ->method('resetPassword')
            ->with(self::TOKEN, 'newPass123!', $context->getContext())
            ->willReturn($customer);

        $resetCalls = [];
        $resetIfConfiguredCalls = [];

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->exactly(2))
            ->method('reset')
            ->willReturnCallback(function (string $route, string $key) use (&$resetCalls): void {
                $resetCalls[] = [$route, $key];
            });
        $rateLimiter->expects($this->exactly(3))
            ->method('resetIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$resetIfConfiguredCalls): void {
                $resetIfConfiguredCalls[] = [$route, $key];
            });

        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['REMOTE_ADDR' => $ip]));

        $this->createRoute($recoveryService, $rateLimiter, $requestStack)->resetPassword(
            new RequestDataBag([
                'hash' => self::TOKEN,
                'newPassword' => 'newPass123!',
                'newPasswordConfirm' => 'newPass123!',
            ]),
            $context,
        );

        static::assertSame([
            [RateLimiter::LOGIN_ROUTE, $expectedCombinedKey],
            [RateLimiter::RESET_PASSWORD, $expectedCombinedKey],
        ], $resetCalls);
        static::assertSame([
            [RateLimiter::LOGIN_USER, $expectedEmailKey],
            [RateLimiter::LOGIN_CLIENT, $ip],
            [RateLimiter::RESET_PASSWORD_USER, $expectedEmailKey],
        ], $resetIfConfiguredCalls);
    }

    public function testSkipsTheRateLimitersWithoutAMainRequest(): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setEmail('customer@example.com');

        $recoveryService = static::createStub(CustomerRecoveryService::class);
        $recoveryService->method('resetPassword')->willReturn($customer);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('reset');
        $rateLimiter->expects($this->never())->method('resetIfConfigured');

        $this->createRoute($recoveryService, $rateLimiter, new RequestStack())->resetPassword(
            new RequestDataBag([
                'hash' => self::TOKEN,
                'newPassword' => 'newPass123!',
                'newPasswordConfirm' => 'newPass123!',
            ]),
            Generator::generateSalesChannelContext(),
        );
    }

    public function testPublishesExtension(): void
    {
        $data = new RequestDataBag();
        $context = Generator::generateSalesChannelContext();
        $response = new SuccessResponse();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('reset-password-route.reset-password.pre', static function (ResetPasswordRouteExtension $extension) use ($data, $context, $response): void {
            static::assertSame(['data' => $data, 'context' => $context], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new ResetPasswordRoute(
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            static::createStub(RequestStack::class),
            static::createStub(RateLimiter::class),
            static::createStub(DataValidationFactoryInterface::class),
            new ExtensionDispatcher($dispatcher),
            static::createStub(CustomerRecoveryService::class),
        );

        static::assertSame($response, $route->resetPassword($data, $context));
    }

    private function createRoute(CustomerRecoveryService $recoveryService, RateLimiter $rateLimiter, RequestStack $requestStack): ResetPasswordRoute
    {
        $passwordValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $passwordValidationFactory->method('update')->willReturn(new DataValidationDefinition());

        return new ResetPasswordRoute(
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            $requestStack,
            $rateLimiter,
            $passwordValidationFactory,
            new ExtensionDispatcher(new EventDispatcher()),
            $recoveryService,
        );
    }
}
