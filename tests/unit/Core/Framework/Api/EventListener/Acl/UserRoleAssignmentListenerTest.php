<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\EventListener\Acl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\AclRoleLoader;
use Shopware\Core\Framework\Api\Acl\Event\CommandAclValidationEvent;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Api\Acl\Role\AclUserRoleDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\EventListener\Acl\UserRoleAssignmentListener;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\AclPrivilegeCollection;
use Shopware\Core\System\User\UserDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(UserRoleAssignmentListener::class)]
class UserRoleAssignmentListenerTest extends TestCase
{
    private const ROLE_ID = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0b';

    private DefinitionInstanceRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new StaticDefinitionInstanceRegistry(
            [AclUserRoleDefinition::class, AclRoleDefinition::class, UserDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }

    /**
     * @param list<string> $callerPrivileges
     * @param array<string, list<string>> $storedRoles
     * @param list<string> $expectedMissingPrivileges
     */
    #[DataProvider('provideRoleAssignments')]
    public function testReportsThePrivilegesOfTheAssignedRoleThatTheCallerLacks(
        array $callerPrivileges,
        array $storedRoles,
        array $expectedMissingPrivileges
    ): void {
        $event = $this->createEvent(
            $callerPrivileges,
            new InsertCommand(
                $this->registry->getByEntityName(AclUserRoleDefinition::ENTITY_NAME),
                [],
                ['user_id' => Uuid::randomBytes(), 'acl_role_id' => Uuid::fromHexToBytes(self::ROLE_ID)],
                static::createStub(EntityExistence::class),
                '/0/aclRoles/0'
            )
        );

        $this->createListener($storedRoles)->validate($event);

        static::assertSame($expectedMissingPrivileges, $event->getMissingPrivileges());
    }

    /**
     * @return \Generator<string, array{callerPrivileges: list<string>, storedRoles: array<string, list<string>>, expectedMissingPrivileges: list<string>}>
     */
    public static function provideRoleAssignments(): \Generator
    {
        yield 'a role whose privileges the caller holds can be assigned' => [
            'callerPrivileges' => ['product:read', 'product:update', 'order:read'],
            'storedRoles' => [self::ROLE_ID => ['product:read', 'product:update']],
            'expectedMissingPrivileges' => [],
        ];

        yield 'a role without privileges can be assigned' => [
            'callerPrivileges' => [],
            'storedRoles' => [self::ROLE_ID => []],
            'expectedMissingPrivileges' => [],
        ];

        yield 'each privilege of the role that the caller lacks is reported once' => [
            'callerPrivileges' => ['product:read'],
            'storedRoles' => [self::ROLE_ID => ['product:read', 'order:delete', 'order:delete', 'customer:update']],
            'expectedMissingPrivileges' => ['order:delete', 'customer:update'],
        ];

        yield 'a role that is not stored yet cannot be assigned' => [
            'callerPrivileges' => ['product:read'],
            'storedRoles' => [],
            'expectedMissingPrivileges' => ['acl_user_role:create'],
        ];
    }

    public function testIgnoresTheRemovalOfARole(): void
    {
        $event = $this->createEvent(
            [],
            new DeleteCommand(
                $this->registry->getByEntityName(AclUserRoleDefinition::ENTITY_NAME),
                ['user_id' => Uuid::randomBytes(), 'acl_role_id' => Uuid::fromHexToBytes(self::ROLE_ID)],
                static::createStub(EntityExistence::class)
            )
        );

        $this->createListener([self::ROLE_ID => ['order:delete']])->validate($event);

        static::assertSame([], $event->getMissingPrivileges());
    }

    public function testIgnoresWritesToOtherEntities(): void
    {
        $event = $this->createEvent(
            [],
            new InsertCommand(
                $this->registry->getByEntityName(UserDefinition::ENTITY_NAME),
                [],
                ['id' => Uuid::randomBytes()],
                static::createStub(EntityExistence::class),
                '/0'
            )
        );

        $this->createListener([self::ROLE_ID => ['order:delete']])->validate($event);

        static::assertSame([], $event->getMissingPrivileges());
    }

    /**
     * @param list<string> $callerPrivileges
     */
    private function createEvent(array $callerPrivileges, WriteCommand $command): CommandAclValidationEvent
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions($callerPrivileges);

        return new CommandAclValidationEvent([], $source, $command);
    }

    /**
     * @param array<string, list<string>> $storedRoles
     */
    private function createListener(array $storedRoles): UserRoleAssignmentListener
    {
        $loader = static::createStub(AclRoleLoader::class);
        $loader->method('getPrivilegesForRoles')->willReturnCallback(
            static fn (array $roleIds): array => array_map(
                static fn (array $privileges): AclPrivilegeCollection => new AclPrivilegeCollection($privileges),
                array_intersect_key($storedRoles, array_flip($roleIds))
            )
        );

        return new UserRoleAssignmentListener($loader);
    }
}
