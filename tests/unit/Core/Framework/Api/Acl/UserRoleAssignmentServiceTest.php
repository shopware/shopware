<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Acl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\AclRoleLoader;
use Shopware\Core\Framework\Api\Acl\UserRoleAssignmentService;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\AclPrivilegeCollection;
use Shopware\Core\System\User\Service\UserValidationService;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(UserRoleAssignmentService::class)]
class UserRoleAssignmentServiceTest extends TestCase
{
    private const PRODUCT_ROLE = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0b';
    private const ORDER_ROLE = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0c';
    private const UNKNOWN_ROLE = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0d';
    private const ADMIN_USER = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0e';
    private const REGULAR_USER = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0f';

    private UserRoleAssignmentService $service;

    protected function setUp(): void
    {
        $stored = [
            self::PRODUCT_ROLE => ['product:read', 'product:update'],
            self::ORDER_ROLE => ['order:read', 'order:delete'],
        ];

        $loader = static::createStub(AclRoleLoader::class);
        $loader->method('getPrivilegesForRoles')->willReturnCallback(
            static fn (array $roleIds): array => array_map(
                static fn (array $privileges): AclPrivilegeCollection => new AclPrivilegeCollection($privileges),
                array_intersect_key($stored, array_flip($roleIds))
            )
        );

        $userValidationService = static::createStub(UserValidationService::class);
        $userValidationService->method('isAdminUser')->willReturnCallback(static fn (string $userId): bool => $userId === self::ADMIN_USER);

        $this->service = new UserRoleAssignmentService($loader, $userValidationService);
    }

    /**
     * @param list<string> $callerPrivileges
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $expectedPayload
     * @param list<string> $expectedRoleIds
     */
    #[DataProvider('provideUserPayloads')]
    public function testExtractsTheRoleLinksAUserManagerMayAssign(
        array $callerPrivileges,
        array $payload,
        array $expectedPayload,
        array $expectedRoleIds
    ): void {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions($callerPrivileges);

        static::assertSame([$expectedPayload, $expectedRoleIds], $this->service->extractAssignableRoleIds($source, $payload));
    }

    /**
     * @return \Generator<string, array{callerPrivileges: list<string>, payload: array<string, mixed>, expectedPayload: array<string, mixed>, expectedRoleIds: list<string>}>
     */
    public static function provideUserPayloads(): \Generator
    {
        yield 'a link to a role whose privileges the caller holds is extracted' => [
            'callerPrivileges' => ['user:update', 'product:read', 'product:update'],
            'payload' => ['username' => 'jane', 'aclRoles' => [['id' => self::PRODUCT_ROLE]]],
            'expectedPayload' => ['username' => 'jane'],
            'expectedRoleIds' => [self::PRODUCT_ROLE],
        ];

        yield 'a link with an upper case id is matched to its stored role' => [
            'callerPrivileges' => ['user:update', 'product:read', 'product:update'],
            'payload' => ['aclRoles' => [['id' => '0193A2B6C7D87E3F9A4B5C6D7E8F9A0B']]],
            'expectedPayload' => [],
            'expectedRoleIds' => [self::PRODUCT_ROLE],
        ];

        yield 'a role that is linked twice is assigned once' => [
            'callerPrivileges' => ['user:update', 'product:read', 'product:update'],
            'payload' => ['aclRoles' => [['id' => self::PRODUCT_ROLE], ['id' => self::PRODUCT_ROLE]]],
            'expectedPayload' => [],
            'expectedRoleIds' => [self::PRODUCT_ROLE],
        ];

        yield 'a role with further fields stays in the payload, because it writes to the role itself' => [
            'callerPrivileges' => ['user:update', 'product:read', 'product:update'],
            'payload' => ['aclRoles' => [['id' => self::PRODUCT_ROLE], ['id' => self::ORDER_ROLE, 'name' => 'Orders']]],
            'expectedPayload' => ['aclRoles' => [['id' => self::ORDER_ROLE, 'name' => 'Orders']]],
            'expectedRoleIds' => [self::PRODUCT_ROLE],
        ];

        yield 'a link to a role that is not stored stays in the payload' => [
            'callerPrivileges' => ['user:update'],
            'payload' => ['aclRoles' => [['id' => self::UNKNOWN_ROLE]]],
            'expectedPayload' => ['aclRoles' => [['id' => self::UNKNOWN_ROLE]]],
            'expectedRoleIds' => [],
        ];

        yield 'a caller who may not update users gets the payload back unchanged' => [
            'callerPrivileges' => ['product:read', 'product:update'],
            'payload' => ['aclRoles' => [['id' => self::PRODUCT_ROLE]]],
            'expectedPayload' => ['aclRoles' => [['id' => self::PRODUCT_ROLE]]],
            'expectedRoleIds' => [],
        ];

        yield 'a payload without roles is returned unchanged' => [
            'callerPrivileges' => ['user:update'],
            'payload' => ['username' => 'jane'],
            'expectedPayload' => ['username' => 'jane'],
            'expectedRoleIds' => [],
        ];
    }

