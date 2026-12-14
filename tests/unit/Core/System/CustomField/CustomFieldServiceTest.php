<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\CustomField;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\CustomField\Aggregate\CustomFieldSet\CustomFieldSetDefinition;
use Shopware\Core\System\CustomField\CustomFieldEvents;
use Shopware\Core\System\CustomField\CustomFieldException;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\System\CustomField\CustomFieldTypes;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CustomFieldService::class)]
class CustomFieldServiceTest extends TestCase
{
    private const VALID_NAME = 'valid_name';

    private const INVALID_NAME = 'invalid-name';

    private Connection&Stub $connection;

    private CustomFieldService $customFieldService;

    private WriteContext $writeContext;

    protected function setUp(): void
    {
        $this->connection = static::createStub(Connection::class);
        $this->customFieldService = new CustomFieldService($this->connection);
        $this->writeContext = WriteContext::createFromContext(
            Context::createDefaultContext()
        );
    }

    /**
     * @param class-string<object> $expected
     */
    #[DataProvider('getCustomFieldValues')]
    public function testGetCustomField(?string $type, string $expected): void
    {
        $attributeName = 'test';
        $this->connection->method('fetchAllKeyValue')->willReturn([
            $attributeName => $type,
        ]);

        $result = $this->customFieldService->getCustomField($attributeName);

        static::assertInstanceOf($expected, $result);
        static::assertInstanceOf(ApiAware::class, $result->getFlags()[0]);
    }

    /**
     * @return iterable<string, array{type: string|null, expected: class-string<Field>|null}>
     */
    public static function getCustomFieldValues(): iterable
    {
        yield 'int' => ['type' => CustomFieldTypes::INT, 'expected' => IntField::class];
        yield 'float' => ['type' => CustomFieldTypes::FLOAT, 'expected' => FloatField::class];
        yield 'bool' => ['type' => CustomFieldTypes::BOOL, 'expected' => BoolField::class];
        yield 'datetime' => ['type' => CustomFieldTypes::DATETIME, 'expected' => DateTimeField::class];
        yield 'text' => ['type' => CustomFieldTypes::TEXT, 'expected' => LongTextField::class];
        yield 'html' => ['type' => CustomFieldTypes::HTML, 'expected' => LongTextField::class];
        yield 'price' => ['type' => CustomFieldTypes::PRICE, 'expected' => PriceField::class];
        yield 'unknown' => ['type' => 'unknown', 'expected' => JsonField::class];
    }

    #[DoesNotPerformAssertions]
    #[DataProvider('getValidCustomFieldNames')]
    public function testValidateCustomFieldValidName(string $name): void
    {
        $event = EntityWriteEvent::create(
            $this->writeContext,
            [$this->createCommand($name)],
        );

        $this->customFieldService->validateBeforeWrite($event);
    }

    #[DataProvider('getInvalidCustomFieldNames')]
    public function testValidateCustomFieldInvalidName(string $name): void
    {
        $event = EntityWriteEvent::create(
            $this->writeContext,
            [$this->createCommand($name)],
        );

        static::expectExceptionObject(
            CustomFieldException::customFieldNameInvalid($name)
        );

        $this->customFieldService->validateBeforeWrite($event);
    }

    /**
     * @return iterable<string, array{name: string}>
     */
    public static function getValidCustomFieldNames(): iterable
    {
        yield 'valid' => ['name' => self::VALID_NAME];
        yield 'valid: start with underscore' => ['name' => '_valid_name'];
        yield 'valid: contains digits' => ['name' => 'valid_name_123'];
        yield 'valid: contains ASCII chars' => ['name' => 'valid_name_äöü'];
    }

    /**
     * @return iterable<string, array{name: string}>
     */
    public static function getInvalidCustomFieldNames(): iterable
    {
        yield 'invalid: start with digits' => ['name' => '123_invalid_name'];
        yield 'invalid: start with special chars' => ['name' => '@_invalid_name'];
        yield 'invalid: contains spaces' => ['name' => 'invalid name'];
        yield 'invalid: contains hyphens' => ['name' => 'invalid-name'];
        yield 'invalid: contains new line' => ['name' => 'invalid\nName'];
    }

