<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\User\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\System\User\Api\UserRecoveryController;
use Shopware\Core\System\User\Recovery\UserRecoveryRecipientStruct;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(UserRecoveryController::class)]
class UserRecoveryControllerTest extends TestCase
{
    public function testUpdateUserPasswordResetsAllRateLimiters(): void
    {
        $username = " \u{00A0}Admin\u{3000}  ";
        $email = " \u{00A0}Admin@Example.com\u{3000}  ";
        $ip = '10.0.0.1';
        $expectedUsernameKey = RateLimitKey::identifier('admin');
        $expectedEmailKey = RateLimitKey::identifier('admin@example.com');

        $user = self::recovery($username, $email);

        $userRecoveryService = $this->createMock(UserRecoveryService::class);
        $userRecoveryService->expects($this->once())->method('getRecoveryByToken')->willReturn($user);
        $userRecoveryService->expects($this->once())->method('updatePassword')->willReturn(true);

        $resetCalls = [];
        $resetIfConfiguredCalls = [];

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->with(RateLimiter::USER_RECOVERY_TOKEN, $ip);
        $rateLimiter->expects($this->exactly(3))
            ->method('reset')
            ->willReturnCallback(function (string $route, string $key) use (&$resetCalls): void {
                $resetCalls[] = [$route, $key];
            });
        $rateLimiter->expects($this->exactly(3))
            ->method('resetIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$resetIfConfiguredCalls): void {
                $resetIfConfiguredCalls[] = [$route, $key];
            });

        $controller = new UserRecoveryController($userRecoveryService, $rateLimiter);

        $request = new Request(server: ['REMOTE_ADDR' => $ip]);
        $request->request->set('token', 'some-token');
        $request->request->set('password', 'newPassword123');
        $request->request->set('passwordConfirm', 'newPassword123');

        $response = $controller->updateUserPassword($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        static::assertSame([
            [RateLimiter::USER_RECOVERY_TOKEN, $ip],
            [RateLimiter::OAUTH, $expectedUsernameKey . '-' . $ip],
            [RateLimiter::USER_RECOVERY, $expectedEmailKey . '-' . $ip],
        ], $resetCalls);

        static::assertSame([
            [RateLimiter::OAUTH_USER, $expectedUsernameKey],
            [RateLimiter::OAUTH_CLIENT, $ip],
            [RateLimiter::USER_RECOVERY_USER, $expectedEmailKey],
        ], $resetIfConfiguredCalls);
    }

