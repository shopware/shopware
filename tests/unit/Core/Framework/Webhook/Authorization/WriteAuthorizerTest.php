<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Webhook\Authorization;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\AclRoleLoader;
use Shopware\Core\Framework\Api\Acl\AclRoles;
use Shopware\Core\Framework\Api\Acl\ApiCaller;
use Shopware\Core\Framework\Api\Acl\IdentityRoleMap;
use Shopware\Core\Framework\Api\Acl\IdentityType;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\RowLoader;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteOutcome;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Framework\Webhook\AclPrivilegeCollection;
use Shopware\Core\Framework\Webhook\Authorization\Subscription\Subscriber;
use Shopware\Core\Framework\Webhook\Authorization\Subscription\SubscriptionRefusals;
use Shopware\Core\Framework\Webhook\Authorization\Subscription\SubscriptionValidator;
use Shopware\Core\Framework\Webhook\Authorization\WriteAuthorizer;
use Shopware\Core\Framework\Webhook\WebhookDefinition;
use Shopware\Core\Framework\Webhook\WebhookException;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WriteAuthorizer::class)]
class WriteAuthorizerTest extends TestCase
{
    private const USER_ID = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6';

    private StaticDefinitionInstanceRegistry $registry;

    private SubscriptionValidator $validator;

    private AclRoleLoader $aclRoleLoader;

    private RowLoader $rowLoader;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = static::createStub(Connection::class);
        $this->connection->method('fetchFirstColumn')->willReturn([]);

        $this->rowLoader = static::createStub(RowLoader::class);
        $this->rowLoader->method('load')->willReturn([]);

        $this->registry = new StaticDefinitionInstanceRegistry(
            [WebhookDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $this->validator = static::createStub(SubscriptionValidator::class);
        $this->validator->method('validate')->willReturn(new SubscriptionRefusals());

        $this->aclRoleLoader = static::createStub(AclRoleLoader::class);
        $this->aclRoleLoader->method('getRoles')->willReturn(new IdentityRoleMap([self::USER_ID => new AclRoles(false, ['role'])], []));
        $this->aclRoleLoader->method('getPrivilegesForRoles')->willReturn([]);
    }

    public function testAnAppsWebhookCannotBeModifiedEvenByAnAdmin(): void
    {
        $update = $this->updateWebhook(['url' => 'https://example.com']);
        $this->storeWebhook($update, IdentityType::App, Uuid::randomHex());

        $this->assertViolation($this->authorize([$update]), WebhookException::APP_WEBHOOK_NOT_MODIFIABLE);
        $this->assertViolation($this->authorize([$update], $this->userContext(Uuid::randomHex(), isAdmin: true)), WebhookException::APP_WEBHOOK_NOT_MODIFIABLE);
    }

    public function testOnlyAnAdminMaySwitchAnAppsWebhookOnOrOff(): void
    {
        $update = $this->updateWebhook(['active' => 1]);
        $this->storeWebhook($update, IdentityType::App, Uuid::randomHex());

        static::assertSame([], $this->authorize([$update], $this->userContext(Uuid::randomHex(), isAdmin: true)));
        $this->assertViolation($this->authorize([$update]), WebhookException::APP_WEBHOOK_NOT_MODIFIABLE);
    }

    public function testAnAdminMayNotChangeMoreThanTheActiveFlagOfAnAppsWebhook(): void
    {
        $update = $this->updateWebhook(['active' => 1, 'url' => 'https://example.com']);
        $this->storeWebhook($update, IdentityType::App, Uuid::randomHex());

        $this->assertViolation($this->authorize([$update], $this->userContext(Uuid::randomHex(), isAdmin: true)), WebhookException::APP_WEBHOOK_NOT_MODIFIABLE);
    }

    public function testSwitchingOnAWebhookAnOperatorSwitchedOffNeedsAnAdminUserWhoMayMaintainPlugins(): void
    {
        $update = $this->updateWebhook(['active' => 1]);
        $this->storeWebhook($update, IdentityType::User, self::USER_ID);
        $webhookId = Uuid::fromBytesToHex($update->getPrimaryKey()['id']);
        $this->connection = $this->createMock(Connection::class);
        $this->connection->expects($this->once())->method('fetchFirstColumn')->willReturn([$webhookId]);

        $privileged = new AdminApiSource(self::USER_ID);
        $privileged->setPermissions(['system.plugin_maintain']);

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($update, $privileged): void {
            $this->assertViolation($this->authorize([$update]), WebhookException::WEBHOOK_OPERATOR_DISABLED);
            static::assertSame([], $this->authorize([$update], new Context($privileged)));
        });
    }

