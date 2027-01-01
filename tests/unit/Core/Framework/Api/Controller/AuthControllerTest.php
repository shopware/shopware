<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Controller\AuthController;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(AuthController::class)]
class AuthControllerTest extends TestCase
{
    public function testRateLimiterIsCalledWithCorrectKeys(): void
    {
        $username = " \u{00A0}Admin\u{3000}  ";
        $ip = '10.0.0.1';
        $expectedUsernameKey = RateLimitKey::getIdentifierKey('admin');
        $expectedCombinedKey = $expectedUsernameKey . '-' . $ip;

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

        $response = new Response();
        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->expects($this->once())->method('respondToAccessTokenRequest')->willReturn($response);

        $controller = new AuthController($authServer, $this->createPsrFactory(), $rateLimiter, static::createStub(Connection::class));

        $request = Request::create('/api/oauth/token', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $request->request->set('username', $username);
        $request->request->set('grant_type', 'password');

        $controller->token($request);

        static::assertSame([[RateLimiter::OAUTH, $expectedCombinedKey]], $ensureAcceptedCalls);
        static::assertSame([
            [RateLimiter::OAUTH_USER, $expectedUsernameKey],
            [RateLimiter::OAUTH_CLIENT, $ip],
        ], $ensureIfConfiguredCalls);
    }

    public function testRateLimitersAreResetOnSuccess(): void
    {
        $username = " \u{00A0}admin\u{3000}  ";
        $ip = '10.0.0.1';
        $combinedKey = RateLimitKey::getIdentifierKey('admin') . '-' . $ip;

        $resetCalls = [];
        $resetIfConfiguredCalls = [];

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('reset')
            ->willReturnCallback(function (string $route, string $key) use (&$resetCalls): void {
                $resetCalls[] = [$route, $key];
            });
        $rateLimiter->expects($this->exactly(2))
            ->method('resetIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$resetIfConfiguredCalls): void {
                $resetIfConfiguredCalls[] = [$route, $key];
            });

        $response = new Response();
        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->expects($this->once())->method('respondToAccessTokenRequest')->willReturn($response);

        $controller = new AuthController($authServer, $this->createPsrFactory(), $rateLimiter, static::createStub(Connection::class));

        $request = Request::create('/api/oauth/token', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $request->request->set('username', $username);
        $request->request->set('grant_type', 'password');

        $controller->token($request);

        static::assertSame([[RateLimiter::OAUTH, $combinedKey]], $resetCalls);
        static::assertSame([
            [RateLimiter::OAUTH_USER, RateLimitKey::getIdentifierKey('admin')],
            [RateLimiter::OAUTH_CLIENT, $ip],
        ], $resetIfConfiguredCalls);
    }

    public function testClientGrantUsesSeparateCounters(): void
    {
        $response = new Response();
        $server = static::createStub(AuthorizationServer::class);
        $server->method('respondToAccessTokenRequest')->willReturn($response);

        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->once())->method('ensureAccepted')->with(RateLimiter::OAUTH, 'client-2001:db8::');
        $limiter->expects($this->once())->method('reset')->with(RateLimiter::OAUTH, 'client-2001:db8::');
        $limiter->expects($this->once())->method('ensureAcceptedIfConfigured')->with(RateLimiter::OAUTH_CLIENT, 'client-2001:db8::');
        $limiter->expects($this->once())->method('resetIfConfigured')->with(RateLimiter::OAUTH_CLIENT, 'client-2001:db8::');

        $controller = new AuthController($server, $this->createPsrFactory(), $limiter, static::createStub(Connection::class));
        $controller->token(Request::create('/api/oauth/token', 'POST', [
            'grant_type' => 'client_credentials',
            'username' => 'admin',
        ], server: ['REMOTE_ADDR' => '2001:db8::1']));
    }

