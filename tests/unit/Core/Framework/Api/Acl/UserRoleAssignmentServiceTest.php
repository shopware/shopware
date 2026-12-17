<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Acl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\AclRoleLoader;
use Shopware\Core\Framework\Api\Acl\UserRoleAssignmentService;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\AclPrivilegeCollection;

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

        $this->service = new UserRoleAssignmentService($loader);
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

    public function testRejectsARoleWithPrivilegesTheCallerLacks(): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['user:update', 'product:read', 'product:update', 'order:read']);

        $this->expectExceptionObject(ApiException::missingPrivileges(['order:delete']));

        $this->service->extractAssignableRoleIds($source, ['aclRoles' => [['id' => self::PRODUCT_ROLE], ['id' => self::ORDER_ROLE]]]);
    }
}
