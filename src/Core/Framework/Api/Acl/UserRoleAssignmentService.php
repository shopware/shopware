<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Acl;

use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\Service\UserValidationService;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRoleAssignmentService
{
    public function __construct(
        private readonly AclRoleLoader $aclRoleLoader,
        private readonly UserValidationService $userValidationService,
    ) {
    }

    /**
     * Takes the links to stored roles out of a user payload when a non-admin user manager may assign them.
     * A role can only be assigned by someone who holds each of its privileges.
     * Integrations are left out: a user they create would keep the role after the integration is revoked.
     *
     * @param array<string, mixed> $payload
     *
     * @return array{0: array<string, mixed>, 1: list<string>} the remaining payload and the ids of the roles to assign
     */
    public function extractAssignableRoleIds(AdminApiSource $source, array $payload): array
    {
        $roles = $payload['aclRoles'] ?? null;

        if ($source->isAdmin() || !$source->isDirectUser() || !$source->isAllowed('user:update') || !\is_array($roles)) {
            return [$payload, []];
        }

        $stored = $this->aclRoleLoader->getPrivilegesForRoles($this->getLinkedRoleIds($roles));
        if ($stored === []) {
            return [$payload, []];
        }

        $missingPrivileges = [];
        foreach ($stored as $role) {
            foreach ($role->getPrivileges() as $privilege) {
                if (!$source->isAllowed($privilege)) {
                    $missingPrivileges[$privilege] = $privilege;
                }
            }
        }

        if ($missingPrivileges !== []) {
            throw ApiException::missingPrivileges(array_values($missingPrivileges));
        }

        $payload['aclRoles'] = array_values(array_filter(
            $roles,
            fn (mixed $role): bool => !$this->isLink($role) || !isset($stored[strtolower($role['id'])])
        ));

        if ($payload['aclRoles'] === []) {
            unset($payload['aclRoles']);
        }

        return [$payload, array_keys($stored)];
    }

    /**
     * A non-admin removes roles with the privilege to update users or to delete the mapping, but never from an administrator.
     */
    public function canRemoveRolesFrom(AdminApiSource $source, string $userId, Context $context): bool
    {
        if ($source->isAdmin()) {
            return true;
        }

        if (!$source->isAllowed('user:update') && !$source->isAllowed('acl_user_role:delete')) {
            return false;
        }

        return !$this->userValidationService->isAdminUser(strtolower($userId), $context);
    }

    /**
     * A non-admin never assigns roles to an administrator.
     */
    public function canAssignRolesTo(AdminApiSource $source, string $userId, Context $context): bool
    {
        return $source->isAdmin() || !$this->userValidationService->isAdminUser(strtolower($userId), $context);
    }

    /**
     * @param array<mixed> $roles
     *
     * @return list<string>
     */
    private function getLinkedRoleIds(array $roles): array
    {
        $roleIds = [];
        foreach ($roles as $role) {
            if ($this->isLink($role)) {
                $roleIds[] = strtolower($role['id']);
            }
        }

        return $roleIds;
    }

    /**
     * A link names a role by its id only, any further field would write to the role itself.
     *
     * @phpstan-assert-if-true array{id: string} $role
     */
    private function isLink(mixed $role): bool
    {
        return \is_array($role) && array_keys($role) === ['id'] && \is_string($role['id']) && Uuid::isValid(strtolower($role['id']));
    }
}
