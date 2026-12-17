<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\AclToken;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleEntity;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\App\AclToken\AppAclTokenIssuer;
use Shopware\Core\Framework\App\AclToken\IssuedAppAclToken;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\ShopId\ShopId;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppAclTokenIssuer::class)]
class AppAclTokenIssuerTest extends TestCase
{
    use ClockSensitiveTrait;

    private const APP_SECRET = 'an-app-secret-with-at-least-256-bits';
    private const USER_ID = '0195e0a1b2c37d4e8f9a0b1c2d3e4f50';
    private const APP_INTEGRATION_ID = '0195e0a1b2c37d4e8f9a0b1c2d3e4f51';
    private const APP_PRIVILEGES = ['product:read', 'order:read', 'customer:read'];

    public function testRejectsContextWithoutAdminApiSource(): void
    {
        $issuer = $this->createIssuer($this->createApp());

        $this->expectExceptionObject(AppException::invalidContextSource(AdminApiSource::class, SystemSource::class));

        $issuer->issue('SwagExample', Context::createDefaultContext());
    }

    public function testRejectsIntegrationWithoutUser(): void
    {
        $issuer = $this->createIssuer($this->createApp());
        $source = new AdminApiSource(null, self::APP_INTEGRATION_ID);

        $this->expectExceptionObject(AppException::missingUserInContextSource(AdminApiSource::class));

        $issuer->issue('SwagExample', new Context($source));
    }

    public function testRejectsUserWithoutAccessToTheApp(): void
    {
        $issuer = $this->createIssuer($this->createApp());
        $source = new AdminApiSource(self::USER_ID);
        $source->setPermissions(['product:read', 'app.AnotherApp']);

        $this->expectExceptionObject(ApiException::missingPrivileges(['app.SwagExample']));

        $issuer->issue('SwagExample', new Context($source));
    }

    public function testRejectsUnknownApp(): void
    {
        $issuer = $this->createIssuer();

        $this->expectExceptionObject(AppException::appNotFoundByName('SwagExample'));

        $issuer->issue('SwagExample', $this->createAdminUserContext());
    }

    public function testRejectsInactiveApp(): void
    {
        $app = $this->createApp();
        $app->setActive(false);
        $issuer = $this->createIssuer($app);

        $this->expectExceptionObject(AppException::appNotFoundByName('SwagExample'));

        $issuer->issue('SwagExample', $this->createAdminUserContext());
    }

    public function testRejectsIntegrationOfAnotherApp(): void
    {
        $issuer = $this->createIssuer($this->createApp());
        $source = new AdminApiSource(self::USER_ID, Uuid::randomHex());
        $source->setPermissions(self::APP_PRIVILEGES);

        $this->expectExceptionObject(AppException::missingIntegration());

        $issuer->issue('SwagExample', new Context($source));
    }

    public function testRejectsIntegrationAskingForAnUnknownApp(): void
    {
        $issuer = $this->createIssuer();
        $source = new AdminApiSource(self::USER_ID, self::APP_INTEGRATION_ID);
        $source->setPermissions(self::APP_PRIVILEGES);

        $this->expectExceptionObject(AppException::missingIntegration());

        $issuer->issue('UnknownApp', new Context($source));
    }

    public function testRejectsAppWithoutSecret(): void
    {
        $app = $this->createApp();
        $app->setAppSecret(null);
        $issuer = $this->createIssuer($app);

        $this->expectExceptionObject(AppException::appSecretMissing('SwagExample'));

        $issuer->issue('SwagExample', $this->createAdminUserContext());
    }

    public function testAdminUserGetsATokenWithAllAppPrivileges(): void
    {
        self::mockTime('2026-12-02 10:00:00 UTC');
        $issuer = $this->createIssuer($this->createApp());

        $issued = $issuer->issue('SwagExample', $this->createAdminUserContext());

        $claims = $this->decodeVerifiedClaims($issued);
        static::assertSame('shop-id', $claims['iss']);
        static::assertSame('app:SwagExample', $claims['aud']);
        static::assertSame(self::USER_ID, $claims['sub']);
        static::assertSame(1796205600, $claims['iat']);
        static::assertSame(1796205600, $claims['nbf']);
        static::assertSame(1796205900, $claims['exp']);
        static::assertTrue(Uuid::isValid($claims['jti']));
        static::assertSame('shop-id', $claims['shopId']);
        static::assertSame('https://shop.example', $claims['shopUrl']);
        static::assertSame('SwagExample', $claims['appName']);
        static::assertSame('1.2.3', $claims['appVersion']);
        static::assertSame(self::APP_INTEGRATION_ID, $claims['integrationId']);
        static::assertSame(self::APP_PRIVILEGES, $claims['permissions']);

        static::assertSame('2026-12-02T10:05:00+00:00', $issued->expiresAt->format(\DateTimeInterface::ATOM));
    }

