<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Api\Mfa\TotpPasswordGrant;
use Shopware\Core\Framework\Api\OAuth\User\User;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TotpPasswordGrant::class)]
class TotpPasswordGrantTest extends TestCase
{
    public function testValidPasswordCannotBypassSecondFactor(): void
    {
        $id = Uuid::randomHex();
        $users = static::createStub(UserRepositoryInterface::class);
        $users->method('getUserEntityByUserCredentials')->willReturn(new User($id));
        $client = static::createStub(ClientEntityInterface::class);
        $client->method('isConfidential')->willReturn(false);
        $clients = static::createStub(ClientRepositoryInterface::class);
        $clients->method('getClientEntity')->willReturn($client);
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->once())->method('authenticate')->with($id, static::arrayHasKey('password'))->willThrowException(new MfaChallenge('mfa_required'));
        $grant = new TotpPasswordGrant($users, static::createStub(RefreshTokenRepositoryInterface::class), $mfa);
        $grant->setClientRepository($clients);
        $grant->setScopeRepository(static::createStub(ScopeRepositoryInterface::class));
        $request = (new ServerRequest('POST', '/api/oauth/token'))->withParsedBody(['username' => 'user', 'password' => 'password', 'client_id' => 'administration']);
        $this->expectException(MfaChallenge::class);
        $grant->respondToAccessTokenRequest($request, new BearerTokenResponse(), new \DateInterval('PT10M'));
    }
}