    public function testSwitchingOnIsNotCheckedAgainstTheHealthRecordsWithTheFlagOff(): void
    {
        $update = $this->updateWebhook(['active' => 1]);
        $this->storeWebhook($update, IdentityType::User, self::USER_ID);
        $this->connection = $this->createMock(Connection::class);
        $this->connection->expects($this->never())->method('fetchFirstColumn');

        Feature::withFeatureDisabled('WEBHOOKS_REWORK', function () use ($update): void {
            static::assertSame([], $this->authorize([$update]));
        });
    }

    public function testOnlyTheOwningUserMayModify(): void
    {
        $update = $this->updateWebhook(['url' => 'https://example.com']);
        $this->storeWebhook($update, IdentityType::User, self::USER_ID);

        static::assertSame([], $this->authorize([$update]));
        $this->assertViolation($this->authorize([$update], $this->userContext(Uuid::randomHex())), WebhookException::WEBHOOK_NOT_OWNED);
    }

    public function testOnlyTheOwningIntegrationMayModify(): void
    {
        $integrationId = Uuid::randomHex();
        $update = $this->updateWebhook(['url' => 'https://example.com']);
        $this->storeWebhook($update, IdentityType::Integration, $integrationId);

        static::assertSame([], $this->authorize([$update], new Context(new AdminApiSource(null, $integrationId))));
        $this->assertViolation($this->authorize([$update], new Context(new AdminApiSource(null, Uuid::randomHex()))), WebhookException::WEBHOOK_NOT_OWNED);
    }

    public function testADeleteIsCheckedLikeAnUpdate(): void
    {
        $delete = new DeleteCommand($this->webhookDefinition(), ['id' => Uuid::randomBytes()], static::createStub(EntityExistence::class));
        $this->storeWebhook($delete, IdentityType::User, Uuid::randomHex());

        $this->assertViolation($this->authorize([$delete]), WebhookException::WEBHOOK_NOT_OWNED);
    }

    public function testOnlyAnAdminMayModifyAWebhookWithoutOwner(): void
    {
        $update = $this->updateWebhook(['url' => 'https://example.com']);

        $this->assertViolation($this->authorize([$update]), WebhookException::WEBHOOK_NOT_OWNED);
        static::assertSame([], $this->authorize([$update], $this->userContext(Uuid::randomHex(), isAdmin: true)));
    }

    public function testAnAdminMayModifyAWebhookItDoesNotOwn(): void
    {
        $update = $this->updateWebhook(['url' => 'https://example.com']);
        $this->storeWebhook($update, IdentityType::User, Uuid::randomHex());

        static::assertSame([], $this->authorize([$update], $this->userContext(Uuid::randomHex(), isAdmin: true)));
    }

    public function testARejectedModificationIsNotCheckedFurther(): void
    {
        $update = $this->updateWebhook(['event_name' => 'product.written']);
        $this->storeWebhook($update, IdentityType::User, Uuid::randomHex());

        $this->validator = $this->createMock(SubscriptionValidator::class);
        $this->validator->expects($this->never())->method('validate');

        $this->assertViolation($this->authorize([$update]), WebhookException::WEBHOOK_NOT_OWNED);
    }

    public function testAnAppsIntegrationCannotGiveItsWebhookASecret(): void
    {
        $appIntegrationId = Uuid::randomHex();
        $integrationId = Uuid::randomHex();

        $this->assertSecretViolation($this->authorize(
            [$this->insertWebhook(secret: 'my-secret', ownerType: IdentityType::AppIntegration, ownerId: $appIntegrationId)],
            new Context(new AdminApiSource(null, $appIntegrationId))
        ));
        static::assertSame([], $this->authorize(
            [$this->insertWebhook(secret: 'my-secret', ownerType: IdentityType::Integration, ownerId: $integrationId)],
            new Context(new AdminApiSource(null, $integrationId))
        ));
    }

    public function testASecretCannotBeSetOnAWebhookOfAnAppsIntegrationEvenByAnAdmin(): void
    {
        $update = $this->updateWebhook(['secret' => 'my-secret']);
        $this->storeWebhook($update, IdentityType::AppIntegration, Uuid::randomHex());

        $this->assertSecretViolation($this->authorize([$update], $this->userContext(Uuid::randomHex(), isAdmin: true)));
    }