    /**
     * @param list<string> $userPermissions
     */
    #[DataProvider('appAccessPrivilegeProvider')]
    public function testRegularUserGetsOnlyPrivilegesSharedWithTheApp(array $userPermissions): void
    {
        $issuer = $this->createIssuer($this->createApp());
        $source = new AdminApiSource(self::USER_ID);
        $source->setPermissions($userPermissions);

        $issued = $issuer->issue('SwagExample', new Context($source));

        static::assertSame(['order:read', 'customer:read'], $this->decodeVerifiedClaims($issued)['permissions']);
    }

    public static function appAccessPrivilegeProvider(): \Generator
    {
        yield 'access granted for this app' => [['app.SwagExample', 'order:read', 'customer:read', 'category:read']];

        yield 'access granted for all apps' => [['app.all', 'order:read', 'customer:read', 'category:read']];
    }

    public function testUserSharingNoPrivilegeWithTheAppGetsAnEmptyPermissionList(): void
    {
        $issuer = $this->createIssuer($this->createApp());
        $source = new AdminApiSource(self::USER_ID);
        $source->setPermissions(['app.SwagExample', 'category:read']);

        $issued = $issuer->issue('SwagExample', new Context($source));

        static::assertSame([], $this->decodeVerifiedClaims($issued)['permissions']);
    }

    public function testAppIntegrationActingForAUserGetsThePermissionsOfItsContext(): void
    {
        $issuer = $this->createIssuer($this->createApp());
        $source = new AdminApiSource(self::USER_ID, self::APP_INTEGRATION_ID);
        $source->setPermissions(['order:read']);

        $issued = $issuer->issue('SwagExample', new Context($source));

        $claims = $this->decodeVerifiedClaims($issued);
        static::assertSame(self::USER_ID, $claims['sub']);
        static::assertSame(['order:read'], $claims['permissions']);
    }

    public function testAppIntegrationActingForAUserGetsTheDefaultUserPrivilegesTheAppHolds(): void
    {
        $app = $this->createApp();
        $app->getAclRole()?->setPrivileges(['order:read', 'language:read', 'currency:read']);
        $issuer = $this->createIssuer($app);
        $source = new AdminApiSource(self::USER_ID, self::APP_INTEGRATION_ID);
        $source->setPermissions(['order:read']);

        $issued = $issuer->issue('SwagExample', new Context($source));

        static::assertSame(
            ['order:read', 'language:read', 'currency:read'],
            $this->decodeVerifiedClaims($issued)['permissions']
        );
    }

    public function testTokenCarriesTheStoredAppNameInsteadOfTheRequestedSpelling(): void
    {
        $issuer = $this->createIssuer($this->createApp());

        $issued = $issuer->issue('swagexample', $this->createAdminUserContext());

        $claims = $this->decodeVerifiedClaims($issued);
        static::assertSame('app:SwagExample', $claims['aud']);
        static::assertSame('SwagExample', $claims['appName']);
    }

    private function createIssuer(AppEntity ...$apps): AppAclTokenIssuer
    {
        $shopIdProvider = static::createStub(ShopIdProvider::class);
        $shopIdProvider->method('getShopId')->willReturn(ShopId::v2('shop-id'));

        return new AppAclTokenIssuer(
            new StaticEntityRepository([new AppCollection($apps)]),
            $shopIdProvider,
            static::createStub(DataValidator::class),
            'https://shop.example',
        );
    }

    private function createApp(): AppEntity
    {
        $aclRole = new AclRoleEntity();
        $aclRole->setId(Uuid::randomHex());
        $aclRole->setPrivileges(self::APP_PRIVILEGES);

        $app = new AppEntity();
        $app->setId(Uuid::randomHex());
        $app->setName('SwagExample');
        $app->setVersion('1.2.3');
        $app->setActive(true);
        $app->setAppSecret(self::APP_SECRET);
        $app->setIntegrationId(self::APP_INTEGRATION_ID);
        $app->setAclRole($aclRole);

        return $app;
    }

    private function createAdminUserContext(): Context
    {
        $source = new AdminApiSource(self::USER_ID);
        $source->setIsAdmin(true);

        return new Context($source);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeVerifiedClaims(IssuedAppAclToken $issued): array
    {
        static::assertNotSame('', $issued->token);

        $token = (new Parser(new JoseEncoder()))->parse($issued->token);
        static::assertTrue(
            (new Validator())->validate($token, new SignedWith(new Sha256(), InMemory::plainText(self::APP_SECRET))),
            'The token is not signed with the app secret using HS256.'
        );

        $encodedClaims = explode('.', $issued->token)[1];
        $claims = json_decode((new JoseEncoder())->base64UrlDecode($encodedClaims), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($claims);

        return $claims;
    }
}
