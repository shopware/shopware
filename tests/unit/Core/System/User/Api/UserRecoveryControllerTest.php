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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(UserRecoveryController::class)]
class UserRecoveryControllerTest extends TestCase
{
    public function testUpdateUserPasswordResetsTheRateLimiters(): void
    {
        $ip = '10.0.0.1';
        $recovery = self::recovery(" \u{00A0}Admin\u{3000}  ", 'Admin@Example.com');

        $userRecoveryService = $this->createMock(UserRecoveryService::class);
        $userRecoveryService->expects($this->once())->method('getRecoveryByToken')->willReturn($recovery);
        $userRecoveryService->expects($this->once())->method('updatePassword')->willReturn(true);

        $resetCalls = [];
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->with(RateLimiter::USER_RECOVERY_TOKEN, $ip);
        $rateLimiter->expects($this->exactly(2))
            ->method('reset')
            ->willReturnCallback(function (string $route, string $key) use (&$resetCalls): void {
                $resetCalls[] = [$route, $key];
            });

        $controller = new UserRecoveryController($userRecoveryService, $rateLimiter);

        $request = new Request(server: ['REMOTE_ADDR' => $ip]);
        $request->request->set('token', 'some-token');
        $request->request->set('password', 'newPassword123');
        $request->request->set('passwordConfirm', 'newPassword123');

        $response = $controller->updateUserPassword($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame([
            [RateLimiter::OAUTH, RateLimitKey::getIdentifierKey('admin') . '-' . $ip],
            [RateLimiter::USER_RECOVERY, RateLimitKey::getIdentifierKey('admin@example.com') . '-' . $ip],
        ], $resetCalls);
    }

    public function testCreateUserRecoveryRateLimiterIsCalledWithTheEmailKey(): void
    {
        $ip = '10.0.0.1';

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->with(RateLimiter::USER_RECOVERY, RateLimitKey::getIdentifierKey('admin@example.com') . '-' . $ip);

        $userRecoveryService = $this->createMock(UserRecoveryService::class);
        $userRecoveryService->expects($this->once())->method('generateUserRecovery');

        $controller = new UserRecoveryController($userRecoveryService, $rateLimiter);

        $request = new Request(server: ['REMOTE_ADDR' => $ip]);
        $request->request->set('email', 'Admin@Example.com');

        static::assertSame(
            Response::HTTP_OK,
            $controller->createUserRecovery($request, Context::createDefaultContext())->getStatusCode()
        );
    }

    #[DataProvider('clientIpProvider')]
    public function testTokenGuessingIsLimitedPerClientNetwork(string $ip, string $expectedClientKey): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->with(RateLimiter::USER_RECOVERY_TOKEN, $expectedClientKey);

        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->once())->method('checkToken')->willReturn(true);

        $controller = new UserRecoveryController($service, $rateLimiter);

        $request = new Request(server: ['REMOTE_ADDR' => $ip]);
        $request->request->set('token', 'some-token');

        $controller->checkUserRecoveryToken($request, Context::createDefaultContext());
    }

    public static function clientIpProvider(): \Generator
    {
        yield 'IPv4 is kept' => ['10.0.0.1', '10.0.0.1'];
        yield 'IPv6 is grouped by /64' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::'];
        yield 'IPv4 mapped in IPv6 is kept' => ['::ffff:192.0.2.10', '::ffff:192.0.2.10'];
    }

    public function testRateLimitersNotResetWhenPasswordsDontMatch(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted');
        $rateLimiter->expects($this->never())->method('reset');

        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->never())->method('updatePassword');

        $controller = new UserRecoveryController($service, $rateLimiter);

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
        $userRecoveryService->expects($this->never())->method('updatePassword');

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted');
        $rateLimiter->expects($this->never())->method('reset');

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

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted');

        $controller = new UserRecoveryController($service, $rateLimiter);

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

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted');

        $controller = new UserRecoveryController($service, $rateLimiter);

        $response = $controller->checkUserRecoveryToken(new Request(), Context::createDefaultContext());

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testTheQueryStringRouteStillChecksTheToken(): void
    {
        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->once())->method('checkToken')->with('some-token')->willReturn(true);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted');

        $controller = new UserRecoveryController($service, $rateLimiter);

        $request = new Request();
        $request->query->set('hash', 'some-token');

        $response = $controller->checkUserRecovery($request, Context::createDefaultContext());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testTheHashFieldIsStillAcceptedForTheReset(): void
    {
        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->once())->method('getRecoveryByToken')->with('legacy-token')->willReturn(self::recovery());
        $service->expects($this->once())->method('updatePassword')->willReturn(true);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted');
        $rateLimiter->expects($this->exactly(2))->method('reset');

        $controller = new UserRecoveryController($service, $rateLimiter);

        $request = new Request();
        $request->request->set('hash', 'legacy-token');
        $request->request->set('password', 'newPassword123');
        $request->request->set('passwordConfirm', 'newPassword123');

        static::assertSame(
            Response::HTTP_OK,
            $controller->updateUserPassword($request, Context::createDefaultContext())->getStatusCode()
        );
    }

    public function testTheTokenFieldWinsOverTheHashField(): void
    {
        $service = $this->createMock(UserRecoveryService::class);
        $service->expects($this->once())->method('getRecoveryByToken')->with('new-token')->willReturn(self::recovery());
        $service->expects($this->once())->method('updatePassword')->willReturn(true);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted');
        $rateLimiter->expects($this->exactly(2))->method('reset');

        $controller = new UserRecoveryController($service, $rateLimiter);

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
