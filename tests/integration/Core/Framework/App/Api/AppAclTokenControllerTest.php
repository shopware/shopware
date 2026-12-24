<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App\Api;

use Doctrine\DBAL\Connection;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Tests\Integration\Core\Framework\App\AppFixture;

/**
 * @internal
 */
#[Package('framework')]
class AppAclTokenControllerTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const APP_NAME = 'AclTokenApp';

    private const APP_SECRET = 'an-app-secret-with-at-least-32-characters';

    private const APP_PRIVILEGES = ['product:read', 'order:read', 'customer:read'];

    private Connection $connection;

    private AppFixture $appFixture;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->appFixture = new AppFixture(static::getContainer()->get('app.repository'));
    }

    public function testAdminUserGetsSignedTokenWithAllAppPrivileges(): void
    {
        $app = $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);
        $admin = TestUser::createNewAdminTestUser($this->connection);

        $browser = $this->browserAuthorizedAsUser($admin);
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $body = $this->assertSuccessfulResponse($browser);
        $token = $this->parseToken($body['token'], self::APP_SECRET);
        $shopId = static::getContainer()->get(ShopIdProvider::class)->getShopId()->id;
        $claims = $token->claims();

        static::assertSame($shopId, $claims->get('iss'));
        static::assertSame($shopId, $claims->get('shopId'));
        static::assertSame($admin->getUserId(), $claims->get('sub'));
        static::assertSame($_SERVER['APP_URL'], $claims->get('shopUrl'));
        static::assertSame(self::APP_NAME, $claims->get('appName'));
        static::assertSame($app->getVersion(), $claims->get('appVersion'));
        static::assertSame($app->getIntegrationId(), $claims->get('integrationId'));
        $tokenId = $claims->get('jti');
        static::assertIsString($tokenId);
        static::assertTrue(Uuid::isValid($tokenId));
        static::assertSame(self::APP_PRIVILEGES, $claims->get('permissions'));

        $payload = $this->rawPayload($body['token']);
        static::assertSame('app:' . self::APP_NAME, $payload['aud']);
        $issuedAt = $payload['iat'];
        $notBefore = $payload['nbf'];
        $expiresAt = $payload['exp'];
        static::assertIsInt($issuedAt);
        static::assertIsInt($notBefore);
        static::assertIsInt($expiresAt);
        static::assertSame(300, $expiresAt - $issuedAt);
        static::assertSame($expiresAt, (new \DateTimeImmutable($body['expiresAt']))->getTimestamp());
    }

    public function testUserWithAppPrivilegeGetsIntersectionOfAppAndUserPrivileges(): void
    {
        $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);
        $user = TestUser::createNewTestUser($this->connection, ['app.' . self::APP_NAME, 'product:read', 'customer:read', 'media:read']);

        $browser = $this->browserAuthorizedAsUser($user);
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $body = $this->assertSuccessfulResponse($browser);
        $token = $this->parseToken($body['token'], self::APP_SECRET);

        static::assertSame($user->getUserId(), $token->claims()->get('sub'));
        static::assertSame(['product:read', 'customer:read'], $token->claims()->get('permissions'));
    }

    public function testUserWithAllAppsPrivilegeIsAllowed(): void
    {
        $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);
        $user = TestUser::createNewTestUser($this->connection, ['app.all', 'order:read']);

        $browser = $this->browserAuthorizedAsUser($user);
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $body = $this->assertSuccessfulResponse($browser);
        $token = $this->parseToken($body['token'], self::APP_SECRET);

        static::assertSame(['order:read'], $token->claims()->get('permissions'));
    }

    public function testUserWithoutAppPrivilegeIsRejected(): void
    {
        $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);
        $user = TestUser::createNewTestUser($this->connection, ['product:read', 'order:read']);

        $browser = $this->browserAuthorizedAsUser($user);
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $this->assertErrorResponse($browser, 403, MissingPrivilegeException::MISSING_PRIVILEGE_ERROR);
    }

    public function testAppIntegrationActingForUserGetsIntersectionOfAppAndUserPrivileges(): void
    {
        $app = $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);
        $user = TestUser::createNewTestUser($this->connection, ['app.' . self::APP_NAME, 'order:read', 'customer:read', 'media:read']);

        $browser = $this->browserAuthorizedAsIntegration($app, $user->getUserId());
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $body = $this->assertSuccessfulResponse($browser);
        $token = $this->parseToken($body['token'], self::APP_SECRET);

        static::assertSame($user->getUserId(), $token->claims()->get('sub'));
        static::assertSame(['order:read', 'customer:read'], $token->claims()->get('permissions'));
    }

    public function testAppIntegrationActingForAdminUserGetsAllAppPrivileges(): void
    {
        $app = $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);
        $admin = TestUser::createNewAdminTestUser($this->connection);

        $browser = $this->browserAuthorizedAsIntegration($app, $admin->getUserId());
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $body = $this->assertSuccessfulResponse($browser);
        $token = $this->parseToken($body['token'], self::APP_SECRET);

        static::assertSame($admin->getUserId(), $token->claims()->get('sub'));
        static::assertSame(self::APP_PRIVILEGES, $token->claims()->get('permissions'));
    }

    public function testUserAndAppIntegrationGetTheSamePermissionsForADefaultUserPrivilege(): void
    {
        $app = $this->createApp(self::APP_NAME, ['product:read', 'currency:read', 'order:read']);
        $user = TestUser::createNewTestUser($this->connection, ['app.' . self::APP_NAME, 'product:read']);

        $userBrowser = $this->browserAuthorizedAsUser($user);
        $userBrowser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));
        $tokenForUser = $this->parseToken($this->assertSuccessfulResponse($userBrowser)['token'], self::APP_SECRET);

        $integrationBrowser = $this->browserAuthorizedAsIntegration($app, $user->getUserId());
        $integrationBrowser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));
        $tokenForIntegration = $this->parseToken($this->assertSuccessfulResponse($integrationBrowser)['token'], self::APP_SECRET);

        static::assertSame(['product:read', 'currency:read'], $tokenForUser->claims()->get('permissions'));
        static::assertSame(['product:read', 'currency:read'], $tokenForIntegration->claims()->get('permissions'));
    }

    public function testAppIntegrationWithoutUserHeaderIsRejected(): void
    {
        $app = $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);

        $browser = $this->browserAuthorizedAsIntegration($app);
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $this->assertErrorResponse($browser, 403, AppException::MISSING_USER_IN_CONTEXT_SOURCE);
    }

    public function testAppIntegrationActingForUserWithoutAppAccessIsRejected(): void
    {
        $app = $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);
        $user = TestUser::createNewTestUser($this->connection, ['product:read', 'order:read']);

        $browser = $this->browserAuthorizedAsIntegration($app, $user->getUserId());
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $expectedCode = Feature::isActive('v6.8.0.0')
            ? RoutingException::MISSING_PRIVILEGE
            : MissingPrivilegeException::MISSING_PRIVILEGE_ERROR;
        $this->assertErrorResponse($browser, 403, $expectedCode);
    }

    public function testIntegrationOfAnotherAppIsRejected(): void
    {
        $this->createApp(self::APP_NAME, self::APP_PRIVILEGES);
        $otherApp = $this->createApp('OtherAclTokenApp', ['product:read']);
        $admin = TestUser::createNewAdminTestUser($this->connection);

        $browser = $this->browserAuthorizedAsIntegration($otherApp, $admin->getUserId());
        $browser->jsonRequest('POST', $this->tokenUrl(self::APP_NAME));

        $this->assertErrorResponse($browser, 403, AppException::INTEGRATION_MISSING);
    }

    /**
     * @param list<string> $privileges
     */
    private function createApp(string $name, array $privileges): AppEntity
    {
        return $this->appFixture->createAppFromData([
            'name' => $name,
            'appSecret' => self::APP_SECRET,
            'aclRole' => ['name' => $name, 'privileges' => $privileges],
        ]);
    }

    private function tokenUrl(string $appName): string
    {
        return '/api/app-system/' . $appName . '/acl-token';
    }

    private function browserAuthorizedAsUser(TestUser $user): TestBrowser
    {
        $browser = $this->createClient(authorized: false);
        $user->authorizeBrowser($browser);

        return $browser;
    }

    private function browserAuthorizedAsIntegration(AppEntity $app, ?string $userId = null): TestBrowser
    {
        $browser = $this->createClient(authorized: false);
        $this->authorizeBrowserWithIntegration($browser, $app->getIntegrationId());

        if ($userId !== null) {
            $browser->setServerParameter('HTTP_' . str_replace('-', '_', strtoupper(PlatformRequest::HEADER_APP_USER_ID)), $userId);
        }

        return $browser;
    }

    /**
     * @return array{token: non-empty-string, expiresAt: string}
     */
    private function assertSuccessfulResponse(TestBrowser $browser): array
    {
        $content = (string) $browser->getResponse()->getContent();
        static::assertSame(200, $browser->getResponse()->getStatusCode(), $content);

        $body = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertIsString($body['token']);
        static::assertNotSame('', $body['token']);
        static::assertIsString($body['expiresAt']);

        return ['token' => $body['token'], 'expiresAt' => $body['expiresAt']];
    }

    private function assertErrorResponse(TestBrowser $browser, int $status, string $code): void
    {
        $content = (string) $browser->getResponse()->getContent();
        static::assertSame($status, $browser->getResponse()->getStatusCode(), $content);

        $body = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame($code, $body['errors'][0]['code'] ?? null, $content);
    }

    /**
     * @return array<string, mixed>
     */
    private function rawPayload(string $jwt): array
    {
        $payload = json_decode((new JoseEncoder())->base64UrlDecode(explode('.', $jwt)[1]), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($payload);

        return $payload;
    }

    /**
     * @param non-empty-string $jwt
     * @param non-empty-string $secret
     */
    private function parseToken(string $jwt, string $secret): UnencryptedToken
    {
        $token = (new Parser(new JoseEncoder()))->parse($jwt);
        static::assertInstanceOf(Plain::class, $token);
        static::assertTrue(
            (new Validator())->validate($token, new SignedWith(new Sha256(), InMemory::plainText($secret)))
        );

        return $token;
    }
}