    public function testLeavesThePayloadOfAnAdministratorUnchanged(): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setIsAdmin(true);
        $payload = ['aclRoles' => [['id' => self::ORDER_ROLE]]];

        static::assertSame([$payload, []], $this->service->extractAssignableRoleIds($source, $payload));
    }

    #[DataProvider('provideIntegrationSources')]
    public function testLeavesThePayloadOfAnIntegrationUnchanged(?string $userId): void
    {
        $source = new AdminApiSource($userId, '0193a2b6c7d87e3f9a4b5c6d7e8f9a10');
        $source->setPermissions(['user:update', 'product:read', 'product:update']);
        $payload = ['aclRoles' => [['id' => self::PRODUCT_ROLE]]];

        static::assertSame([$payload, []], $this->service->extractAssignableRoleIds($source, $payload));
    }

    /**
     * @return \Generator<string, array{userId: string|null}>
     */
    public static function provideIntegrationSources(): \Generator
    {
        yield 'an integration that holds the privileges of the role' => ['userId' => null];
        yield 'an integration that acts for a user' => ['userId' => self::REGULAR_USER];
    }

    public function testRejectsARoleWithPrivilegesTheCallerLacks(): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['user:update', 'product:read', 'product:update', 'order:read']);

        $this->expectExceptionObject(ApiException::missingPrivileges(['order:delete']));

        $this->service->extractAssignableRoleIds($source, ['aclRoles' => [['id' => self::PRODUCT_ROLE], ['id' => self::ORDER_ROLE]]]);
    }

    public function testRejectsAnUpperCaseLinkToARoleWithPrivilegesTheCallerLacks(): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['user:update']);

        $this->expectExceptionObject(ApiException::missingPrivileges(['order:read', 'order:delete']));

        $this->service->extractAssignableRoleIds($source, ['aclRoles' => [['id' => strtoupper(self::ORDER_ROLE)]]]);
    }

    #[DataProvider('provideRoleAssignmentTargets')]
    public function testDecidesWhoMayAssignRolesToAUser(bool $callerIsAdmin, string $userId, bool $expected): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setIsAdmin($callerIsAdmin);
        $source->setPermissions(['user:update', 'acl_user_role:create']);

        static::assertSame($expected, $this->service->canAssignRolesTo($source, $userId, Context::createDefaultContext($source)));
    }

    /**
     * @return \Generator<string, array{callerIsAdmin: bool, userId: string, expected: bool}>
     */
    public static function provideRoleAssignmentTargets(): \Generator
    {
        yield 'a non-admin assigns roles to a regular user' => ['callerIsAdmin' => false, 'userId' => self::REGULAR_USER, 'expected' => true];
        yield 'a non-admin assigns roles to a user that is created with the request' => ['callerIsAdmin' => false, 'userId' => self::UNKNOWN_ROLE, 'expected' => true];
        yield 'a non-admin assigns no roles to an administrator' => ['callerIsAdmin' => false, 'userId' => self::ADMIN_USER, 'expected' => false];
        yield 'an upper case id still names the administrator' => ['callerIsAdmin' => false, 'userId' => '0193A2B6C7D87E3F9A4B5C6D7E8F9A0E', 'expected' => false];
        yield 'an administrator assigns roles to an administrator' => ['callerIsAdmin' => true, 'userId' => self::ADMIN_USER, 'expected' => true];
    }

    /**
     * @param list<string> $callerPrivileges
     */
    #[DataProvider('provideRoleRemovals')]
    public function testDecidesWhoMayRemoveRolesFromAUser(bool $callerIsAdmin, array $callerPrivileges, string $userId, bool $expected): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setIsAdmin($callerIsAdmin);
        $source->setPermissions($callerPrivileges);

        static::assertSame($expected, $this->service->canRemoveRolesFrom($source, $userId, Context::createDefaultContext($source)));
    }

    /**
     * @return \Generator<string, array{callerIsAdmin: bool, callerPrivileges: list<string>, userId: string, expected: bool}>
     */
    public static function provideRoleRemovals(): \Generator
    {
        yield 'a user manager removes roles from a regular user' => [
            'callerIsAdmin' => false,
            'callerPrivileges' => ['user:update'],
            'userId' => self::REGULAR_USER,
            'expected' => true,
        ];

        yield 'the privilege on the mapping is enough for a regular user' => [
            'callerIsAdmin' => false,
            'callerPrivileges' => ['acl_user_role:delete'],
            'userId' => self::REGULAR_USER,
            'expected' => true,
        ];

        yield 'a caller with neither privilege removes no roles' => [
            'callerIsAdmin' => false,
            'callerPrivileges' => ['user:read'],
            'userId' => self::REGULAR_USER,
            'expected' => false,
        ];

        yield 'a non-admin removes no roles from an administrator' => [
            'callerIsAdmin' => false,
            'callerPrivileges' => ['user:update', 'acl_user_role:delete'],
            'userId' => self::ADMIN_USER,
            'expected' => false,
        ];

        yield 'an administrator removes roles from an administrator' => [
            'callerIsAdmin' => true,
            'callerPrivileges' => [],
            'userId' => self::ADMIN_USER,
            'expected' => true,
        ];
    }
}
