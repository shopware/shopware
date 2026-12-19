<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\AclRoleLoader;
use Shopware\Core\Framework\Api\Acl\UserRoleAssignmentService;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\ShopApiSource;
use Shopware\Core\Framework\Api\Controller\Exception\PermissionDeniedException;
use Shopware\Core\Framework\Api\Controller\UserController;
use Shopware\Core\Framework\Api\Response\ResponseFactoryInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Sso\SsoService;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\AclPrivilegeCollection;
use Shopware\Core\System\User\Service\UserValidationService;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(UserController::class)]
class UserControllerTest extends TestCase
{
    public function testLogoutRevokesTokensAndReturnsNoContent(): void
    {
        $userId = 'test-user-id';

        $ssoService = $this->createMock(SsoService::class);
        $ssoService->expects($this->once())
            ->method('revokeUserTokens')
            ->with($userId);

        $controller = $this->createController($ssoService);
        $context = Context::createDefaultContext(new AdminApiSource($userId));

        $response = $controller->logout($context);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testLogoutThrowsForNonAdminApiSource(): void
    {
        static::expectExceptionObject(ApiException::invalidAdminSource(ShopApiSource::class));

        $controller = $this->createController();
        $context = Context::createDefaultContext(new ShopApiSource('test-channel'));

        $controller->logout($context);
    }

    public function testLogoutThrowsWhenUserIdIsNull(): void
    {
        static::expectExceptionObject(ApiException::userNotLoggedIn());

        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource(null));

        $controller->logout($context);
    }

    public function testMeThrowsWhenAuthenticatedAsIntegrationNamingUser(): void
    {
        static::expectExceptionObject(ApiException::userNotLoggedIn());

        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource(Uuid::randomHex(), Uuid::randomHex()));

