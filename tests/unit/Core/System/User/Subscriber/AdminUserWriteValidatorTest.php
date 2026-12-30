<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\User\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\RowLoader;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\CascadeDeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\SetNullOnDeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteOutcome;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\Aggregate\UserAccessKey\UserAccessKeyDefinition;
use Shopware\Core\System\User\Subscriber\AdminUserWriteValidator;
use Shopware\Core\System\User\UserDefinition;
use Shopware\Core\System\User\UserException;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(AdminUserWriteValidator::class)]
class AdminUserWriteValidatorTest extends TestCase
{
    private StaticDefinitionInstanceRegistry $registry;

    /**
     * @var RowLoader&Stub
     */
    private RowLoader $rowLoader;

    private string $callerId;

    protected function setUp(): void
    {
        $this->registry = new StaticDefinitionInstanceRegistry(
            [UserDefinition::class, UserAccessKeyDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $this->rowLoader = static::createStub(RowLoader::class);
        $this->callerId = Uuid::randomBytes();
    }

    /**
     * @param list<string> $operations
     */
    #[DataProvider('userWrites')]
    public function testUserWrites(?bool $storedAdmin, bool $ownUser, array $operations, bool $allowed): void
    {
        $id = $ownUser ? $this->callerId : Uuid::randomBytes();
        $this->rowLoader->method('load')->willReturn($storedAdmin === null ? [] : [['id' => $id, 'admin' => (int) $storedAdmin]]);
        $definition = $this->registry->getByEntityName(UserDefinition::ENTITY_NAME);
        $existence = static::createStub(EntityExistence::class);
        $commands = [];
        foreach ($operations as $operation) {
            $commands[] = match ($operation) {
                'delete' => new DeleteCommand($definition, ['id' => $id], $existence),
                'create' => new InsertCommand($definition, ['email' => 'new@example.com', 'username' => 'new'], ['id' => $id], $existence, ''),
                default => new UpdateCommand($definition, [$operation => 'changed'], ['id' => $id], $existence, ''),
            };
        }

        if (!$allowed) {
            $this->expectExceptionObject(UserException::userChangeNotAllowed());
        }

        $this->validate($commands);
    }

    /**
     * @return iterable<string, array{?bool, bool, list<string>, bool}>
     */
    public static function userWrites(): iterable
    {
        yield 'create a new user with credentials' => [null, false, ['create'], true];
        yield 'edit another users profile' => [false, false, ['first_name'], true];
        yield 'edit an administrators profile' => [true, false, ['first_name'], true];
        yield 'rename a regular user' => [false, false, ['username'], true];
        yield 'deactivate a regular user' => [false, false, ['active'], true];
        yield 'cannot rename an administrator' => [true, false, ['username'], false];
        yield 'cannot deactivate an administrator' => [true, false, ['active'], false];
        yield 'cannot change another users password' => [false, false, ['password'], false];
        yield 'cannot change another users email' => [false, false, ['email'], false];
        yield 'a later profile update cannot hide a credential write' => [false, false, ['email', 'first_name'], false];
        yield 'cannot delete another user' => [false, false, ['delete'], false];
        yield 'can change own credentials' => [false, true, ['password', 'email'], true];
        yield 'can delete own user' => [false, true, ['delete'], true];
        yield 'cannot recreate another regular user' => [false, false, ['delete', 'create'], false];
        yield 'cannot recreate another administrator' => [true, false, ['delete', 'create'], false];
        yield 'can recreate own regular user' => [false, true, ['delete', 'create'], true];
        yield 'cannot hide another users credential write by recreating them' => [false, false, ['password', 'delete', 'create'], false];
        yield 'cannot recreate another user even when deleting them again' => [false, false, ['delete', 'create', 'delete'], false];
        yield 'a new user can be created deleted and recreated' => [null, false, ['create', 'delete', 'create'], true];
    }

    /**
     * @param list<string> $operations
     */
    #[DataProvider('accessKeyWrites')]
    public function testAccessKeyWrites(?bool $storedOwnKey, array $operations, bool $allowed): void
    {
        $id = Uuid::randomBytes();
        $otherUserId = Uuid::randomBytes();
        $this->rowLoader->method('load')->willReturn($storedOwnKey === null ? [] : [
            ['id' => $id, 'user_id' => $storedOwnKey ? $this->callerId : $otherUserId],
        ]);
        $definition = $this->registry->getByEntityName(UserAccessKeyDefinition::ENTITY_NAME);
        $existence = static::createStub(EntityExistence::class);
        $commands = [];
        foreach ($operations as $operation) {
            $commands[] = match ($operation) {
                'delete' => new DeleteCommand($definition, ['id' => $id], $existence),
                'create own', 'create other' => new InsertCommand($definition, ['user_id' => $operation === 'create own' ? $this->callerId : $otherUserId], ['id' => $id], $existence, ''),
                default => new UpdateCommand($definition, ['write_access' => 1], ['id' => $id], $existence, ''),
            };
        }

        if (!$allowed) {
            $this->expectExceptionObject(UserException::userChangeNotAllowed());
        }

        $this->validate($commands);
    }

    /**
     * @return iterable<string, array{?bool, list<string>, bool}>
     */
    public static function accessKeyWrites(): iterable
    {
        yield 'create own key' => [null, ['create own'], true];
        yield 'cannot create another users key' => [null, ['create other'], false];
        yield 'update own key' => [true, ['update'], true];
        yield 'cannot update another users key' => [false, ['update'], false];
        yield 'delete own key' => [true, ['delete'], true];
        yield 'cannot delete another users key' => [false, ['delete'], false];
        yield 'cannot take over another users key by recreating it' => [false, ['delete', 'create own'], false];
        yield 'cannot recreate another users key for its owner' => [false, ['delete', 'create other'], false];
        yield 'can recreate own key' => [true, ['delete', 'create own'], true];
        yield 'cannot recreate own key for another user' => [true, ['delete', 'create other'], false];
        yield 'cannot hide a forbidden insert by deleting it' => [null, ['create other', 'delete'], false];
        yield 'cannot hide a forbidden insert by recreating it for self' => [null, ['create other', 'delete', 'create own'], false];
        yield 'cannot hide a forbidden insert between own key writes' => [true, ['delete', 'create other', 'delete', 'create own'], false];
        yield 'can create delete and recreate own new key' => [null, ['create own', 'delete', 'create own'], true];
    }

    public function testCascadeSideEffectsDoNotRestrictDeletingRelatedEntities(): void
    {
        $this->rowLoader->method('load')->willReturn([['id' => Uuid::randomBytes(), 'admin' => 1, 'user_id' => Uuid::randomBytes()]]);
        $existence = static::createStub(EntityExistence::class);

        $this->validate([
            new CascadeDeleteCommand($this->registry->getByEntityName(UserAccessKeyDefinition::ENTITY_NAME), ['id' => Uuid::randomBytes()], $existence),
            new SetNullOnDeleteCommand($this->registry->getByEntityName(UserDefinition::ENTITY_NAME), ['email' => null], ['id' => Uuid::randomBytes()], $existence, '', false),
        ]);
    }

    public function testSystemScopeDoesNotExemptAnAdminApiCaller(): void
    {
        $context = new Context(new AdminApiSource(Uuid::fromBytesToHex($this->callerId)));
        $this->expectExceptionObject(UserException::userChangeNotAllowed());

        $context->scope(Context::SYSTEM_SCOPE, fn () => $this->validate([$this->insertKeyForAnotherUser()], $context));
    }

    public function testAnIntegrationCannotOwnAnotherUsersKey(): void
    {
        $this->expectExceptionObject(UserException::userChangeNotAllowed());

        $this->validate([$this->insertKeyForAnotherUser()], new Context(new AdminApiSource(null, Uuid::randomHex())));
    }

    public function testAdministratorsAndSystemSourcesAreExempt(): void
    {
        $source = new AdminApiSource(Uuid::fromBytesToHex($this->callerId));
        $source->setIsAdmin(true);

        $this->validate([$this->insertKeyForAnotherUser()], new Context($source));
        $this->validate([$this->insertKeyForAnotherUser()], Context::createDefaultContext());
    }

    private function insertKeyForAnotherUser(): InsertCommand
    {
        return new InsertCommand(
            $this->registry->getByEntityName(UserAccessKeyDefinition::ENTITY_NAME),
            ['user_id' => Uuid::randomBytes()],
            ['id' => Uuid::randomBytes()],
            static::createStub(EntityExistence::class),
            ''
        );
    }

    /**
     * @param list<WriteCommand> $commands
     */
    private function validate(array $commands, ?Context $context = null): void
    {
        $event = new PreWriteValidationEvent(
            WriteContext::createFromContext($context ?? new Context(new AdminApiSource(Uuid::fromBytesToHex($this->callerId)))),
            $commands
        );

        (new AdminUserWriteValidator(new WriteOutcome($this->rowLoader)))->preValidate($event);

        static::assertCount(0, $event->getExceptions()->getExceptions());
    }
}
