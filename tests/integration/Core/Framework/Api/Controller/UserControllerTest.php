<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Controller\SyncController;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Api\OAuth\Scope\UserVerifiedScope;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\System\User\UserException;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Framework\App\AppFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class UserControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    protected function tearDown(): void
    {
        $this->resetBrowser();
    }

    public function testMe(): void
    {
        $url = '/api/_info/me';
        $client = $this->getBrowser();
        $client->request('GET', $url);

        static::assertSame(200, $client->getResponse()->getStatusCode());

        $content = json_decode((string) $client->getResponse()->getContent(), true);

        static::assertArrayHasKey('attributes', $content['data']);
        static::assertSame('user', $content['data']['type']);
        static::assertSame('admin@example.com', $content['data']['attributes']['email']);
        static::assertNotNull($content['data']['relationships']['avatarMedia']);
    }

    public function testCreateUser(): void
    {
        $client = $this->getBrowser();
        $data = [
            'email' => 'foo@bar.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'foobar',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
        ];

        $client->request('POST', '/api/user', $data);

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());

        $content = json_decode((string) $response->getContent(), true);
        static::assertArrayHasKey('errors', $content);
        static::assertSame('This access token does not have the scope "user-verified" to process this Request', $content['errors'][0]['detail']);

        static::getContainer()->get(Connection::class)
            ->executeStatement('DELETE FROM user WHERE email = \'admin@example.com\'');

        $this->kernelBrowser = null;
        $client = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);
        $client->request('POST', '/api/user', $data);

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());

        $adminFlag = static::getContainer()->get(Connection::class)
            ->fetchOne(
                'SELECT admin FROM user WHERE username = :username',
                ['username' => 'foobar']
            );

        static::assertNotNull($adminFlag);
        static::assertSame(0, (int) $adminFlag);
    }

    public function testRemoveRoleAssignment(): void
    {
        $ids = new IdsCollection();

        $user = [
            'id' => $ids->get('user'),
            'email' => 'foo@bar.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'foobar',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'aclRoles' => [
                ['id' => $ids->get('role-1'), 'name' => 'role-1'],
                ['id' => $ids->get('role-2'), 'name' => 'role-2'],
            ],
        ];

        static::getContainer()->get('user.repository')
            ->create([$user], Context::createDefaultContext());

        $client = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);
        $client->request('DELETE', '/api/user/' . $ids->get('user') . '/acl-roles/' . $ids->get('role-1'));

        $response = $client->getResponse();
        $content = json_decode((string) $response->getContent(), true);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), print_r($content, true));

        $assigned = static::getContainer()->get(Connection::class)
            ->fetchAllAssociative(
                'SELECT LOWER(HEX(acl_role_id)) as id FROM acl_user_role WHERE user_id = :id',
                ['id' => Uuid::fromHexToBytes($ids->get('user'))]
            );

        $assigned = array_column($assigned, 'id');
        static::assertSame(array_values($ids->getList(['role-2'])), $assigned);
    }

    public function testAddRoleAssignment(): void
    {
        $ids = new IdsCollection();

        $user = [
            'id' => $ids->get('user'),
            'email' => 'foo@bar.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'foobar',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'aclRoles' => [],
        ];

        static::getContainer()->get('user.repository')
            ->create([$user], Context::createDefaultContext());

        $client = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);
        $client->request(
            'PATCH',
            '/api/user/' . $ids->get('user'),
            [
                'aclRoles' => [
                    ['id' => $ids->get('role-1'), 'name' => 'role-1'],
                    ['id' => $ids->get('role-2'), 'name' => 'role-2'],
                ],
            ]
        );

        $response = $client->getResponse();
        $content = json_decode((string) $response->getContent(), true);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), print_r($content, true));

        $assigned = static::getContainer()->get(Connection::class)
            ->fetchAllAssociative(
                'SELECT LOWER(HEX(acl_role_id)) as id FROM acl_user_role WHERE user_id = :id ORDER BY acl_role_id ASC',
                ['id' => Uuid::fromHexToBytes($ids->get('user'))]
            );

        $assigned = array_column($assigned, 'id');
        $expectedIds = $ids->getList(['role-1', 'role-2']);
        sort($expectedIds);
        static::assertSame($expectedIds, $assigned);
    }

    public function testDeleteUser(): void
    {
        $id = Uuid::randomHex();

        $data = [
            'id' => $id,
            'email' => 'foo@bar.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'foobar',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
        ];

        static::getContainer()->get('user.repository')
            ->create([$data], Context::createDefaultContext());

        $client = $this->getBrowser();
        $client->request('DELETE', '/api/user/' . $id);
        $response = $client->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());

        $content = json_decode((string) $response->getContent(), true);
        static::assertArrayHasKey('errors', $content);
        static::assertSame('This access token does not have the scope "user-verified" to process this Request', $content['errors'][0]['detail']);

        static::getContainer()->get(Connection::class)
            ->executeStatement('DELETE FROM user WHERE email = \'admin@example.com\'');

        $this->kernelBrowser = null;
        $client = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);
        $client->request('DELETE', '/api/user/' . $id);

        $response = $client->getResponse();
        $content = json_decode((string) $response->getContent(), true);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), print_r($content, true));
    }

    public function testSetOwnProfileWithPermission(): void
    {
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user_change_me']);
        $this->getBrowser()->request('PATCH', '/api/_info/me', ['firstName' => 'newName']);
        $responsePatch = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_NO_CONTENT, $responsePatch->getStatusCode(), (string) $responsePatch->getContent());

        $this->getBrowser()->request('GET', '/api/_info/me');
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame('newName', json_decode((string) $response->getContent(), true)['data']['attributes']['firstName']);
    }

    public function testSetOwnProfileNoPermission(): void
    {
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], []);
        $this->getBrowser()->request('PATCH', '/api/_info/me');
        $response = $this->getBrowser()->getResponse();

        $content = (string) $response->getContent();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), $content);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, json_decode($content, true)['errors'][0]['code'], $content);
        static::assertSame(['user_change_me'], json_decode(json_decode($content, true)['errors'][0]['detail'], true)['missingPrivileges'], $content);
    }

    public function testSetOwnProfilePermissionButNotAllowedField(): void
    {
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user_change_me']);
        $this->getBrowser()->request('PATCH', '/api/_info/me', ['title' => 'newTitle']);
        $response = $this->getBrowser()->getResponse();

        $content = (string) $response->getContent();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), $content);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, json_decode($content, true)['errors'][0]['code'], $content);
        static::assertSame(['user:update'], json_decode(json_decode($content, true)['errors'][0]['detail'], true)['missingPrivileges'], $content);
    }

    /**
     * A self-service profile edit accepts `avatarMedia` only as an id link. Any nested payload,
     * including one nested inside the `extensions` container, must be rejected.
     *
     * @param array<string, mixed> $payload
     */
    #[DataProvider('nestedAvatarMediaPayloadProvider')]
    public function testSetOwnProfileRejectsNestedAvatarMediaWrite(array $payload): void
    {
        $browser = $this->getBrowser();
        $this->authorizeBrowser($browser, [UserVerifiedScope::IDENTIFIER], ['user_change_me']);

        $browser->jsonRequest('PATCH', '/api/_info/me', $payload);
        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(
            MissingPrivilegeException::MISSING_PRIVILEGE_ERROR,
            json_decode((string) $response->getContent(), true)['errors'][0]['code']
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function nestedAvatarMediaPayloadProvider(): iterable
    {
        yield 'via avatarMedia.user' => [[
            'avatarMedia' => ['id' => Uuid::randomHex(), 'user' => ['id' => Uuid::randomHex()]],
        ]];

        yield 'via avatarMedia.avatarUsers' => [[
            'avatarMedia' => ['id' => Uuid::randomHex(), 'avatarUsers' => [['id' => Uuid::randomHex()]]],
        ]];

        yield 'via avatarMedia.extensions.user' => [[
            'avatarMedia' => ['id' => Uuid::randomHex(), 'extensions' => ['user' => ['id' => Uuid::randomHex()]]],
        ]];

        yield 'via avatarMedia.extensions.avatarUsers' => [[
            'avatarMedia' => ['id' => Uuid::randomHex(), 'extensions' => ['avatarUsers' => [['id' => Uuid::randomHex()]]]],
        ]];
    }

    public function testSetOwnProfileCanUpdateAvatarViaMediaAssociation(): void
    {
        $browser = $this->getBrowser();
        $this->authorizeBrowser($browser, [UserVerifiedScope::IDENTIFIER], ['user_change_me']);

        $browser->request('GET', '/api/_info/me');
        $me = json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $userId = $me['data']['id'];
        static::assertIsString($userId);

        // Setting the avatar through the media association (not just avatarId) must keep working.
        $mediaId = Uuid::randomHex();
        $browser->jsonRequest('PATCH', '/api/_info/me', ['avatarMedia' => ['id' => $mediaId]]);
        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());

        $connection = static::getContainer()->get(Connection::class);
        static::assertSame(
            $mediaId,
            $connection->fetchOne('SELECT LOWER(HEX(avatar_id)) FROM `user` WHERE id = UNHEX(:id)', ['id' => $userId]),
            'The avatar media association must remain writable for self-service profile edits.'
        );
    }

    /**
     * `avatarMedia` may only carry an id, so an extra media field must be rejected and must not
     * reach the media entity.
     */
    public function testSetOwnProfileRejectsExtraMediaFieldsInAvatarMedia(): void
    {
        $browser = $this->getBrowser();
        $this->authorizeBrowser($browser, [UserVerifiedScope::IDENTIFIER], ['user_change_me']);

        $mediaId = Uuid::randomHex();
        static::getContainer()->get('media.repository')->create(
            [['id' => $mediaId, 'fileName' => 'original', 'title' => 'foreign media']],
            Context::createDefaultContext()
        );

        $browser->jsonRequest('PATCH', '/api/_info/me', [
            'avatarMedia' => ['id' => $mediaId, 'fileName' => 'changed'],
        ]);
        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(
            MissingPrivilegeException::MISSING_PRIVILEGE_ERROR,
            json_decode((string) $response->getContent(), true)['errors'][0]['code']
        );

        $connection = static::getContainer()->get(Connection::class);
        static::assertSame(
            'original',
            $connection->fetchOne('SELECT file_name FROM media WHERE id = UNHEX(:id)', ['id' => $mediaId]),
            'A self-service profile edit must not change the media entity.'
        );
    }

    public function testPreventChangeOfUSerWithoutPermission(): void
    {
        $ids = new IdsCollection();

        $user = [
            'id' => $ids->get('user'),
            'email' => 'foo@bar.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'foobar',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'aclRoles' => [],
        ];

        static::getContainer()->get('user.repository')
            ->create([$user], Context::createDefaultContext());

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user_change_me']);

        $this->getBrowser()->request('PATCH', '/api/_info/me', ['firstName' => 'newName', 'id' => $ids->get('user')]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testPreventCreateUserWithAdminFlagAsNonAdmin(): void
    {
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:create', 'user:update']);
        $client = $this->getBrowser();

        $data = [
            'email' => 'escalated@example.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'escalated',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'admin' => true,
        ];

        $client->jsonRequest('POST', '/api/user', $data);

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testPreventUpdateUserWithAdminFlagAsNonAdmin(): void
    {
        $ids = new IdsCollection();

        $user = [
            'id' => $ids->get('user'),
            'email' => 'target@example.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'target-user',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'admin' => false,
        ];

        static::getContainer()->get('user.repository')
            ->create([$user], Context::createDefaultContext());

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:create', 'user:update']);
        $client = $this->getBrowser();

        $client->jsonRequest(
            'PATCH',
            '/api/user/' . $ids->get('user'),
            ['admin' => true]
        );

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testPreventRoleManagerFromUpdatingNestedUserWithoutUserPrivilege(): void
    {
        $ids = new IdsCollection();

        static::getContainer()->get('user.repository')->create([[
            'id' => $ids->get('user'),
            'email' => 'target@example.com',
            'firstName' => 'Original',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'target-user',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
        ]], Context::createDefaultContext());

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['acl_role:create']);
        $client = $this->getBrowser();

        $client->jsonRequest('POST', '/api/acl-role', [
            'name' => 'role',
            'privileges' => [],
            'users' => [['id' => $ids->get('user'), 'firstName' => 'Changed']],
        ]);

        static::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        static::assertSame(
            'Original',
            static::getContainer()->get(Connection::class)->fetchOne(
                'SELECT first_name FROM user WHERE id = :id',
                ['id' => Uuid::fromHexToBytes($ids->get('user'))]
            )
        );
    }

    public function testPreventUpdateUserRolesAsNonAdmin(): void
    {
        $ids = new IdsCollection();

        $user = [
            'id' => $ids->get('user'),
            'email' => 'target@example.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'target-user',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
        ];

        static::getContainer()->get('user.repository')
            ->create([$user], Context::createDefaultContext());

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:update']);
        $client = $this->getBrowser();

        $client->jsonRequest(
            'PATCH',
            '/api/user/' . $ids->get('user'),
            ['aclRoles' => [['id' => $ids->get('role'), 'name' => 'role']]]
        );

        static::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
    }

    public function testUserManagerAssignsARoleWhosePrivilegesTheyHold(): void
    {
        $ids = new IdsCollection();
        $this->createRole($ids->get('role'), ['product:read']);

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:create', 'user:update', 'product:read']);
        $client = $this->getBrowser();

        $client->jsonRequest('POST', '/api/user', [
            'id' => $ids->get('user'),
            'email' => 'assigned@example.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'assigned-user',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'aclRoles' => [['id' => $ids->get('role')]],
        ]);

        static::assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        static::assertSame([$ids->get('role')], $this->fetchAssignedRoleIds($ids->get('user')));
    }

    public function testUserManagerAssignsARoleTheUserAlreadyHas(): void
    {
        $ids = new IdsCollection();
        $userId = $this->createUser(admin: false);
        $this->createRole($ids->get('role'), ['product:read']);
        static::getContainer()->get(Connection::class)->insert('acl_user_role', [
            'user_id' => Uuid::fromHexToBytes($userId),
            'acl_role_id' => Uuid::fromHexToBytes($ids->get('role')),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:update', 'product:read']);
        $client = $this->getBrowser();

        $client->jsonRequest('PATCH', '/api/user/' . $userId, ['aclRoles' => [['id' => $ids->get('role')]]]);

        static::assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        static::assertSame([$ids->get('role')], $this->fetchAssignedRoleIds($userId));
    }

    public function testNonAdminCannotAssignARoleToAnAdministrator(): void
    {
        $ids = new IdsCollection();
        $userId = $this->createUser(admin: true);
        $this->createRole($ids->get('role'), ['product:read']);

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:update', 'acl_user_role:create', 'product:read']);
        $client = $this->getBrowser();

        $client->jsonRequest('PATCH', '/api/user/' . $userId, ['aclRoles' => [['id' => $ids->get('role')]]]);

        static::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        static::assertSame([], $this->fetchAssignedRoleIds($userId));
    }

    public function testNonAdminCannotRemoveARoleFromAnAdministrator(): void
    {
        $ids = new IdsCollection();
        $userId = $this->createUser(admin: true);
        $this->createRole($ids->get('role'), ['product:read']);
        static::getContainer()->get(Connection::class)->insert('acl_user_role', [
            'user_id' => Uuid::fromHexToBytes($userId),
            'acl_role_id' => Uuid::fromHexToBytes($ids->get('role')),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:update', 'acl_user_role:delete']);
        $client = $this->getBrowser();

        $client->jsonRequest('DELETE', '/api/user/' . $userId . '/acl-roles/' . $ids->get('role'));

        static::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        static::assertSame([$ids->get('role')], $this->fetchAssignedRoleIds($userId));
    }

    public function testUserManagerRemovesARoleFromAUser(): void
    {
        $ids = new IdsCollection();
        $userId = $this->createUser(admin: false);
        $this->createRole($ids->get('role'), ['order:delete']);
        static::getContainer()->get(Connection::class)->insert('acl_user_role', [
            'user_id' => Uuid::fromHexToBytes($userId),
            'acl_role_id' => Uuid::fromHexToBytes($ids->get('role')),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:update']);
        $client = $this->getBrowser();

        $client->jsonRequest('DELETE', '/api/user/' . $userId . '/acl-roles/' . $ids->get('role'));

        static::assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        static::assertSame([], $this->fetchAssignedRoleIds($userId));
    }

    public function testCreateUserWithAdminFlagAsAdmin(): void
    {
        static::getContainer()->get(Connection::class)
            ->executeStatement('DELETE FROM user WHERE email = \'admin@example.com\'');

        $this->kernelBrowser = null;
        $client = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);

        $data = [
            'email' => 'new-admin@example.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => TestDefaults::HASHED_PASSWORD,
            'username' => 'new-admin',
            'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'admin' => true,
        ];

        $client->jsonRequest('POST', '/api/user', $data);

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());

        $adminFlag = static::getContainer()->get(Connection::class)
            ->fetchOne(
                'SELECT admin FROM user WHERE username = :username',
                ['username' => 'new-admin']
            );

        static::assertSame(1, (int) $adminFlag);
    }

    public function testLogoutRevokesRefreshTokens(): void
    {
        $client = $this->getBrowser();
        $connection = static::getContainer()->get(Connection::class);

        $userId = $connection->fetchOne('SELECT LOWER(HEX(id)) FROM user WHERE email = :email', ['email' => 'admin@example.com']);
        static::assertIsString($userId);

        $tokensBefore = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM refresh_token WHERE user_id = UNHEX(:userId)',
            ['userId' => $userId]
        );
        static::assertGreaterThan(0, $tokensBefore, 'Expected at least one refresh token before logout');

        $client->request('POST', '/api/_action/user/logout');
        static::assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode());

        $tokensAfter = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM refresh_token WHERE user_id = UNHEX(:userId)',
            ['userId' => $userId]
        );
        static::assertSame(0, $tokensAfter, 'Expected all refresh tokens to be revoked after logout');
    }

    public function testPreventUpdateAndDeleteOfOtherUserAsNonAdmin(): void
    {
        $userId = $this->createUser(admin: true);
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user:update', 'user:delete']);

        $this->getBrowser()->jsonRequest('PATCH', '/api/user/' . $userId, ['email' => 'attacker@example.com']);
        $this->assertUserChangeNotAllowed();

        $this->getBrowser()->jsonRequest('DELETE', '/api/user/' . $userId);
        $this->assertUserChangeNotAllowed();
    }

    public function testUpdateOwnUserAsNonAdmin(): void
    {
        $browser = $this->getBrowser();
        $this->authorizeBrowser($browser, [UserVerifiedScope::IDENTIFIER], ['user:update']);

        $browser->jsonRequest('PATCH', '/api/user/' . $this->getOwnUserId($browser), ['email' => 'self@example.com']);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testUpdateOtherUsersUsernameAsNonAdmin(): void
    {
        $userId = $this->createUser(admin: false);
        $browser = $this->getBrowser();
        $this->authorizeBrowser($browser, [UserVerifiedScope::IDENTIFIER], ['user:update']);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['username' => 'renamed-user']);

        static::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame('renamed-user', static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT username FROM user WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($userId)]
        ));
    }

    #[DataProvider('passwordTimestampWriters')]
    public function testPreventUpdatingPasswordTimestampThroughApi(bool $admin): void
    {
        $userId = $this->createUser(admin: false);
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER], $admin ? null : ['user:update']);
        $connection = static::getContainer()->get(Connection::class);
        $original = $connection->fetchOne('SELECT last_updated_password_at FROM user WHERE id = UNHEX(:id)', ['id' => $userId]);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['lastUpdatedPasswordAt' => null]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('write-protected', (string) $response->getContent());
        static::assertSame($original, $connection->fetchOne('SELECT last_updated_password_at FROM user WHERE id = UNHEX(:id)', ['id' => $userId]));
    }

    #[DataProvider('adminAccessFields')]
    public function testNonAdminCannotChangeAdminAccess(string $field, string|bool $value): void
    {
        $userId = $this->createUser(admin: true);
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER], ['user:update']);
        $connection = static::getContainer()->get(Connection::class);
        $original = $connection->fetchAssociative('SELECT username, active, first_name FROM user WHERE id = UNHEX(:id)', ['id' => $userId]);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['firstName' => 'Changed', $field => $value]);

        $this->assertUserChangeNotAllowed();
        static::assertSame($original, $connection->fetchAssociative('SELECT username, active, first_name FROM user WHERE id = UNHEX(:id)', ['id' => $userId]));
    }

    /**
     * @return iterable<string, array{string, string|bool}>
     */
    public static function adminAccessFields(): iterable
    {
        yield 'username' => ['username', 'renamed-admin'];
        yield 'active state' => ['active', false];
    }

    public function testNonAdminCanEditAdminProfileFields(): void
    {
        $userId = $this->createUser(admin: true);
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER], ['user:update']);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['firstName' => 'Changed', 'lastName' => 'Profile', 'timeZone' => 'Europe/Berlin']);

        static::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame(['first_name' => 'Changed', 'last_name' => 'Profile', 'time_zone' => 'Europe/Berlin'], static::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT first_name, last_name, time_zone FROM user WHERE id = UNHEX(:id)',
            ['id' => $userId]
        ));
    }

    public function testNonAdminCanRenameAndDeactivateRegularUser(): void
    {
        $userId = $this->createUser(admin: false);
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER], ['user:update']);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['username' => 'renamed-user', 'active' => false]);

        static::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $user = static::getContainer()->get('user.repository')->search(new Criteria([$userId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);
        static::assertSame('renamed-user', $user->getUsername());
        static::assertFalse($user->getActive());
    }

    public function testAdminCanRenameAndDeactivateAnotherAdmin(): void
    {
        $userId = $this->createUser(admin: true);
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['username' => 'renamed-admin', 'active' => false]);

        static::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $user = static::getContainer()->get('user.repository')->search(new Criteria([$userId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);
        static::assertSame('renamed-admin', $user->getUsername());
        static::assertFalse($user->getActive());
    }

    public function testNonAdminCannotChangeAdminAccessThroughRoleAssociation(): void
    {
        $userId = $this->createUser(admin: true);
        $roleId = Uuid::randomHex();
        static::getContainer()->get('acl_role.repository')->create([[
            'id' => $roleId,
            'name' => 'Managed role',
            'users' => [['id' => $userId]],
        ]], Context::createDefaultContext());
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER], ['acl_role:update', 'user:update', 'acl_user_role:create']);

        $browser->jsonRequest('PATCH', '/api/acl-role/' . $roleId, [
            'users' => [['id' => $userId, 'username' => 'renamed-admin', 'active' => false]],
        ]);

        $this->assertUserChangeNotAllowed();
        static::assertSame($userId, static::getContainer()->get(Connection::class)->fetchOne('SELECT username FROM user WHERE id = UNHEX(:id)', ['id' => $userId]));
    }

    /**
     * @param array<string, list<string>>|null $allowlist
     */
    #[DataProvider('mcpAllowlistWritePermissions')]
    public function testGenericUserUpdateRejectsMcpAllowlist(bool $withActionPrivilege, ?array $allowlist): void
    {
        $userId = $this->createUser(admin: false);
        $privileges = ['user:update'];
        if ($withActionPrivilege) {
            $privileges[] = 'api_action_user_mcp-allowlist';
        }
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER], $privileges);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, [
            'username' => 'updated-user',
            'mcpAllowlist' => $allowlist,
        ]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('write-protected', (string) $response->getContent());
        $user = static::getContainer()->get('user.repository')->search(new Criteria([$userId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);
        static::assertSame($userId, $user->getUsername());
        static::assertNull($user->getMcpAllowlist());
    }

    /**
     * @return iterable<string, array{bool, array<string, list<string>>|null}>
     */
    public static function mcpAllowlistWritePermissions(): iterable
    {
        yield 'setting without action privilege' => [false, ['tools' => ['shopware-entity-search']]];
        yield 'clearing without action privilege' => [false, null];
        yield 'setting with action privilege' => [true, ['tools' => ['shopware-entity-search']]];
        yield 'clearing with action privilege' => [true, null];
    }

    public function testGenericUserCreationRejectsMcpAllowlist(): void
    {
        $userId = Uuid::randomHex();
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER], ['user:create', 'user:update', 'api_action_user_mcp-allowlist']);
        $connection = static::getContainer()->get(Connection::class);

        $browser->jsonRequest('POST', '/api/user', [
            'id' => $userId,
            'username' => $userId,
            'email' => $userId . '@example.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => 'initial-password-123',
            'localeId' => $connection->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'mcpAllowlist' => ['tools' => ['shopware-entity-search']],
        ]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('write-protected', (string) $response->getContent());
        static::assertFalse($connection->fetchOne('SELECT id FROM user WHERE id = UNHEX(:id)', ['id' => $userId]));
    }

    public function testAdministratorCannotUpdateMcpAllowlistThroughGenericEndpoint(): void
    {
        $userId = $this->createUser(admin: false);
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);
        $allowlist = ['tools' => ['shopware-entity-search']];

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['mcpAllowlist' => $allowlist]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('write-protected', (string) $response->getContent());
        $user = static::getContainer()->get('user.repository')->search(new Criteria([$userId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);
        static::assertNull($user->getMcpAllowlist());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function passwordTimestampWriters(): iterable
    {
        yield 'administrator' => [true];
        yield 'non-admin user manager' => [false];
    }

    public function testPreventCreatingUserWithPasswordTimestamp(): void
    {
        $userId = Uuid::randomHex();
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);
        $connection = static::getContainer()->get(Connection::class);

        $browser->jsonRequest('POST', '/api/user', [
            'id' => $userId,
            'username' => $userId,
            'email' => $userId . '@example.com',
            'firstName' => 'Firstname',
            'lastName' => 'Lastname',
            'password' => 'initial-password-123',
            'localeId' => $connection->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
            'lastUpdatedPasswordAt' => '2000-01-01T00:00:00.000+00:00',
        ]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('write-protected', (string) $response->getContent());
        static::assertFalse($connection->fetchOne('SELECT id FROM user WHERE id = UNHEX(:id)', ['id' => $userId]));
    }

    public function testPasswordChangeUpdatesPasswordTimestamp(): void
    {
        $userId = $this->createUser(admin: false);
        $userRepository = static::getContainer()->get('user.repository');
        $user = $userRepository->search(new Criteria([$userId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);
        $before = $user->getLastUpdatedPasswordAt();
        static::assertNotNull($before);
        $browser = $this->getBrowser(true, [UserVerifiedScope::IDENTIFIER]);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['password' => 'changed-password-123']);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        $user = $userRepository->search(new Criteria([$userId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);
        static::assertNotNull($user->getLastUpdatedPasswordAt());
        static::assertGreaterThan($before->format('Uv'), $user->getLastUpdatedPasswordAt()->format('Uv'));
        static::assertTrue(password_verify('changed-password-123', $user->getPassword()));
    }

    #[DataProvider('protectedUserFields')]
    public function testPreventChangingOtherUsersCredentialsAsNonAdmin(string $field, string $value, bool $admin): void
    {
        $userId = $this->createUser(admin: $admin);
        $browser = $this->getBrowser();
        $this->authorizeBrowser($browser, [UserVerifiedScope::IDENTIFIER], ['user:update']);
        $connection = static::getContainer()->get(Connection::class);
        $original = $connection->fetchAssociative('SELECT username, email, password FROM user WHERE id = :id', ['id' => Uuid::fromHexToBytes($userId)]);

        $browser->jsonRequest('PATCH', '/api/user/' . $userId, ['username' => 'renamed-user', $field => $value]);

        $this->assertUserChangeNotAllowed();
        static::assertSame($original, $connection->fetchAssociative('SELECT username, email, password FROM user WHERE id = :id', ['id' => Uuid::fromHexToBytes($userId)]));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function protectedUserFields(): iterable
    {
        yield 'regular user password' => ['password', 'new-password-123', false];
        yield 'regular user email' => ['email', 'changed@example.com', false];
        yield 'admin password' => ['password', 'new-password-123', true];
        yield 'admin email' => ['email', 'changed@example.com', true];
    }

    public function testPreventManagingAccessKeysOfOtherUserAsNonAdmin(): void
    {
        $ownerId = $this->createUser(admin: true);
        $ownerKeyId = $this->createAccessKey($ownerId);
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['user_access_key:create', 'user_access_key:update', 'user_access_key:delete']);

        $key = [
            'userId' => $ownerId,
            'accessKey' => AccessKeyHelper::generateAccessKey('user'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ];

        $this->getBrowser()->jsonRequest('POST', '/api/user-access-key', $key);
        $this->assertUserChangeNotAllowed();

        $this->getBrowser()->jsonRequest('POST', '/api/_action/sync', [[
            'action' => SyncController::ACTION_UPSERT,
            'entity' => 'user_access_key',
            'payload' => [$key],
        ]]);
        $this->assertUserChangeNotAllowed();

        $this->getBrowser()->jsonRequest('DELETE', '/api/user/' . $ownerId . '/access-keys/' . $ownerKeyId);
        $this->assertUserChangeNotAllowed();
    }

    public function testCreateOwnAccessKeyAsNonAdmin(): void
    {
        $browser = $this->getBrowser();
        $this->authorizeBrowser($browser, [UserVerifiedScope::IDENTIFIER], ['user_access_key:create']);

        $browser->jsonRequest('POST', '/api/user-access-key', [
            'userId' => $this->getOwnUserId($browser),
            'accessKey' => AccessKeyHelper::generateAccessKey('user'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testPreventChangingUserOfAccessKey(): void
    {
        $keyId = $this->createAccessKey($this->getOwnUserId($this->getBrowser()));

        $this->getBrowser()->jsonRequest('PATCH', '/api/user-access-key/' . $keyId, ['userId' => $this->createUser(admin: false)]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('is immutable', (string) $response->getContent());
    }

    public function testPreventMovingANewAccessKeyToAnotherUserInTheSameSyncRequest(): void
    {
        $adminId = $this->createUser(admin: true);
        $browser = $this->getBrowser();
        $this->authorizeBrowser($browser, [UserVerifiedScope::IDENTIFIER], ['user_access_key:create', 'user_access_key:update']);
        $keyId = Uuid::fromStringToHex('access-key');

        $browser->jsonRequest('POST', '/api/_action/sync', [
            [
                'action' => SyncController::ACTION_UPSERT,
                'entity' => 'user_access_key',
                'payload' => [[
                    'id' => $keyId,
                    'userId' => $this->getOwnUserId($browser),
                    'accessKey' => AccessKeyHelper::generateAccessKey('user'),
                    'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
                ]],
            ],
            [
                'action' => SyncController::ACTION_UPSERT,
                'entity' => 'user_access_key',
                'payload' => [['id' => $keyId, 'userId' => $adminId]],
            ],
        ]);

        $this->assertUserChangeNotAllowed();
    }

    public function testPreventAnAppFromChangingTheUserItActsFor(): void
    {
        $adminId = $this->createUser(admin: true);
        $integrationId = Uuid::fromStringToHex('integration');
        $browser = $this->getBrowserAuthenticatedWithIntegration($integrationId);
        (new AppFixture(static::getContainer()->get('app.repository')))->createAppFromData([
            'integration' => ['id' => $integrationId, 'label' => 'app'],
            'aclRole' => ['name' => 'app', 'privileges' => ['user:update', 'user_access_key:create']],
        ]);
        $browser->setServerParameter('HTTP_' . PlatformRequest::HEADER_APP_USER_ID, $adminId);

        $browser->jsonRequest('POST', '/api/user-access-key', [
            'userId' => $adminId,
            'accessKey' => AccessKeyHelper::generateAccessKey('user'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ]);
        $this->assertUserChangeNotAllowed($browser);

        $browser->jsonRequest('PATCH', '/api/user/' . $adminId, ['email' => 'attacker@example.com']);
        $this->assertUserChangeNotAllowed($browser);
    }

    private function createUser(bool $admin): string
    {
        $id = Uuid::randomHex();
        Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($id, $admin): void {
            static::getContainer()->get('user.repository')->create([[
                'id' => $id,
                'email' => $id . '@example.com',
                'firstName' => 'Firstname',
                'lastName' => 'Lastname',
                'password' => TestDefaults::HASHED_PASSWORD,
                'username' => $id,
                'localeId' => static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM locale LIMIT 1'),
                'admin' => $admin,
            ]], $context);
        });

        return $id;
    }

    private function createAccessKey(string $userId): string
    {
        $id = Uuid::randomHex();
        static::getContainer()->get('user_access_key.repository')->create([[
            'id' => $id,
            'userId' => $userId,
            'accessKey' => AccessKeyHelper::generateAccessKey('user'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ]], Context::createDefaultContext());

        return $id;
    }

    private function getOwnUserId(TestBrowser $browser): string
    {
        $browser->request('GET', '/api/_info/me');
        $id = json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['data']['id'];
        static::assertIsString($id);

        return $id;
    }

    private function assertUserChangeNotAllowed(?TestBrowser $browser = null): void
    {
        $response = ($browser ?? $this->getBrowser())->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString(UserException::USER_CHANGE_NOT_ALLOWED, (string) $response->getContent());
    }

    /**
     * @param list<string> $privileges
     */
    private function createRole(string $roleId, array $privileges): void
    {
        static::getContainer()->get(Connection::class)->insert('acl_role', [
            'id' => Uuid::fromHexToBytes($roleId),
            'name' => 'role-' . $roleId,
            'privileges' => json_encode($privileges, \JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    /**
     * @return list<string>
     */
    private function fetchAssignedRoleIds(string $userId): array
    {
        /** @var list<string> $roleIds */
        $roleIds = static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT LOWER(HEX(acl_role_id)) FROM acl_user_role WHERE user_id = :id',
            ['id' => Uuid::fromHexToBytes($userId)]
        );

        return $roleIds;
    }
}
