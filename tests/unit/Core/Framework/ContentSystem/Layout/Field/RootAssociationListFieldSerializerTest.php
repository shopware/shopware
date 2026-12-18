<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Field;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Field\RootAssociationListField;
use Shopware\Core\Framework\ContentSystem\Layout\Field\RootAssociationListFieldSerializer;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationListValidator;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Assert\WriteViolations;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RootAssociationListFieldSerializer::class)]
class RootAssociationListFieldSerializerTest extends TestCase
{
    #[TestDox('encodes a list of association paths to the bytes the codec stores')]
    public function testEncodesAValidList(): void
    {
        $encoded = iterator_to_array($this->serializer()->encode(
            $this->field(),
            $this->newRow(),
            new KeyValuePair('rootAssociations', ['manufacturer', 'manufacturer.media'], true),
            $this->parameters(),
        ));

        static::assertSame(['root_associations' => '["manufacturer","manufacturer.media"]'], $encoded);
    }

    #[TestDox('rejects a null list on a new row as a NotNull constraint violation of the field')]
    public function testRejectsANullListAsAConstraintViolation(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/rootAssociations' => NotNull::IS_NULL_ERROR],
            fn (): array => iterator_to_array($this->serializer()->encode(
                $this->field(),
                $this->newRow(),
                new KeyValuePair('rootAssociations', null, true),
                $this->parameters(),
            )),
        );
    }

    #[TestDox('rejects each malformed path as a constraint violation pointing at its index')]
    public function testRejectsAMalformedPathAtItsIndex(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/rootAssociations/1' => RootAssociationList::INVALID_ERROR, '/0/rootAssociations/2' => RootAssociationList::INVALID_ERROR],
            fn (): array => iterator_to_array($this->serializer()->encode(
                $this->field(),
                $this->newRow(),
                new KeyValuePair('rootAssociations', ['manufacturer', 'media.', 3], true),
                $this->parameters(),
            )),
        );
    }

    #[TestDox('rejects a value that is not a list as a constraint violation of the field')]
    public function testRejectsAMapAsAConstraintViolation(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/rootAssociations' => RootAssociationList::INVALID_ERROR],
            fn (): array => iterator_to_array($this->serializer()->encode(
                $this->field(),
                $this->newRow(),
                new KeyValuePair('rootAssociations', ['a' => 'manufacturer'], true),
                $this->parameters(),
            )),
        );
    }

    #[TestDox('decodes the stored bytes to the list, and a null column to null')]
    public function testDecodesTheStoredList(): void
    {
        static::assertSame(['manufacturer', 'manufacturer.media'], $this->serializer()->decode($this->field(), '["manufacturer","manufacturer.media"]'));
        static::assertNull($this->serializer()->decode($this->field(), null));
    }

    #[DataProvider('malformedStoredValueProvider')]
    #[TestDox('throws on a stored value that is $_dataName')]
    public function testDecodeThrowsOnAMalformedStoredValue(mixed $stored): void
    {
        $this->expectException(ContentSystemException::class);

        $this->serializer()->decode($this->field(), $stored);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedStoredValueProvider(): iterable
    {
        yield 'not a string' => [['manufacturer']];
        yield 'a JSON object' => ['{"a":"manufacturer"}'];
        yield 'a list with a malformed path' => ['["media."]'];
    }

    #[TestDox('refuses a field it does not serialize')]
    public function testRefusesAForeignField(): void
    {
        $field = new JsonField('root_associations', 'rootAssociations');

        $this->expectExceptionObject(ContentSystemException::invalidFieldType(RootAssociationListField::class, JsonField::class));

        $this->serializer()->decode($field, '[]');
    }

    private function serializer(): RootAssociationListFieldSerializer
    {
        $rule = new RootAssociationPathRule();
        $validator = Validation::createValidatorBuilder()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([RootAssociationListValidator::class => new RootAssociationListValidator($rule)]))
            ->getValidator();

        return new RootAssociationListFieldSerializer(
            $validator,
            static::createStub(DefinitionInstanceRegistry::class),
            new StoredTreeCodec(new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class)), $rule),
            $rule,
        );
    }

    private function field(): RootAssociationListField
    {
        $field = new RootAssociationListField('root_associations', 'rootAssociations');
        $field->addFlags(new Required());
        $field->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $field;
    }

    private function newRow(): EntityExistence
    {
        return new EntityExistence('content_layout', ['id' => 'layout'], false, false, false, []);
    }

    private function parameters(): WriteParameterBag
    {
        $definition = static::createStub(EntityDefinition::class);
        $definition->method('getEntityName')->willReturn('content_layout');

        return new WriteParameterBag($definition, WriteContext::createFromContext(Context::createDefaultContext()), '/0', new WriteCommandQueue());
    }
}