    public function testMalformedUsernameIsLeftToOAuthValidation(): void
    {
        $server = $this->createMock(AuthorizationServer::class);
        $server->expects($this->once())->method('respondToAccessTokenRequest')
            ->willThrowException(OAuthServerException::invalidRequest('username'));

        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->once())->method('ensureAcceptedIfConfigured')->with(RateLimiter::OAUTH_CLIENT, 'client-10.0.0.1');
        $controller = new AuthController($server, $this->createPsrFactory(), $limiter, static::createStub(Connection::class));

        $this->expectException(OAuthServerException::class);
        $controller->token(Request::create('/api/oauth/token', 'POST', [
            'grant_type' => 'password',
            'username' => ['admin'],
        ], server: ['REMOTE_ADDR' => '10.0.0.1']));
    }

    public function testRateLimitThrowsApiException(): void
    {
        $rateLimiter = static::createStub(RateLimiter::class);
        $rateLimiter->method('ensureAccepted')
            ->willThrowException(new RateLimitExceededException(time() + 60));

        $controller = new AuthController(
            static::createStub(AuthorizationServer::class),
            $this->createPsrFactory(),
            $rateLimiter,
            static::createStub(Connection::class),
        );

        try {
            $controller->token(Request::create('/api/oauth/token', 'POST'));
            static::fail('A throttled login must throw an ApiException');
        } catch (ApiException $exception) {
            static::assertSame(ApiException::API_AUTH_THROTTLED, $exception->getErrorCode());
        }
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testRateLimitThrowsNotificationCodeUntilNextMajor(): void
    {
        $rateLimiter = static::createStub(RateLimiter::class);
        $rateLimiter->method('ensureAccepted')
            ->willThrowException(new RateLimitExceededException(time() + 60));

        $controller = new AuthController(
            static::createStub(AuthorizationServer::class),
            $this->createPsrFactory(),
            $rateLimiter,
            static::createStub(Connection::class),
        );

        try {
            $controller->token(Request::create('/api/oauth/token', 'POST'));
            static::fail('A throttled login must throw an ApiException');
        } catch (ApiException $exception) {
            static::assertSame(ApiException::API_NOTIFICATION_THROTTLED, $exception->getErrorCode());
        }
    }

    #[DataProvider('transactionalGrantTypes')]
    public function testCodeAndRefreshGrantsCommitAtomically(string $grantType): void
    {
        $response = new Response();
        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->expects($this->once())->method('respondToAccessTokenRequest')->willReturn($response);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->never())->method('rollBack');

        $controller = new AuthController($authServer, $this->createPsrFactory(), static::createStub(RateLimiter::class), $connection);
        $request = Request::create(
            '/api/oauth/token',
            'POST',
            server: ['CONTENT_TYPE' => 'application/x-json'],
            content: json_encode(['grant_type' => $grantType], \JSON_THROW_ON_ERROR),
        );

        $controller->token($request);
    }

    public function testOAuthErrorCommitsReplayRevocation(): void
    {
        $authServer = static::createStub(AuthorizationServer::class);
        $authServer->method('respondToAccessTokenRequest')
            ->willThrowException(OAuthServerException::invalidRefreshToken('Token has been revoked'));

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->never())->method('rollBack');

        $controller = new AuthController($authServer, $this->createPsrFactory(), static::createStub(RateLimiter::class), $connection);
        $request = Request::create('/api/oauth/token', 'POST', server: ['REMOTE_ADDR' => '10.0.0.1']);
        $request->request->set('grant_type', 'refresh_token');

        $this->expectException(OAuthServerException::class);
        $controller->token($request);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transactionalGrantTypes(): iterable
    {
        yield 'authorization code' => ['authorization_code'];
        yield 'refresh token' => ['refresh_token'];
    }

    private function createPsrFactory(): PsrHttpFactory
    {
        $factory = new Psr17Factory();

        return new PsrHttpFactory($factory, $factory, $factory, $factory);
    }
}
