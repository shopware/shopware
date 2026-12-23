<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\BoolFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\System\Country\CountryDefinition;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(BoolFieldSerializer::class)]
class BoolFieldSerializerTest extends TestCase
{
    private BoolFieldSerializer $serializer;

    private WriteParameterBag $parameters;

    protected function setUp(): void
    {
        $this->serializer = new BoolFieldSerializer(
            Validation::createValidator(),
            static::createStub(DefinitionInstanceRegistry::class)
        );
        $this->parameters = new WriteParameterBag(
            new CountryDefinition(),
            WriteContext::createFromContext(Context::createDefaultContext()),
            '',
            new WriteCommandQueue()
        );
    }

    public function testRejectsFieldWithoutStorage(): void
    {
        $field = new TranslatedField('testFlag');

        $this->expectExceptionObject(DataAbstractionLayerException::invalidSerializerField(BoolFieldSerializer::class, $field));

        $this->encodeValue($field, value: true);
    }

    #[DataProvider('provideRejectedValues')]
    public function testRejectsInvalidValue(BoolField $field, ?string $value, string $expectedCode): void
    {
        try {
            $this->encodeValue($field, $value);
            static::fail('Expected a boolean constraint violation.');
        } catch (WriteConstraintViolationException $exception) {
            $violations = $exception->getViolations();

            static::assertCount(1, $violations);
            static::assertSame($expectedCode, $violations->get(0)->getCode());
        }
    }

    /**
     * @return iterable<string, array{BoolField, string|null, string}>
     */
    public static function provideRejectedValues(): iterable
    {
        yield 'required boolean rejects null' => [(new BoolField('test_flag', 'testFlag'))->addFlags(new Required()), null, NotNull::IS_NULL_ERROR];
        yield 'optional boolean rejects a string' => [new BoolField('test_flag', 'testFlag'), 'false', Type::INVALID_TYPE_ERROR];
    }

    #[DataProvider('provideAcceptedValues')]
    public function testEncodesAcceptedValue(BoolField $field, ?bool $value, ?int $expected): void
    {
        static::assertSame(['test_flag' => $expected], $this->encodeValue($field, $value));
    }

    /**
     * @return iterable<string, array{BoolField, ?bool, ?int}>
     */
    public static function provideAcceptedValues(): iterable
    {
        yield 'optional boolean accepts null' => [new BoolField('test_flag', 'testFlag'), null, null];
        yield 'required boolean accepts false' => [(new BoolField('test_flag', 'testFlag'))->addFlags(new Required()), false, 0];
        yield 'required boolean accepts true' => [(new BoolField('test_flag', 'testFlag'))->addFlags(new Required()), true, 1];
    }

    #[DataProvider('provideStoredValues')]
    public function testDecodesStoredValue(?string $value, ?bool $expected): void
    {
        static::assertSame($expected, $this->serializer->decode(new BoolField('test_flag', 'testFlag'), $value));
    }

    /**
     * @return iterable<string, array{?string, ?bool}>
     */
    public static function provideStoredValues(): iterable
    {
        yield 'null remains null' => [null, null];
        yield 'string zero becomes false' => ['0', false];
        yield 'string one becomes true' => ['1', true];
    }

    /**
     * @return array<string, int|null>
     */
    private function encodeValue(Field $field, mixed $value): array
    {
        return iterator_to_array($this->serializer->encode(
            $field,
            EntityExistence::createEmpty(),
            new KeyValuePair($field->getPropertyName(), $value, isRaw: true),
            $this->parameters
        ));
    }
}
