<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Controller\AuthController;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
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
        $expectedUsernameKey = RateLimitKey::identifier('admin');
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

        $psrFactory = $this->createMock(PsrHttpFactory::class);
        $psrFactory->expects($this->once())->method('createRequest')->willReturn(new ServerRequest('POST', '/api/oauth/token'));
        $psrFactory->expects($this->once())->method('createResponse')->willReturn($response);

        $controller = new AuthController($authServer, $psrFactory, $rateLimiter, static::createStub(Connection::class));

        $request = new Request(server: ['REMOTE_ADDR' => $ip]);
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
        $combinedKey = RateLimitKey::identifier('admin') . '-' . $ip;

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

        $psrFactory = $this->createMock(PsrHttpFactory::class);
        $psrFactory->expects($this->once())->method('createRequest')->willReturn(new ServerRequest('POST', '/api/oauth/token'));
        $psrFactory->expects($this->once())->method('createResponse')->willReturn($response);

        $controller = new AuthController($authServer, $psrFactory, $rateLimiter, static::createStub(Connection::class));

        $request = new Request(server: ['REMOTE_ADDR' => $ip]);
        $request->request->set('username', $username);
        $request->request->set('grant_type', 'password');

        $controller->token($request);

        static::assertSame([[RateLimiter::OAUTH, $combinedKey]], $resetCalls);
        static::assertSame([
            [RateLimiter::OAUTH_USER, RateLimitKey::identifier('admin')],
            [RateLimiter::OAUTH_CLIENT, $ip],
        ], $resetIfConfiguredCalls);
    }

    public function testClientGrantUsesSeparateCounters(): void
    {
        $response = new Response();
        $server = static::createStub(AuthorizationServer::class);
        $server->method('respondToAccessTokenRequest')->willReturn($response);
        $factory = static::createStub(PsrHttpFactory::class);
        $factory->method('createRequest')->willReturn(new ServerRequest('POST', '/api/oauth/token'));
        $factory->method('createResponse')->willReturn($response);

        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->once())->method('ensureAccepted')->with(RateLimiter::OAUTH, 'client-2001:db8::');
        $limiter->expects($this->once())->method('reset')->with(RateLimiter::OAUTH, 'client-2001:db8::');
        $limiter->expects($this->once())->method('ensureAcceptedIfConfigured')->with(RateLimiter::OAUTH_CLIENT, 'client-2001:db8::');
        $limiter->expects($this->once())->method('resetIfConfigured')->with(RateLimiter::OAUTH_CLIENT, 'client-2001:db8::');

        $controller = new AuthController($server, $factory, $limiter, static::createStub(Connection::class));
        $controller->token(new Request(request: ['grant_type' => 'client_credentials', 'username' => 'admin'], server: ['REMOTE_ADDR' => '2001:db8::1']));
    }

    public function testRateLimitThrowsApiException(): void
    {
        $rateLimiter = static::createStub(RateLimiter::class);
        $rateLimiter->method('ensureAccepted')
            ->willThrowException(new RateLimitExceededException(time() + 60));

        $controller = new AuthController(
            static::createStub(AuthorizationServer::class),
            static::createStub(PsrHttpFactory::class),
            $rateLimiter,
            static::createStub(Connection::class),
        );

        $this->expectException(ApiException::class);

        $request = new Request(server: ['REMOTE_ADDR' => '10.0.0.1']);
        $request->request->set('username', 'admin');
        $controller->token($request);
    }

    #[DataProvider('transactionalGrantTypes')]
    public function testCodeAndRefreshGrantsCommitAtomically(string $grantType): void
    {
        $response = new Response();
        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->expects($this->once())->method('respondToAccessTokenRequest')->willReturn($response);

        $psrFactory = static::createStub(PsrHttpFactory::class);
        $psrFactory->method('createRequest')->willReturn(new ServerRequest('POST', '/api/oauth/token'));
        $psrFactory->method('createResponse')->willReturn($response);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->never())->method('rollBack');

        $controller = new AuthController($authServer, $psrFactory, static::createStub(RateLimiter::class), $connection);
        $request = new Request(server: ['REMOTE_ADDR' => '10.0.0.1']);
        $request->request->set('grant_type', $grantType);

        $controller->token($request);
    }

    public function testOAuthErrorCommitsReplayRevocation(): void
    {
        $response = new Response();
        $authServer = static::createStub(AuthorizationServer::class);
        $authServer->method('respondToAccessTokenRequest')
            ->willThrowException(OAuthServerException::invalidRefreshToken('Token has been revoked'));

        $psrFactory = static::createStub(PsrHttpFactory::class);
        $psrFactory->method('createRequest')->willReturn(new ServerRequest('POST', '/api/oauth/token'));
        $psrFactory->method('createResponse')->willReturn($response);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->never())->method('rollBack');

        $controller = new AuthController($authServer, $psrFactory, static::createStub(RateLimiter::class), $connection);
        $request = new Request(server: ['REMOTE_ADDR' => '10.0.0.1']);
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
}