    #[DataProvider('clientIpProvider')]
    public function testCreateUserRecoveryRateLimitersAreCalledWithCorrectKeys(string $ip, string $expectedClientKey): void
    {
        $calls = [];
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->exactly(2))
            ->method('ensureAccepted')
            ->willReturnCallback(function (string $route, string $key) use (&$calls): void {
                $calls[] = [$route, $key];
            });
        $rateLimiter->expects($this->once())
            ->method('ensureAcceptedIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$calls): void {
                $calls[] = [$route, $key];
            });

        $controller = new UserRecoveryController(static::createStub(UserRecoveryService::class), $rateLimiter);

        $request = new Request(server: ['REMOTE_ADDR' => $ip]);
        $request->request->set('email', " \u{00A0}Admin@Example.com\u{3000}  ");

        $controller->createUserRecovery($request, Context::createDefaultContext());

        static::assertSame([
            [RateLimiter::USER_RECOVERY_CLIENT, $expectedClientKey],
            [RateLimiter::USER_RECOVERY, RateLimitKey::identifier('admin@example.com') . '-' . $expectedClientKey],
            [RateLimiter::USER_RECOVERY_USER, RateLimitKey::identifier('admin@example.com')],
        ], $calls);
    }

    public static function clientIpProvider(): \Generator
    {
        yield 'IPv4 is kept' => ['10.0.0.1', '10.0.0.1'];
        yield 'IPv6 is grouped by /64' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::'];
        yield 'IPv4 mapped in IPv6 is kept' => ['::ffff:192.0.2.10', '::ffff:192.0.2.10'];
    }

    public function testCreateUserRecoveryIsSilentNoOpWhenDisabled(): void
    {
        $userRecoveryService = $this->createMock(UserRecoveryService::class);
        $userRecoveryService->expects($this->never())->method('generateUserRecovery');

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('ensureAccepted');
        $rateLimiter->expects($this->never())->method('ensureAcceptedIfConfigured');

        $controller = new UserRecoveryController($userRecoveryService, $rateLimiter, false);

        $request = new Request();
        $request->request->set('email', 'admin@example.com');

        $response = $controller->createUserRecovery($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testTheDeprecatedGetRouteIsRejectedWhenRecoveryIsDisabled(): void
    {
        $userRecoveryService = $this->createMock(UserRecoveryService::class);
        $userRecoveryService->expects($this->never())->method('checkToken');

        $controller = new UserRecoveryController(
            $userRecoveryService,
            static::createStub(RateLimiter::class),
            false,
        );

        $request = new Request();
        $request->query->set('hash', 'some-token');

        $response = $controller->checkUserRecovery($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testUpdateUserPasswordIsRejectedWhenDisabled(): void
    {
        $userRecoveryService = $this->createMock(UserRecoveryService::class);
        $userRecoveryService->expects($this->never())->method('getRecoveryByToken');
        $userRecoveryService->expects($this->never())->method('updatePassword');

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('reset');
        $rateLimiter->expects($this->never())->method('resetIfConfigured');

        $controller = new UserRecoveryController($userRecoveryService, $rateLimiter, false);

        $request = new Request();
        $request->request->set('token', 'some-token');
        $request->request->set('password', 'newPassword123');
        $request->request->set('passwordConfirm', 'newPassword123');

        $response = $controller->updateUserPassword($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testRateLimitersNotResetWhenPasswordsDontMatch(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('reset');
        $rateLimiter->expects($this->never())->method('resetIfConfigured');

        $controller = new UserRecoveryController(
            static::createStub(UserRecoveryService::class),
            $rateLimiter,
        );

        $request = new Request();
        $request->request->set('token', 'some-token');
        $request->request->set('password', 'pass1');
        $request->request->set('passwordConfirm', 'pass2');

        $response = $controller->updateUserPassword($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testRateLimitersNotResetWhenUserNotFound(): void
    {
        $userRecoveryService = $this->createMock(UserRecoveryService::class);
        $userRecoveryService->expects($this->once())->method('getRecoveryByToken')->willReturn(null);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('reset');
        $rateLimiter->expects($this->never())->method('resetIfConfigured');

        $controller = new UserRecoveryController($userRecoveryService, $rateLimiter);

        $request = new Request();
        $request->request->set('token', 'some-token');
        $request->request->set('password', 'pass');
        $request->request->set('passwordConfirm', 'pass');

        $response = $controller->updateUserPassword($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testTheTokenCheckAcceptsTheTokenFromTheRequestBody(): void
    {
        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->once())->method('checkToken')->with('some-token')->willReturn(true);

        $controller = new UserRecoveryController($service, static::createStub(RateLimiter::class));

        $request = new Request();
        $request->request->set('token', 'some-token');

        $response = $controller->checkUserRecoveryToken($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        static::assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function testTheTokenCheckRejectsAnEmptyBody(): void
    {
        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->never())->method('checkToken');

        $controller = new UserRecoveryController($service, static::createStub(RateLimiter::class));

        $response = $controller->checkUserRecoveryToken(new Request(), Context::createDefaultContext());

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testTheDeprecatedHashFieldIsStillAcceptedForTheReset(): void
    {
        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->once())->method('getRecoveryByToken')->with('legacy-token')->willReturn(self::recovery());
        $service->expects($this->once())->method('updatePassword')->willReturn(true);

        $controller = new UserRecoveryController($service, static::createStub(RateLimiter::class));

        $request = new Request();
        $request->request->set('hash', 'legacy-token');
        $request->request->set('password', 'newPassword123');
        $request->request->set('passwordConfirm', 'newPassword123');

        static::assertSame(
            Response::HTTP_OK,
            $controller->updateUserPassword($request, Context::createDefaultContext())->getStatusCode()
        );
    }

    public function testTheTokenFieldWinsOverTheDeprecatedHashField(): void
    {
        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->once())->method('getRecoveryByToken')->with('new-token')->willReturn(self::recovery());
        $service->expects($this->once())->method('updatePassword')->willReturn(true);

        $controller = new UserRecoveryController($service, static::createStub(RateLimiter::class));

        $request = new Request();
        $request->request->set('token', 'new-token');
        $request->request->set('hash', 'legacy-token');
        $request->request->set('password', 'newPassword123');
        $request->request->set('passwordConfirm', 'newPassword123');

        static::assertSame(
            Response::HTTP_OK,
            $controller->updateUserPassword($request, Context::createDefaultContext())->getStatusCode()
        );
    }

    private static function recovery(string $username = 'admin', string $email = 'admin@example.com'): UserRecoveryStruct
    {
        return new UserRecoveryStruct(
            'recovery-id',
            'user-id',
            $username,
            new \DateTimeImmutable('2026-09-17T12:00:00+00:00'),
            new UserRecoveryRecipientStruct($email, 'Max', 'Mustermann'),
        );
    }
}