    public function testAnEmptyAclRoleListIsRejected(): void
    {
        $violations = $this->authorize([$this->insertWebhook(aclRoleIds: [])]);

        $this->assertAclRoleIdsViolation($violations, 'aclRoleIds must not be empty. Leave it out to use all of the owner\'s roles.');
    }

    public function testEmptyAclRoleEntriesAreRejected(): void
    {
        $violations = $this->authorize([$this->insertWebhook(aclRoleIds: ['role', '', '0'])]);

        $this->assertAclRoleIdsViolation($violations, 'aclRoleIds must not contain empty entries.');
    }

    public function testOnlyEventAndAclRoleChangesAreChecked(): void
    {
        $update = $this->updateWebhook(['url' => 'https://example.com']);
        $this->storeWebhook($update, IdentityType::User, self::USER_ID);

        $this->validator = $this->createMock(SubscriptionValidator::class);
        $this->validator->expects($this->never())->method('validate');

        static::assertSame([], $this->authorize([$update]));
    }

    public function testSystemWritesAreNotChecked(): void
    {
        $this->rowLoader = $this->createMock(RowLoader::class);
        $this->rowLoader->expects($this->never())->method('load');

        $this->validator = $this->createMock(SubscriptionValidator::class);
        $this->validator->expects($this->never())->method('validate');

        $violations = $this->authorize(
            [$this->updateWebhook(['event_name' => 'product.written']), $this->insertWebhook(aclRoleIds: [])],
            Context::createDefaultContext()
        );

        static::assertSame([], $violations);
    }

    public function testRefusalsRejectTheWrite(): void
    {
        $product = $this->insertWebhook('product.written');
        $order = $this->insertWebhook('order.written');
        $customer = $this->insertWebhook('customer.written');

        $this->validator = static::createStub(SubscriptionValidator::class);
        $this->validator->method('validate')->willReturn(new SubscriptionRefusals(
            notHookable: [$product->getDecodedPrimaryKey()['id'] => 'product.written'],
            notPermitted: [$order->getDecodedPrimaryKey()['id'] => 'order.written'],
            missingPrivileges: [$customer->getDecodedPrimaryKey()['id'] => ['customer:read']],
        ));

        $violations = $this->authorize([$product, $order, $customer]);

        static::assertCount(3, $violations);
        static::assertSame(WebhookException::webhookEventNotPermitted('product.written')->getMessage(), $violations[0]->getMessage());
        static::assertSame(WebhookException::webhookEventNotPermitted('order.written')->getMessage(), $violations[1]->getMessage());
        static::assertSame(WebhookException::webhookEventPrivilegesMissing('customer.written', ['customer:read'])->getMessage(), $violations[2]->getMessage());
    }

    public function testAnInsertIsCheckedWithThePrivilegesOfTheCallersRoles(): void
    {
        $insert = $this->insertWebhook();

        $this->aclRoleLoader = $this->createMock(AclRoleLoader::class);
        $this->aclRoleLoader->expects($this->once())
            ->method('getRoles')
            ->with([self::USER_ID], [])
            ->willReturn(new IdentityRoleMap([self::USER_ID => new AclRoles(false, ['role-a', 'role-b'])], []));
        $this->aclRoleLoader->method('getPrivilegesForRoles')->willReturn([
            'role-a' => new AclPrivilegeCollection(['product:read', 'order:read']),
            'role-b' => new AclPrivilegeCollection(['order:read', 'customer:read']),
        ]);

        $caller = ApiCaller::of(new AdminApiSource('user-id'));
        static::assertNotNull($caller);

        $this->validator = $this->createMock(SubscriptionValidator::class);
        $this->validator->expects($this->once())
            ->method('validate')
            ->with(
                [$insert->getDecodedPrimaryKey()['id'] => 'product.written'],
                [$insert->getDecodedPrimaryKey()['id'] => ['product:read', 'order:read', 'customer:read']],
                Subscriber::api($caller),
            )
            ->willReturn(new SubscriptionRefusals());

        $this->authorize([$insert]);
    }

    public function testAnUnrestrictedOwnerHoldsEveryPrivilege(): void
    {
        $insert = $this->insertWebhook();

        $this->aclRoleLoader = static::createStub(AclRoleLoader::class);
        $this->aclRoleLoader->method('getRoles')->willReturn(new IdentityRoleMap([self::USER_ID => new AclRoles(true, [])], []));
        $this->aclRoleLoader->method('getPrivilegesForRoles')->willReturn([]);

        $this->validator = $this->createMock(SubscriptionValidator::class);
        $this->validator->expects($this->once())
            ->method('validate')
            ->with([$insert->getDecodedPrimaryKey()['id'] => 'product.written'], [$insert->getDecodedPrimaryKey()['id'] => null])
            ->willReturn(new SubscriptionRefusals());

        $this->authorize([$insert]);
    }

