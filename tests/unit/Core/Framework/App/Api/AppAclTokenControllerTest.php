<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Api;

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
use Shopware\Core\Framework\App\Api\AppAclTokenController;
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
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppAclTokenController::class)]
class AppAclTokenControllerTest extends TestCase
{
    use ClockSensitiveTrait;

    private const APP_SECRET = 'an-app-secret-with-at-least-256-bits';
    private const USER_ID = '0195e0a1b2c37d4e8f9a0b1c2d3e4f50';
    private const APP_INTEGRATION_ID = '0195e0a1b2c37d4e8f9a0b1c2d3e4f51';
    private const APP_PRIVILEGES = ['product:read', 'order:read', 'customer:read'];

    public function testRejectsContextWithoutAdminApiSource(): void
    {
        $controller = $this->createController($this->createApp());

        $this->expectExceptionObject(AppException::invalidContextSource(AdminApiSource::class, SystemSource::class));

        $controller->generate('SwagExample', Context::createDefaultContext());
    }

    public function testRejectsIntegrationWithoutUser(): void
    {
        $controller = $this->createController($this->createApp());
        $source = new AdminApiSource(null, self::APP_INTEGRATION_ID);

        $this->expectExceptionObject(AppException::missingUserInContextSource(AdminApiSource::class));

        $controller->generate('SwagExample', new Context($source));
    }

    public function testRejectsUserWithoutAccessToTheApp(): void
    {
        $controller = $this->createController($this->createApp());
        $source = new AdminApiSource(self::USER_ID);
        $source->setPermissions(['product:read', 'app.AnotherApp']);

        $this->expectExceptionObject(ApiException::missingPrivileges(['app.SwagExample']));

        $controller->generate('SwagExample', new Context($source));
    }

    public function testRejectsUnknownApp(): void
    {
        $controller = $this->createController();

        $this->expectExceptionObject(AppException::appNotFoundByName('SwagExample'));

        $controller->generate('SwagExample', $this->createAdminUserContext());
    }

    public function testRejectsInactiveApp(): void
    {
        $app = $this->createApp();
        $app->setActive(false);
        $controller = $this->createController($app);

        $this->expectExceptionObject(AppException::appNotFoundByName('SwagExample'));

        $controller->generate('SwagExample', $this->createAdminUserContext());
    }

    public function testRejectsIntegrationOfAnotherApp(): void
    {
        $controller = $this->createController($this->createApp());
        $source = new AdminApiSource(self::USER_ID, Uuid::randomHex());
        $source->setPermissions(self::APP_PRIVILEGES);

        $this->expectExceptionObject(AppException::missingIntegration());

        $controller->generate('SwagExample', new Context($source));
    }

    public function testRejectsIntegrationAskingForAnUnknownApp(): void
    {
        $controller = $this->createController();
        $source = new AdminApiSource(self::USER_ID, self::APP_INTEGRATION_ID);
        $source->setPermissions(self::APP_PRIVILEGES);

        $this->expectExceptionObject(AppException::missingIntegration());

        $controller->generate('UnknownApp', new Context($source));
    }

    public function testRejectsAppWithoutSecret(): void
    {
        $app = $this->createApp();
        $app->setAppSecret(null);
        $controller = $this->createController($app);

        $this->expectExceptionObject(AppException::appSecretMissing('SwagExample'));

        $controller->generate('SwagExample', $this->createAdminUserContext());
    }

    public function testAdminUserGetsATokenWithAllAppPrivileges(): void
    {
        self::mockTime('2026-12-02 10:00:00 UTC');
        $controller = $this->createController($this->createApp());

        $response = $controller->generate('SwagExample', $this->createAdminUserContext());

        $claims = $this->decodeVerifiedClaims($response);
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

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame('2026-12-02T10:05:00+00:00', $body['expiresAt']);
    }

    /**
     * @param list<string> $userPermissions
     */
    #[DataProvider('appAccessPrivilegeProvider')]
    public function testRegularUserGetsOnlyPrivilegesSharedWithTheApp(array $userPermissions): void
    {
        $controller = $this->createController($this->createApp());
        $source = new AdminApiSource(self::USER_ID);
        $source->setPermissions($userPermissions);

        $response = $controller->generate('SwagExample', new Context($source));

        static::assertSame(['order:read', 'customer:read'], $this->decodeVerifiedClaims($response)['permissions']);
    }

    public static function appAccessPrivilegeProvider(): \Generator
    {
        yield 'access granted for this app' => [['app.SwagExample', 'order:read', 'customer:read', 'category:read']];

        yield 'access granted for all apps' => [['app.all', 'order:read', 'customer:read', 'category:read']];
    }

    public function testUserSharingNoPrivilegeWithTheAppGetsAnEmptyPermissionList(): void
    {
        $controller = $this->createController($this->createApp());
        $source = new AdminApiSource(self::USER_ID);
        $source->setPermissions(['app.SwagExample', 'category:read']);

        $response = $controller->generate('SwagExample', new Context($source));

        static::assertSame([], $this->decodeVerifiedClaims($response)['permissions']);
    }

    public function testAppIntegrationActingForAUserGetsThePermissionsOfItsContext(): void
    {
        $controller = $this->createController($this->createApp());
        $source = new AdminApiSource(self::USER_ID, self::APP_INTEGRATION_ID);
        $source->setPermissions(['order:read']);

        $response = $controller->generate('SwagExample', new Context($source));

        $claims = $this->decodeVerifiedClaims($response);
        static::assertSame(self::USER_ID, $claims['sub']);
        static::assertSame(['order:read'], $claims['permissions']);
    }

    public function testAppIntegrationActingForAUserGetsTheDefaultUserPrivilegesTheAppHolds(): void
    {
        $app = $this->createApp();
        $app->getAclRole()?->setPrivileges(['order:read', 'language:read', 'currency:read']);
        $controller = $this->createController($app);
        $source = new AdminApiSource(self::USER_ID, self::APP_INTEGRATION_ID);
        $source->setPermissions(['order:read']);

        $response = $controller->generate('SwagExample', new Context($source));

        static::assertSame(
            ['order:read', 'language:read', 'currency:read'],
            $this->decodeVerifiedClaims($response)['permissions']
        );
    }

    public function testTokenCarriesTheStoredAppNameInsteadOfTheRequestedSpelling(): void
    {
        $controller = $this->createController($this->createApp());

        $response = $controller->generate('swagexample', $this->createAdminUserContext());

        $claims = $this->decodeVerifiedClaims($response);
        static::assertSame('app:SwagExample', $claims['aud']);
        static::assertSame('SwagExample', $claims['appName']);
    }

    private function createController(AppEntity ...$apps): AppAclTokenController
    {
        $shopIdProvider = static::createStub(ShopIdProvider::class);
        $shopIdProvider->method('getShopId')->willReturn(ShopId::v2('shop-id'));

        return new AppAclTokenController(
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
    private function decodeVerifiedClaims(JsonResponse $response): array
    {
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertIsString($body['token']);
        static::assertNotSame('', $body['token']);

        $token = (new Parser(new JoseEncoder()))->parse($body['token']);
        static::assertTrue(
            (new Validator())->validate($token, new SignedWith(new Sha256(), InMemory::plainText(self::APP_SECRET))),
            'The token is not signed with the app secret using HS256.'
        );

        $encodedClaims = explode('.', $body['token'])[1];
        $claims = json_decode((new JoseEncoder())->base64UrlDecode($encodedClaims), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($claims);

        return $claims;
    }
}
