<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\EventListener\Acl;

use Shopware\Core\Framework\Api\Acl\AclRoleLoader;
use Shopware\Core\Framework\Api\Acl\Event\CommandAclValidationEvent;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Api\Acl\Role\AclUserRoleDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('framework')]
class UserRoleAssignmentListener implements EventSubscriberInterface
{
    final public const ACL_USER_ROLE_CREATE_PRIVILEGE = AclUserRoleDefinition::ENTITY_NAME . ':' . AclRoleDefinition::PRIVILEGE_CREATE;

    public function __construct(private readonly AclRoleLoader $aclRoleLoader)
    {
    }

    /**
     * @return array<string, string|array{0: string, 1: int}|list<array{0: string, 1?: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [CommandAclValidationEvent::class => 'validate'];
    }

    /**
     * A role can only be assigned by someone who holds each of its privileges.
     */
    public function validate(CommandAclValidationEvent $event): void
    {
        $command = $event->getCommand();

        if ($command->getEntityName() !== AclUserRoleDefinition::ENTITY_NAME || $command->getPrivilege() !== AclRoleDefinition::PRIVILEGE_CREATE) {
            return;
        }

        $roleId = Uuid::fromBytesToHex($command->getPrimaryKey()['acl_role_id']);
        $role = $this->aclRoleLoader->getPrivilegesForRoles([$roleId])[$roleId] ?? null;

        if ($role === null) {
            // the role is written in the same request, its privileges cannot be compared yet
            $this->addMissingPrivilege($event, self::ACL_USER_ROLE_CREATE_PRIVILEGE);

            return;
        }

        foreach ($role->getPrivileges() as $privilege) {
            if (!$event->getSource()->isAllowed($privilege)) {
                $this->addMissingPrivilege($event, $privilege);
            }
        }
    }

    private function addMissingPrivilege(CommandAclValidationEvent $event, string $privilege): void
    {
        if (!\in_array($privilege, $event->getMissingPrivileges(), true)) {
            $event->addMissingPrivilege($privilege);
        }
    }
}