    public function testAnUpdateIsCheckedWithTheStoredOwnersRolesAndTheNewEvent(): void
    {
        $update = $this->updateWebhook(['event_name' => 'order.written']);
        $this->storeWebhook($update, IdentityType::User, self::USER_ID);

        $this->aclRoleLoader = $this->createMock(AclRoleLoader::class);
        $this->aclRoleLoader->expects($this->once())
            ->method('getRoles')
            ->with([self::USER_ID], [])
            ->willReturn(new IdentityRoleMap([self::USER_ID => new AclRoles(false, ['role'])], []));
        $this->aclRoleLoader->method('getPrivilegesForRoles')->willReturn(['role' => new AclPrivilegeCollection(['order:read'])]);

        $this->validator = $this->createMock(SubscriptionValidator::class);
        $this->validator->expects($this->once())
            ->method('validate')
            ->with([$update->getDecodedPrimaryKey()['id'] => 'order.written'], [$update->getDecodedPrimaryKey()['id'] => ['order:read']])
            ->willReturn(new SubscriptionRefusals());

        static::assertSame([], $this->authorize([$update]));
    }

    public function testAclRoleIdsLimitTheOwnersRoles(): void
    {
        $insert = $this->insertWebhook(aclRoleIds: ['role-a']);

        $this->aclRoleLoader = static::createStub(AclRoleLoader::class);
        $this->aclRoleLoader->method('getRoles')->willReturn(new IdentityRoleMap([self::USER_ID => new AclRoles(false, ['role-a', 'role-b'])], []));
        $this->aclRoleLoader->method('getPrivilegesForRoles')->willReturn([
            'role-a' => new AclPrivilegeCollection(['product:read']),
            'role-b' => new AclPrivilegeCollection(['order:read']),
        ]);

        $this->validator = $this->createMock(SubscriptionValidator::class);
        $this->validator->expects($this->once())
            ->method('validate')
            ->with([$insert->getDecodedPrimaryKey()['id'] => 'product.written'], [$insert->getDecodedPrimaryKey()['id'] => ['product:read']])
            ->willReturn(new SubscriptionRefusals());

        $this->authorize([$insert]);
    }

    public function testAclRolesTheOwnerDoesNotHoldAreRejected(): void
    {
        $this->aclRoleLoader = static::createStub(AclRoleLoader::class);
        $this->aclRoleLoader->method('getRoles')->willReturn(new IdentityRoleMap([self::USER_ID => new AclRoles(false, ['role'])], []));
        $this->aclRoleLoader->method('getPrivilegesForRoles')->willReturn([
            'role' => new AclPrivilegeCollection([]),
            'other-role' => new AclPrivilegeCollection([]),
        ]);

        $violations = $this->authorize([$this->insertWebhook(aclRoleIds: ['role', 'other-role'])]);

        $this->assertAclRoleIdsViolation($violations, 'Role "other-role" is not held by the webhook\'s owner.');
    }

    public function testAnUnrestrictedOwnerMayListAnyExistingRole(): void
    {
        $this->aclRoleLoader = static::createStub(AclRoleLoader::class);
        $this->aclRoleLoader->method('getRoles')->willReturn(new IdentityRoleMap([self::USER_ID => new AclRoles(true, [])], []));
        $this->aclRoleLoader->method('getPrivilegesForRoles')->willReturn(['any-role' => new AclPrivilegeCollection([])]);

        static::assertSame([], $this->authorize([$this->insertWebhook(aclRoleIds: ['any-role'])]));
    }

    public function testRolesThatDoNotExistAreRejectedEvenForAnUnrestrictedOwner(): void
    {
        $this->aclRoleLoader = static::createStub(AclRoleLoader::class);
        $this->aclRoleLoader->method('getRoles')->willReturn(new IdentityRoleMap([self::USER_ID => new AclRoles(true, [])], []));
        $this->aclRoleLoader->method('getPrivilegesForRoles')->willReturn([]);

        $violations = $this->authorize([$this->insertWebhook(aclRoleIds: ['missing-role'])]);

        $this->assertAclRoleIdsViolation($violations, 'Role "missing-role" does not exist.');
    }

