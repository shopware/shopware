<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use League\OAuth2\Server\Exception\OAuthServerException;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleCollection;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Api\Acl\UserRoleAssignmentService;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Controller\Exception\PermissionDeniedException;
use Shopware\Core\Framework\Api\OAuth\Scope\UserVerifiedScope;
use Shopware\Core\Framework\Api\Response\ResponseFactoryInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Sso\SsoService;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\User\Aggregate\UserAccessKey\UserAccessKeyCollection;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserDefinition;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Package('fundamentals@framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class UserController extends AbstractController
{
    /**
     * @internal
     *
     * @param EntityRepository<UserCollection> $userRepository
     * @param EntityRepository<EntityCollection<Entity>> $userRoleRepository
     * @param EntityRepository<AclRoleCollection> $roleRepository
     * @param EntityRepository<UserAccessKeyCollection> $keyRepository
     */
    public function __construct(
        private readonly EntityRepository $userRepository,
        private readonly EntityRepository $userRoleRepository,
        private readonly EntityRepository $roleRepository,
        private readonly EntityRepository $keyRepository,
        private readonly UserDefinition $userDefinition,
        private readonly SsoService $ssoService,
        private readonly Connection $connection,
        private readonly UserRoleAssignmentService $userRoleAssignmentService,
    ) {
    }

    #[Route(
        path: '/api/_info/me',
        name: 'api.info.me',
        methods: [Request::METHOD_GET]
    )]
    public function me(Context $context, Request $request, ResponseFactoryInterface $responseFactory): Response
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource) {
            throw ApiException::invalidAdminSource($source::class);
        }

        if (!$source->isDirectUser()) {
            throw ApiException::userNotLoggedIn();
        }

        $userId = $source->getUserId();
        $criteria = new Criteria([$userId]);
        $criteria->addAssociations(['aclRoles', 'avatarMedia']);

        $user = $this->userRepository->search($criteria, $context)->getEntities()->first();
        if (!$user) {
            throw OAuthServerException::invalidCredentials();
        }

        return $responseFactory->createDetailResponse(new Criteria(), $user, $this->userDefinition, $request, $context);
    }

    #[Route(
        path: '/api/_info/me',
        name: 'api.change.me',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['user_change_me'],
        ],
        methods: [Request::METHOD_PATCH]
    )]
    public function updateMe(Context $context, Request $request, ResponseFactoryInterface $responseFactory): Response
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource) {
            throw ApiException::invalidAdminSource($source::class);
        }

        if (!$source->isDirectUser()) {
            throw ApiException::userNotLoggedIn();
        }

        $userId = $source->getUserId();

        $allowedChanges = ['firstName', 'lastName', 'username', 'localeId', 'email', 'avatarMedia', 'avatarId', 'password', 'timeZone'];

        $changes = $request->request->all();
        if (array_diff(array_keys($changes), $allowedChanges) !== []) {
            throw ApiException::missingPrivileges(['user:update']);
        }

        if (\array_key_exists('avatarMedia', $changes)) {
            $this->assertAvatarMediaIsLinkOnly($changes['avatarMedia']);
        }

        return $context->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $context): Response => $this->upsertUser($userId, $request, $context, $responseFactory),
        );
    }

    #[Route(
        path: '/api/_info/ping',
        name: 'api.info.ping',
        methods: [Request::METHOD_GET]
    )]
    public function status(Context $context): Response
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource) {
            throw ApiException::invalidAdminSource($source::class);
        }

        if (!$source->isDirectUser()) {
            throw ApiException::userNotLoggedIn();
        }

        $userId = $source->getUserId();
        $result = $this->userRepository->searchIds(new Criteria([$userId]), $context);

        if ($result->getTotal() === 0) {
            throw OAuthServerException::invalidCredentials();
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route(
        path: '/api/_action/user/logout',
        name: 'api.action.user.logout',
        methods: [Request::METHOD_POST]
    )]
    public function logout(Context $context): Response
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource) {
            throw ApiException::invalidAdminSource($source::class);
        }

        if (!$source->isDirectUser()) {
            throw ApiException::userNotLoggedIn();
        }

        $userId = $source->getUserId();

        $this->ssoService->revokeUserTokens($userId);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route(
        path: '/api/user/{userId}',
        name: 'api.user.delete',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['user:delete'],
        ],
        methods: [Request::METHOD_DELETE]
    )]
    public function deleteUser(string $userId, Request $request, Context $context, ResponseFactoryInterface $factory): Response
    {
        $this->validateScope($request);

        $source = $context->getSource();

        $isSelf = $source instanceof AdminApiSource && $source->isSelf($userId);

        if ((!$source instanceof AdminApiSource)
            || (!$source->isAllowed('user:update') && !$isSelf)
        ) {
            throw new PermissionDeniedException();
        }

        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($userId): void {
            $this->userRepository->delete([['id' => $userId]], $context);
        });

        return $factory->createRedirectResponse($this->userRepository->getDefinition(), $userId, $request, $context);
    }

    #[Route(
        path: '/api/user/{userId}/access-keys/{id}',
        name: 'api.user_access_keys.delete',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['user_access_key:delete'],
        ],
        methods: [Request::METHOD_DELETE]
    )]
    public function deleteUserAccessKey(string $id, Request $request, Context $context, ResponseFactoryInterface $factory): Response
    {
        $this->validateScope($request);

        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($id): void {
            $this->keyRepository->delete([['id' => $id]], $context);
        });

        return $factory->createRedirectResponse($this->keyRepository->getDefinition(), $id, $request, $context);
    }

    #[Route(
        path: '/api/user',
        name: 'api.user.create',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['user:create'],
        ],
        methods: [Request::METHOD_POST]
    )]
    public function upsertUser(?string $userId, Request $request, Context $context, ResponseFactoryInterface $factory): Response
    {
        $this->validateScope($request);

        $data = $request->request->all();
        $admin = $data['admin'] ?? null;
        $changesAdmin = isset($data['admin']);
        unset($data['admin']);

        $entityId = $userId ?? $data['id'] ?? Uuid::randomHex();
        \assert(\is_string($entityId));
        $data['id'] = $entityId;

        $source = $context->getSource();
        if (!$source instanceof AdminApiSource) {
            throw new PermissionDeniedException();
        }

        $isSelfUpdate = \is_string($data['id']) && $source->isSelf($data['id']);
        $canUpdateUsers = $source->isAllowed('user:update');

        if (!$canUpdateUsers && !$isSelfUpdate) {
            throw new PermissionDeniedException();
        }

        if (!$source->isAdmin() && $changesAdmin) {
            throw new PermissionDeniedException();
        }

        if (($data['aclRoles'] ?? []) !== [] && !$this->userRoleAssignmentService->canAssignRolesTo($source, $entityId, $context)) {
            throw new PermissionDeniedException();
        }

        [$data, $assignedRoleIds] = $this->userRoleAssignmentService->extractAssignableRoleIds($source, $data);

        $this->connection->transactional(function () use ($data, $context, $changesAdmin, $admin, $entityId, $assignedRoleIds): void {
            $this->userRepository->upsert([$data], $context);

            if ($assignedRoleIds !== []) {
                $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($entityId, $assignedRoleIds): void {
                    $this->userRoleRepository->upsert(array_map(
                        static fn (string $roleId): array => ['userId' => $entityId, 'aclRoleId' => $roleId],
                        $assignedRoleIds
                    ), $context);
                });
            }

            if ($changesAdmin) {
                $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($entityId, $admin): void {
                    $this->userRepository->update([['id' => $entityId, 'admin' => $admin]], $context);
                });
            }
        });

        return $factory->createRedirectResponse($this->userRepository->getDefinition(), $entityId, $request, $context);
    }

    #[Route(
        path: '/api/user/{userId}',
        name: 'api.user.update',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['user:update'],
        ],
        methods: [Request::METHOD_PATCH]
    )]
    public function updateUser(?string $userId, Request $request, Context $context, ResponseFactoryInterface $factory): Response
    {
        return $this->upsertUser($userId, $request, $context, $factory);
    }

    #[Route(
        path: '/api/acl-role',
        name: 'api.acl_role.create',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['acl_role:create'],
        ],
        methods: [Request::METHOD_POST]
    )]
    public function upsertRole(?string $roleId, Request $request, Context $context, ResponseFactoryInterface $factory): Response
    {
        $this->validateScope($request);

        $data = $request->request->all();

        if (!isset($data['id'])) {
            $data['id'] = $roleId;
        }

        $events = $this->roleRepository->upsert([$data], $context);
        $eventIds = $events->getEventByEntityName(AclRoleDefinition::ENTITY_NAME)?->getIds() ?? [];
        $entityId = array_last($eventIds);
        \assert($entityId !== null);

        return $factory->createRedirectResponse($this->roleRepository->getDefinition(), $entityId, $request, $context);
    }

    #[Route(
        path: '/api/acl-role/{roleId}',
        name: 'api.acl_role.update',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['acl_role:update'],
        ],
        methods: [Request::METHOD_PATCH]
    )]
    public function updateRole(?string $roleId, Request $request, Context $context, ResponseFactoryInterface $factory): Response
    {
        return $this->upsertRole($roleId, $request, $context, $factory);
    }

    #[Route(
        path: '/api/user/{userId}/acl-roles/{roleId}',
        name: 'api.user_role.delete',
        defaults: [
            'auth_required' => true,
        ],
        methods: [Request::METHOD_DELETE]
    )]
    public function deleteUserRole(string $userId, string $roleId, Request $request, Context $context, ResponseFactoryInterface $factory): Response
    {
        $this->validateScope($request);

        $source = $context->getSource();
        if (!$source instanceof AdminApiSource || !$this->userRoleAssignmentService->canRemoveRolesFrom($source, $userId, $context)) {
            throw new PermissionDeniedException();
        }

        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($roleId, $userId): void {
            $this->userRoleRepository->delete([['userId' => $userId, 'aclRoleId' => $roleId]], $context);
        });

        return $factory->createRedirectResponse($this->userRoleRepository->getDefinition(), $roleId, $request, $context);
    }

    #[Route(
        path: '/api/acl-role/{roleId}',
        name: 'api.acl_role.delete',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['acl_role:delete'],
        ],
        methods: [Request::METHOD_DELETE]
    )]
    public function deleteRole(string $roleId, Request $request, Context $context, ResponseFactoryInterface $factory): Response
    {
        $this->validateScope($request);

        $this->roleRepository->delete([['id' => $roleId]], $context);

        return $factory->createRedirectResponse($this->roleRepository->getDefinition(), $roleId, $request, $context);
    }

    /**
     * A self-service profile edit may link an avatar, nothing more. The write runs in SYSTEM_SCOPE,
     * where ACL and write protection are off, so any other field would be written to the media
     * entity and, through its associations (user, avatarUsers), to other users.
     */
    private function assertAvatarMediaIsLinkOnly(mixed $avatarMedia): void
    {
        if (!\is_array($avatarMedia) || array_keys($avatarMedia) !== ['id'] || !\is_string($avatarMedia['id'])) {
            throw ApiException::missingPrivileges(['user:update']);
        }
    }

    private function validateScope(Request $request): void
    {
        // only validate scope for administration clients
        if ($request->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID) !== 'administration') {
            return;
        }

        if ($this->ssoService->isSso()) {
            return;
        }

        if (!$this->hasScope($request)) {
            throw ApiException::invalidScopeAccessToken(UserVerifiedScope::IDENTIFIER);
        }
    }

    private function hasScope(Request $request): bool
    {
        $scopes = array_flip($request->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_SCOPES));

        return isset($scopes[UserVerifiedScope::IDENTIFIER]);
    }
}
