<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CustomFields;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\BoolFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\CustomFieldsSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\DateTimeFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\IntFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\JsonFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\JsonUpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CustomFieldsSerializer::class)]
class CustomFieldsSerializerTest extends TestCase
{
    private StaticDefinitionInstanceRegistry $registry;

    private CustomFieldsSerializerTestDefinition $definition;

    private CustomFieldsSerializer $serializer;

    private WriteCommandQueue $queue;

    protected function setUp(): void
    {
        $this->registry = new StaticDefinitionInstanceRegistry(
            ['CustomFieldsSerializerTest' => $this->definition = new CustomFieldsSerializerTestDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $attributeService = static::createStub(CustomFieldService::class);
        $attributeService->method('getCustomField')->willReturn(new StringField('custom_text', 'customText'));

        $this->serializer = new CustomFieldsSerializer(
            $this->registry,
            static::createStub(ValidatorInterface::class),
            $attributeService
        );

        $this->queue = new WriteCommandQueue();
    }

    public function testEncodeQueuesAJsonUpdateForAnAlreadyExistingEntity(): void
    {
        $id = Uuid::randomHex();

        $encoded = $this->serializer->encode(
            $this->customFieldsField(),
            $this->existence($id, 'custom_fields_serializer_test'),
            new KeyValuePair('customFields', ['customText' => 'foo'], true),
            $this->parameters()
        );

        static::assertSame([], iterator_to_array($encoded), 'An existing entity is patched via a JSON update, not by writing the whole column');

        $commands = $this->queue->getCommandsInOrder($this->registry);
        static::assertCount(1, $commands);

        $command = $commands[0];
        static::assertInstanceOf(JsonUpdateCommand::class, $command);
        static::assertSame('custom_fields', $command->getStorageName());
        static::assertSame('custom_fields_serializer_test', $command->getEntityName());
        static::assertSame(['custom_text' => 'foo'], $command->getPayload(), 'The payload is keyed by the custom field storage name');
        static::assertSame(['id' => Uuid::fromHexToBytes($id)], $command->getPrimaryKey());
    }

    public function testEncodeQueuesNothingWhenTheExistenceHasNoEntityName(): void
    {
        $encoded = $this->serializer->encode(
            $this->customFieldsField(),
            $this->existence(Uuid::randomHex(), null),
            new KeyValuePair('customFields', ['customText' => 'foo'], true),
            $this->parameters()
        );

        static::assertSame([], iterator_to_array($encoded));
        static::assertSame([], $this->queue->getCommandsInOrder($this->registry));
    }

    #[DataProvider('emptyValuesProvider')]
    public function testDecodingEmptyValuesPreservesMappingAndSubsequentPopulatedValues(?string $value, bool $clearsMapping): void
    {
        $field = $this->customFieldsField();
        static::assertSame(['customText' => 'first'], $this->serializer->decode($field, '{"customText":"first"}'));

        static::assertSame($value === null || $value === '' ? null : [], $this->serializer->decode($field, $value));
        static::assertSame($clearsMapping, $field->getPropertyMapping() === []);
        static::assertSame(['customText' => 'second'], $this->serializer->decode($field, '{"customText":"second"}'));
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function emptyValuesProvider(): iterable
    {
        yield 'empty object clears previous mapping' => ['{}', true];
        yield 'empty array clears previous mapping' => ['[]', true];
        yield 'whitespace object keeps normal decoding' => [' { } ', true];
        yield 'whitespace array keeps normal decoding' => [' [ ] ', true];
        yield 'SQL null preserves previous mapping' => [null, false];
        yield 'empty string preserves previous mapping' => ['', false];
    }

    /**
     * @param array<string, string>|null $expected
     */
    #[DataProvider('defaultValuesProvider')]
    public function testOnlySqlNullUsesTheFieldDefault(?string $value, ?array $expected): void
    {
        $field = new class extends CustomFields {
            public function getDefault(): array
            {
                return ['default' => 'value'];
            }
        };

        static::assertSame($expected, $this->serializer->decode($field, $value));
    }

    /**
     * @return iterable<string, array{string|null, array<string, string>|null}>
     */
    public static function defaultValuesProvider(): iterable
    {
        yield 'SQL null uses default' => [null, ['default' => 'value']];
        yield 'empty string does not use default' => ['', null];
        yield 'empty object stays empty' => ['{}', []];
        yield 'empty array stays empty' => ['[]', []];
    }

    public function testMalformedJsonStillThrows(): void
    {
        $this->expectException(\JsonException::class);

        $this->serializer->decode($this->customFieldsField(), '{');
    }

    public function testDecodedArrayPreservesTypedValuesAndMappingState(): void
    {
        $fields = [
            'count' => new IntField('count', 'count'),
            'enabled' => new BoolField('enabled', 'enabled'),
            'date' => new DateTimeField('date', 'date'),
            'json' => new JsonField('json', 'json'),
        ];
        $attributeService = static::createStub(CustomFieldService::class);
        $attributeService->method('getCustomField')->willReturnCallback(static fn (string $name): \Shopware\Core\Framework\DataAbstractionLayer\Field\IntField|\Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField|\Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField|\Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField => $fields[$name]);
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $validator = static::createStub(ValidatorInterface::class);
        $serializers = [
            IntFieldSerializer::class => new IntFieldSerializer($validator, $registry),
            BoolFieldSerializer::class => new BoolFieldSerializer($validator, $registry),
            DateTimeFieldSerializer::class => new DateTimeFieldSerializer($validator, $registry),
            JsonFieldSerializer::class => new JsonFieldSerializer($validator, $registry),
        ];
        $registry->method('getSerializer')->willReturnCallback(static fn (string $class): \Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\IntFieldSerializer|\Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\BoolFieldSerializer|\Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\DateTimeFieldSerializer|\Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\JsonFieldSerializer => $serializers[$class]);
        $serializer = new CustomFieldsSerializer($registry, $validator, $attributeService);
        $field = $this->customFieldsField();
        $input = ['count' => '12', 'enabled' => 1, 'date' => '2026-01-02T03:04:05+00:00', 'json' => ['fraction' => 1.0, 'null' => null]];
        $expected = ['count' => 12, 'enabled' => true, 'date' => '2026-01-02T03:04:05+00:00', 'json' => ['fraction' => 1.0, 'null' => null]];

        static::assertSame($expected, $serializer->decodeArray($field, $input));
        static::assertSame(array_values($fields), $field->getPropertyMapping());
        static::assertSame($expected, $serializer->decode($field, json_encode($input, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)));
        static::assertSame([], $serializer->decodeArray($field, []));
        static::assertSame([], $field->getPropertyMapping());
    }

    private function customFieldsField(): CustomFields
    {
        $field = $this->definition->getField('customFields');
        static::assertInstanceOf(CustomFields::class, $field);

        return $field;
    }

    private function existence(string $id, ?string $entityName): EntityExistence
    {
        return new EntityExistence($entityName, ['id' => $id], true, false, false, []);
    }

    private function parameters(): WriteParameterBag
    {
        return new WriteParameterBag(
            $this->definition,
            WriteContext::createFromContext(Context::createDefaultContext()),
            '',
            $this->queue
        );
    }
}

/**
 * @internal
 */
class CustomFieldsSerializerTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'custom_fields_serializer_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
            new CustomFields('custom_fields', 'customFields'),
        ]);
    }
}