    public function testStoredAclRolesAreOnlyRejectedWhenWritten(): void
    {
        $update = $this->updateWebhook(['event_name' => 'product.written']);
        $this->storeWebhook($update, IdentityType::User, self::USER_ID, 'order.written', ['role', 'lost-role']);

        static::assertSame([], $this->authorize([$update]));
    }

    /**
     * @param list<WriteCommand> $commands
     *
     * @return list<HttpException>
     */
    private function authorize(array $commands, ?Context $context = null): array
    {
        return (new WriteAuthorizer($this->validator, $this->aclRoleLoader, new WriteOutcome($this->rowLoader), $this->connection))
            ->getViolations($commands, $context ?? $this->userContext(self::USER_ID));
    }

    /**
     * @param list<string>|null $aclRoleIds
     */
    private function storeWebhook(WriteCommand $command, IdentityType $ownerType, string $ownerId, string $eventName = 'product.written', ?array $aclRoleIds = null): void
    {
        $row = [
            'id' => $command->getPrimaryKey()['id'],
            'app_id' => null,
            'owner_integration_id' => null,
            'owner_user_id' => null,
            'owner_type' => $ownerType->value,
            'event_name' => $eventName,
            'acl_role_ids' => $aclRoleIds === null ? null : json_encode($aclRoleIds, \JSON_THROW_ON_ERROR),
        ];
        $row[$this->ownerColumn($ownerType)] = Uuid::fromHexToBytes($ownerId);

        $this->rowLoader = static::createStub(RowLoader::class);
        $this->rowLoader->method('load')->willReturn([$row]);
    }

    private function ownerColumn(IdentityType $ownerType): string
    {
        return match ($ownerType) {
            IdentityType::App => 'app_id',
            IdentityType::Integration, IdentityType::AppIntegration => 'owner_integration_id',
            IdentityType::User => 'owner_user_id',
        };
    }

    private function userContext(string $userId, bool $isAdmin = false): Context
    {
        $source = new AdminApiSource($userId);
        $source->setIsAdmin($isAdmin);

        return new Context($source);
    }

    private function webhookDefinition(): WebhookDefinition
    {
        $definition = $this->registry->getByEntityName(WebhookDefinition::ENTITY_NAME);
        static::assertInstanceOf(WebhookDefinition::class, $definition);

        return $definition;
    }

    /**
     * @param list<string>|null $aclRoleIds
     */
    private function insertWebhook(
        string $eventName = 'product.written',
        ?array $aclRoleIds = null,
        ?string $secret = null,
        IdentityType $ownerType = IdentityType::User,
        string $ownerId = self::USER_ID,
    ): InsertCommand {
        $id = Uuid::randomBytes();
        $payload = ['id' => $id, 'event_name' => $eventName, $this->ownerColumn($ownerType) => Uuid::fromHexToBytes($ownerId), 'owner_type' => $ownerType->value];
        if ($aclRoleIds !== null) {
            $payload['acl_role_ids'] = json_encode($aclRoleIds, \JSON_THROW_ON_ERROR);
        }

        if ($secret !== null) {
            $payload['secret'] = $secret;
        }

        return new InsertCommand($this->webhookDefinition(), $payload, ['id' => $id], static::createStub(EntityExistence::class), '/insert');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function updateWebhook(array $payload): UpdateCommand
    {
        return new UpdateCommand(
            $this->webhookDefinition(),
            $payload,
            ['id' => Uuid::randomBytes()],
            static::createStub(EntityExistence::class),
            '/update'
        );
    }

    /**
     * @param list<HttpException> $violations
     */
    private function assertViolation(array $violations, string $errorCode): void
    {
        static::assertCount(1, $violations);
        static::assertSame($errorCode, $violations[0]->getErrorCode());
    }

    /**
     * @param list<HttpException> $violations
     */
    private function assertSecretViolation(array $violations): void
    {
        static::assertCount(1, $violations);
        static::assertInstanceOf(WriteConstraintViolationException::class, $violations[0]);
        static::assertSame('/secret', $violations[0]->getViolations()->get(0)->getPropertyPath());
    }

    /**
     * @param list<HttpException> $violations
     */
    private function assertAclRoleIdsViolation(array $violations, string $message): void
    {
        static::assertCount(1, $violations);
        static::assertInstanceOf(WriteConstraintViolationException::class, $violations[0]);

        $constraintViolations = $violations[0]->getViolations();
        static::assertCount(1, $constraintViolations);
        static::assertSame('/aclRoleIds', $constraintViolations->get(0)->getPropertyPath());
        static::assertSame($message, $constraintViolations->get(0)->getMessage());
    }
}