    public function testGetCustomFieldNameNotExistingWillFallbackToJson(): void
    {
        $this->connection->method('fetchAllKeyValue')->willReturn([]);

        $result = $this->customFieldService->getCustomField('test');
        static::assertInstanceOf(JsonField::class, $result);
    }

    public function testGetCustomFieldShouldNotRefetch(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([
                ['test' => CustomFieldTypes::TEXT],
            ]);

        $customFieldService = new CustomFieldService($connection);
        $customFieldService->getCustomField('test');
        $customFieldService->getCustomField('test');
    }

    public function testGetCustomFieldShouldNotRefetchWithoutFields(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([]);

        $customFieldService = new CustomFieldService($connection);
        $customFieldService->getCustomField('test');
        $customFieldService->getCustomField('test');
    }

    public function testReset(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))
            ->method('fetchAllKeyValue')
            ->willReturnOnConsecutiveCalls(
                [],
                ['test' => CustomFieldTypes::TEXT],
            );

        $customFieldService = new CustomFieldService($connection);
        static::assertInstanceOf(JsonField::class, $customFieldService->getCustomField('test'));
        $customFieldService->reset();
        static::assertInstanceOf(LongTextField::class, $customFieldService->getCustomField('test'));
    }

    public function testSubscribedEvents(): void
    {
        $events = CustomFieldService::getSubscribedEvents();

        static::assertSame(
            [
                CustomFieldEvents::CUSTOM_FIELD_DELETED_EVENT => 'reset',
                CustomFieldEvents::CUSTOM_FIELD_WRITTEN_EVENT => 'reset',
                EntityWriteEvent::class => 'validateBeforeWrite',
            ],
            $events
        );
    }

    #[DoesNotPerformAssertions]
    public function testValidateWithoutNameShouldSkipValidation(): void
    {
        $command = $this->createCommand(null);

        $event = EntityWriteEvent::create(
            $this->writeContext,
            [$command],
        );

        $this->customFieldService->validateBeforeWrite($event);
    }

    #[DoesNotPerformAssertions]
    public function testValidateWithDifferentEntityShouldSkipValidation(): void
    {
        $command = $this->createCommand(
            self::INVALID_NAME,
            CustomerDefinition::ENTITY_NAME,
            [CustomerDefinition::class]
        );

        $event = EntityWriteEvent::create(
            $this->writeContext,
            [$command],
        );

        $this->customFieldService->validateBeforeWrite($event);
    }

    #[DoesNotPerformAssertions]
    public function testValidateWithEmptyCommandsShouldSkipValidation(): void
    {
        $event = EntityWriteEvent::create(
            $this->writeContext,
            [],
        );

        $this->customFieldService->validateBeforeWrite($event);
    }

    #[DoesNotPerformAssertions]
    public function testValidNameShouldPassValidation(): void
    {
        $command = $this->createCommand(self::VALID_NAME);

        $event = EntityWriteEvent::create(
            $this->writeContext,
            [$command],
        );

        $this->customFieldService->validateBeforeWrite($event);
    }

    /**
     * @param array<int, class-string<EntityDefinition>> $registryDefinitions
     */
    private function createCommand(
        ?string $name,
        string $commandEntity = CustomFieldSetDefinition::ENTITY_NAME,
        array $registryDefinitions = [CustomFieldSetDefinition::class]
    ): InsertCommand {
        $registry = new StaticDefinitionInstanceRegistry(
            $registryDefinitions,
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        $payload = $name ? ['name' => $name] : [];

        $entityExistence = new EntityExistence(
            $commandEntity,
            $payload,
            true,
            false,
            false,
            []
        );

        return new InsertCommand(
            $registry->getByEntityName($commandEntity),
            $payload,
            ['id' => Uuid::randomBytes()],
            $entityExistence,
            '/0'
        );
    }
}
