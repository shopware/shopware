<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Acl;

use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRoleAssignmentService
{
    public function __construct(private readonly AclRoleLoader $aclRoleLoader)
    {
    }

    /**
     * Takes the links to stored roles out of a user payload when a non-admin user manager may assign them.
     * A role can only be assigned by someone who holds each of its privileges.
     *
     * @param array<string, mixed> $payload
     *
     * @return array{0: array<string, mixed>, 1: list<string>} the remaining payload and the ids of the roles to assign
     */
    public function extractAssignableRoleIds(AdminApiSource $source, array $payload): array
    {
        $roles = $payload['aclRoles'] ?? null;

        if ($source->isAdmin() || !$source->isAllowed('user:update') || !\is_array($roles)) {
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
            fn (mixed $role): bool => !$this->isLink($role) || !isset($stored[$role['id']])
        ));

        if ($payload['aclRoles'] === []) {
            unset($payload['aclRoles']);
        }

        return [$payload, array_keys($stored)];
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
                $roleIds[] = $role['id'];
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
        return \is_array($role) && array_keys($role) === ['id'] && \is_string($role['id']) && Uuid::isValid($role['id']);
    }
}