        $controller->me($context, new Request(), static::createStub(ResponseFactoryInterface::class));
    }

    public function testStatusThrowsWhenAuthenticatedAsIntegrationNamingUser(): void
    {
        static::expectExceptionObject(ApiException::userNotLoggedIn());

        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource(Uuid::randomHex(), Uuid::randomHex()));

        $controller->status($context);
    }

    public function testUpdateMeThrowsWhenAuthenticatedAsIntegrationNamingUser(): void
    {
        static::expectExceptionObject(ApiException::userNotLoggedIn());

        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource(Uuid::randomHex(), Uuid::randomHex()));
        $request = Request::create('/', Request::METHOD_PATCH, ['password' => 'new-secret-value']);

        $controller->updateMe($context, $request, static::createStub(ResponseFactoryInterface::class));
    }

    public function testLogoutThrowsWhenAuthenticatedAsIntegrationNamingUser(): void
    {
        static::expectExceptionObject(ApiException::userNotLoggedIn());

        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource(Uuid::randomHex(), Uuid::randomHex()));

        $controller->logout($context);
    }

    public function testDeleteUserDeniesIntegrationActingAsSelf(): void
    {
        static::expectExceptionObject(new PermissionDeniedException());

        $userId = Uuid::randomHex();
        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource($userId, Uuid::randomHex()));

        $controller->deleteUser($userId, new Request(), $context, static::createStub(ResponseFactoryInterface::class));
    }

    public function testDeleteUserAllowsDirectlyAuthenticatedUserToDeleteThemselves(): void
    {
        $userId = Uuid::randomHex();
        $context = Context::createDefaultContext(new AdminApiSource($userId));
        $request = new Request();
        $userDefinition = new UserDefinition();
        $userRepository = StaticEntityRepository::of(UserCollection::class, [], $userDefinition);
        $responseFactory = $this->createMock(ResponseFactoryInterface::class);
        $response = new Response();
        $responseFactory->expects($this->once())
            ->method('createRedirectResponse')
            ->with($userDefinition, $userId, $request, $context)
            ->willReturn($response);

        $controller = $this->createController(userRepository: $userRepository, userDefinition: $userDefinition);

        static::assertSame($response, $controller->deleteUser($userId, $request, $context, $responseFactory));
        static::assertSame([['id' => $userId]], $userRepository->deletes[0]);
    }

    public function testUpsertUserDeniesIntegrationSelfUpdateWithoutUserUpdatePrivilege(): void
    {
        static::expectExceptionObject(new PermissionDeniedException());

        $userId = Uuid::randomHex();
        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource($userId, Uuid::randomHex()));
        $request = Request::create('/', Request::METHOD_PATCH, ['password' => 'new-secret-value']);

        $controller->upsertUser($userId, $request, $context, static::createStub(ResponseFactoryInterface::class));
    }

    public function testUpsertUserWritesNothingWhenARoleHoldsPrivilegesTheCallerLacks(): void
    {
        $roleId = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0b';
        $aclRoleLoader = static::createStub(AclRoleLoader::class);
        $aclRoleLoader->method('getPrivilegesForRoles')->willReturn([$roleId => new AclPrivilegeCollection(['product:read', 'order:delete'])]);

        $userRepository = $this->createMock(EntityRepository::class);
        $userRepository->expects($this->never())->method('upsert');

        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['user:create', 'user:update', 'product:read']);
        $request = Request::create('/', Request::METHOD_POST, ['username' => 'jane', 'aclRoles' => [['id' => $roleId]]]);

        $this->expectExceptionObject(ApiException::missingPrivileges(['order:delete']));

        $this->createController(userRepository: $userRepository, aclRoleLoader: $aclRoleLoader)
            ->upsertUser(null, $request, Context::createDefaultContext($source), static::createStub(ResponseFactoryInterface::class));
    }

    public function testUpsertUserAssignsTheRolesWhosePrivilegesTheCallerHolds(): void
    {
        $userId = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0a';
        $roleId = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0b';
        $aclRoleLoader = static::createStub(AclRoleLoader::class);
        $aclRoleLoader->method('getPrivilegesForRoles')->willReturn([$roleId => new AclPrivilegeCollection(['product:read'])]);

        $userRepository = $this->createMock(EntityRepository::class);
        $userRepository->expects($this->once())->method('upsert')->with([['username' => 'jane', 'id' => $userId]]);
        $userRoleRepository = $this->createMock(EntityRepository::class);
        $userRoleRepository->expects($this->once())->method('upsert')->with([['userId' => $userId, 'aclRoleId' => $roleId]]);

        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['user:create', 'user:update', 'product:read']);
        $request = Request::create('/', Request::METHOD_POST, ['username' => 'jane', 'aclRoles' => [['id' => $roleId]]]);

        $this->createController(userRepository: $userRepository, aclRoleLoader: $aclRoleLoader, userRoleRepository: $userRoleRepository)
            ->upsertUser($userId, $request, Context::createDefaultContext($source), static::createStub(ResponseFactoryInterface::class));
    }

    public function testUpsertUserDeniesANonAdminAssigningRolesToAnAdministrator(): void
    {
        $userValidationService = static::createStub(UserValidationService::class);
        $userValidationService->method('isAdminUser')->willReturn(true);

        $userRepository = $this->createMock(EntityRepository::class);
        $userRepository->expects($this->never())->method('upsert');

        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['user:update']);
        $request = Request::create('/', Request::METHOD_PATCH, ['aclRoles' => [['id' => '0193a2b6c7d87e3f9a4b5c6d7e8f9a0b']]]);

        $this->expectExceptionObject(new PermissionDeniedException());

        $this->createController(userRepository: $userRepository, userValidationService: $userValidationService)
            ->upsertUser('0193a2b6c7d87e3f9a4b5c6d7e8f9a0e', $request, Context::createDefaultContext($source), static::createStub(ResponseFactoryInterface::class));
    }

    public function testDeleteUserRoleRemovesTheRoleForAUserManager(): void
    {
        $userId = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0a';
        $roleId = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0b';
        $userRoleRepository = $this->createMock(EntityRepository::class);
        $userRoleRepository->expects($this->once())->method('delete')->with([['userId' => $userId, 'aclRoleId' => $roleId]]);

        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['user:update']);

        $this->createController(userRoleRepository: $userRoleRepository)
            ->deleteUserRole($userId, $roleId, new Request(), Context::createDefaultContext($source), static::createStub(ResponseFactoryInterface::class));
    }

    public function testDeleteUserRoleDeniesACallerWhoMayNotRemoveRoles(): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['user:read']);
        $context = Context::createDefaultContext($source);

        $this->expectExceptionObject(new PermissionDeniedException());

        $this->createController()->deleteUserRole(Uuid::randomHex(), Uuid::randomHex(), new Request(), $context, static::createStub(ResponseFactoryInterface::class));
    }

    public function testUpdateMeAllowsChangingTimezone(): void
    {
        $userId = 'test-user-id';
        $context = Context::createDefaultContext(new AdminApiSource($userId));
        $request = Request::create('/', Request::METHOD_PATCH, ['timeZone' => 'Europe/Berlin']);
        $userDefinition = new UserDefinition();
        $userRepository = StaticEntityRepository::of(UserCollection::class, [], $userDefinition);
        $responseFactory = $this->createMock(ResponseFactoryInterface::class);
        $response = new Response();
        $responseFactory->expects($this->once())
            ->method('createRedirectResponse')
            ->with($userDefinition, $userId, $request, $context)
            ->willReturn($response);

        $controller = $this->createController(userRepository: $userRepository, userDefinition: $userDefinition);

        static::assertSame($response, $controller->updateMe($context, $request, $responseFactory));
        static::assertSame('Europe/Berlin', $userRepository->upserts[0][0]['timeZone']);
    }

    /**
     * updateMe() must reject any field that is not part of the self-service profile allow-list.
     *
     * @param array<string, mixed> $payload
     */
    #[DataProvider('forbiddenUpdateMePayloadProvider')]
    public function testUpdateMeRejectsFieldsOutsideTheSelfProfileAllowlist(array $payload): void
    {
        static::expectExceptionObject(ApiException::missingPrivileges(['user:update']));

        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource('test-user-id'));
        $request = Request::create('/', Request::METHOD_PATCH, $payload);

        $controller->updateMe($context, $request, static::createStub(ResponseFactoryInterface::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function forbiddenUpdateMePayloadProvider(): iterable
    {
        yield 'field outside the profile allow-list' => [[
            'title' => 'Dr.',
        ]];

        yield 'another field outside the profile allow-list' => [[
            'active' => false,
        ]];

        yield 'custom fields outside the profile allow-list' => [[
            'customFields' => ['foo' => 'bar'],
        ]];
    }

    public function testUpdateMeAllowsLinkingAnAvatarMedia(): void
    {
        $userId = 'test-user-id';
        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext(new AdminApiSource($userId));
        $request = Request::create('/', Request::METHOD_PATCH, ['avatarMedia' => ['id' => $mediaId]]);
        $userDefinition = new UserDefinition();
        $userRepository = StaticEntityRepository::of(UserCollection::class, [], $userDefinition);
        $responseFactory = $this->createMock(ResponseFactoryInterface::class);
        $responseFactory->expects($this->once())
            ->method('createRedirectResponse')
            ->willReturn(new Response());

        $controller = $this->createController(userRepository: $userRepository, userDefinition: $userDefinition);
        $controller->updateMe($context, $request, $responseFactory);

        static::assertSame(['id' => $mediaId], $userRepository->upserts[0][0]['avatarMedia']);
    }

    /**
     * updateMe() accepts `avatarMedia` only as an id link; every other shape must be rejected.
     *
     * @param array<string, mixed> $payload
     */
    #[DataProvider('forbiddenAvatarMediaPayloadProvider')]
    public function testUpdateMeRejectsAvatarMediaBeyondAnIdLink(array $payload): void
    {
        static::expectExceptionObject(ApiException::missingPrivileges(['user:update']));

        $controller = $this->createController();
        $context = Context::createDefaultContext(new AdminApiSource('test-user-id'));
        $request = Request::create('/', Request::METHOD_PATCH, $payload);

        $controller->updateMe($context, $request, static::createStub(ResponseFactoryInterface::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function forbiddenAvatarMediaPayloadProvider(): iterable
    {
        yield 'nested user association' => [[
            'avatarMedia' => ['id' => Uuid::randomHex(), 'user' => ['id' => Uuid::randomHex()]],
        ]];

        yield 'nested avatarUsers association' => [[
            'avatarMedia' => ['id' => Uuid::randomHex(), 'avatarUsers' => [['id' => Uuid::randomHex()]]],
        ]];

        yield 'nested association in the extensions container' => [[
            'avatarMedia' => ['id' => Uuid::randomHex(), 'extensions' => ['user' => ['id' => Uuid::randomHex()]]],
        ]];

        yield 'extra scalar field next to the id' => [[
            'avatarMedia' => ['id' => Uuid::randomHex(), 'fileName' => 'renamed'],
        ]];

        yield 'link without an id' => [[
            'avatarMedia' => ['fileName' => 'renamed'],
        ]];

        yield 'empty link' => [[
            'avatarMedia' => [],
        ]];

        yield 'non string id' => [[
            'avatarMedia' => ['id' => ['nested']],
        ]];

        yield 'plain id instead of a link' => [[
            'avatarMedia' => Uuid::randomHex(),
        ]];

        yield 'null' => [[
            'avatarMedia' => null,
        ]];
    }

    /**
     * @param EntityRepository<UserCollection>|null $userRepository
     * @param EntityRepository<EntityCollection<Entity>>|null $userRoleRepository
     */
    private function createController(
        ?SsoService $ssoService = null,
        ?EntityRepository $userRepository = null,
        ?UserDefinition $userDefinition = null,
        ?AclRoleLoader $aclRoleLoader = null,
        ?EntityRepository $userRoleRepository = null,
        ?UserValidationService $userValidationService = null,
    ): UserController {
        $connection = static::createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $func) => $func($connection));

        return new UserController(
            $userRepository ?? static::createStub(EntityRepository::class),
            $userRoleRepository ?? static::createStub(EntityRepository::class),
            static::createStub(EntityRepository::class),
            static::createStub(EntityRepository::class),
            $userDefinition ?? static::createStub(UserDefinition::class),
            $ssoService ?? static::createStub(SsoService::class),
            $connection,
            new UserRoleAssignmentService($aclRoleLoader ?? static::createStub(AclRoleLoader::class), $userValidationService ?? static::createStub(UserValidationService::class)),
        );
    }
}
