<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\AuthorizationServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Controller\AuthController;
use Shopware\Core\Framework\Log\Package;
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
    public static function grants(): \Generator
    {
        yield 'password' => ['password', RateLimitKey::getIdentifierKey('admin')];
        yield 'refresh token' => ['refresh_token', 'client'];
        yield 'client credentials' => ['client_credentials', 'client'];
    }

    #[DataProvider('grants')]
    public function testUsesTheParsedGrantToSelectTheLimiterKey(string $grant, string $identifier): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted')->with(RateLimiter::OAUTH, $identifier . '-10.0.0.1');
        $rateLimiter->expects($this->once())->method('reset')->with(RateLimiter::OAUTH, $identifier . '-10.0.0.1');

        $response = new Response();
        $authorizationServer = $this->createMock(AuthorizationServer::class);
        $authorizationServer->method('respondToAccessTokenRequest')->willReturn($response);
        $factory = $this->createMock(PsrHttpFactory::class);
        $parsed = (new ServerRequest('POST', '/api/oauth/token'))->withParsedBody([
            'grant_type' => $grant,
            'username' => " \u{00A0}Admin\u{3000}  ",
        ]);
        $factory->method('createRequest')->willReturn($parsed);
        $factory->method('createResponse')->willReturn($response);
        $controller = new AuthController($authorizationServer, $factory, $rateLimiter, static::createStub(Connection::class));

        $controller->token(new Request(request: ['username' => 'different'], server: ['REMOTE_ADDR' => '10.0.0.1']));
    }
}
