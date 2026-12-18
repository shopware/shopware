<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\OAuth;

use Lcobucci\JWT\UnencryptedToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\OAuth\AccessToken;
use Shopware\Core\Framework\Api\OAuth\Client\ApiClient;
use Shopware\Core\Framework\Api\OAuth\FakeCryptKey;
use Shopware\Core\Framework\Api\OAuth\JWTConfigurationFactory;
use Shopware\Core\Framework\Api\OAuth\Scope\WriteScope;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AccessToken::class)]
class AccessTokenTest extends TestCase
{
    public function testToken(): void
    {
        $client = new ApiClient('administration', true, 'test', true);
        $token = new AccessToken(
            $client,
            [],
            'test'
        );

        static::assertSame('test', $token->getUserIdentifier());
        static::assertSame('administration', $token->getClient()->getIdentifier());
        static::assertCount(0, $token->getScopes());

        $config = JWTConfigurationFactory::createJWTConfiguration();
        $token->addScope(new WriteScope());
        $token->setClient($client);
        $token->setPrivateKey(new FakeCryptKey($config));
        $token->setIdentifier('administration');
        static::assertSame('administration', $token->getIdentifier());
        static::assertSame($client, $token->getClient());
        $token->setExpiryDateTime(new \DateTimeImmutable());

        static::assertNotSame('', $token->toString());
    }

    public function testLoginMethodIsInternalRefreshMetadata(): void
    {
        $token = new AccessToken(new ApiClient('administration', true, 'test', true), [new WriteScope()], 'user-id');
        $token->setPrivateKey(new FakeCryptKey(JWTConfigurationFactory::createJWTConfiguration()));
        $token->setIdentifier('token-id');
        $token->setExpiryDateTime(new \DateTimeImmutable('+10 minutes'));
        static::assertNull($token->getLoginMethod());
        $token->setLoginMethod('totp');
        static::assertSame('totp', $token->getLoginMethod());
        static::assertFalse($this->parse($token->toString())->claims()->has('login_method'));
    }

    public function testResourceIsAddedAsSecondAudience(): void
    {
        $config = JWTConfigurationFactory::createJWTConfiguration();
        $token = new AccessToken(new ApiClient('shopware-cli', false, 'Shopware CLI', false), [new WriteScope()], 'user-id');
        $token->setPrivateKey(new FakeCryptKey($config));
        $token->setIdentifier('token-id');
        $token->setExpiryDateTime(new \DateTimeImmutable('+10 minutes'));

        static::assertSame(['shopware-cli'], $this->parse($token->toString())->claims()->get('aud'));

        $token->setResource('https://shop.example/api/_mcp');
        static::assertSame('https://shop.example/api/_mcp', $token->getResource());

        $claims = $this->parse($token->toString())->claims();
        static::assertSame(['shopware-cli', 'https://shop.example/api/_mcp'], $claims->get('aud'));
        static::assertSame('user-id', $claims->get('sub'));
        static::assertSame('token-id', $claims->get('jti'));
        static::assertSame(['write'], $claims->get('scopes'));
    }

    private function parse(string $jwt): UnencryptedToken
    {
        static::assertNotSame('', $jwt);
        $token = JWTConfigurationFactory::createJWTConfiguration()->parser()->parse($jwt);
        static::assertInstanceOf(UnencryptedToken::class, $token);

        return $token;
    }
}
