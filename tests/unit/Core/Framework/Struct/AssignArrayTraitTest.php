<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Struct;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Struct\AssignArrayTrait;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Struct\StructException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Tests\Unit\Core\Framework\Struct\Fixture\AssignTestCollection;
use Shopware\Tests\Unit\Core\Framework\Struct\Fixture\AssignTestStruct;

/**
 * @internal
 */
#[Package('framework')]
#[CoversTrait(AssignArrayTrait::class)]
class AssignArrayTraitTest extends TestCase
{
    public function testSerializedAssign(): void
    {
        $stdClass = new \stdClass();
        $arrayStruct = new ArrayStruct();
        $assignTestStruct = (new AssignTestStruct([]))->assign(['string' => 'Hello World', 'float' => 123.456]);
        $collection = new ProductCollection();
        $assignTestCollection = new AssignTestCollection([$assignTestStruct]);

        $data = [
            'id' => 'some-uuid',
            'int' => 1,
            'float' => 1.2,
            'string' => 'some-string',
            'bool' => true,
            'array' => ['key' => 'value'],
            'stdClass' => $stdClass,
            'struct' => $arrayStruct,
            'assignTestStruct' => $assignTestStruct,
            'mixedType' => $stdClass,
            'collection' => $collection,
            'assignCollection' => $assignTestCollection,
            'doubleTypeCollection' => $collection,
            'randomArrayProperty' => [['id' => 'some-uuid-1'], ['id' => 'some-uuid-2']],
        ];

        $struct = (new AssignTestStruct([]))->assign($data);

        static::assertSame($data['id'], $struct->getId());
        static::assertSame($data['id'], $struct->getVars()['_uniqueIdentifier']);
        static::assertSame($data['int'], $struct->getInt()); // "1", because setter method is not called
        static::assertSame($data['float'], $struct->getFloat());
        static::assertSame($data['string'], $struct->getString());
        static::assertSame($data['bool'], $struct->getBool());
        static::assertSame($data['array'], $struct->getArray());
        static::assertSame($stdClass, $struct->getStdClass());
        static::assertSame($arrayStruct, $struct->getStruct());
        static::assertSame($assignTestStruct, $struct->getAssignTestStruct());
        static::assertSame($stdClass, $struct->getMixedType());
        static::assertSame($collection, $struct->getCollection());
        static::assertSame($assignTestCollection, $struct->getAssignCollection());
        static::assertSame($collection, $struct->getDoubleTypeCollection());
    }

    public function testAssignObjectNotRecursive(): void
    {
        $class = new \stdClass();
        $class->test = 'value';

        $structString = (new AssignTestStruct([]))->assign(['stdClass' => $class]);

        static::assertInstanceOf(\stdClass::class, $structString->getStdClass());
        static::assertSame('value', $structString->getStdClass()->test);
    }

    public function testSerializedAssignRecursive(): void
    {
        $data = [
            'id' => 'some-uuid',
            'int' => 1,
            'float' => 1.2,
            'string' => 'some-string',
            'bool' => true,
            'array' => ['key' => 'value'],
            'stdClass' => new \stdClass(),
            'assignTestStruct' => ['string' => 'value'],
            'mixedType' => ['string' => 'other-value'],
            'assignCollection' => [['string' => 'Hello World'], ['float' => 123.456]],
            'doubleTypeCollection' => [['id' => 'some-uuid-1'], ['id' => 'some-uuid-2']],
            'randomArrayProperty' => [['id' => 'some-uuid-1'], ['id' => 'some-uuid-2']],
        ];

        $struct = (new AssignTestStruct([]))->assignRecursive($data);

        static::assertSame($data['id'], $struct->getId());
        static::assertSame($data['id'], $struct->getVars()['_uniqueIdentifier']);
        static::assertSame($data['int'] + 1, $struct->getInt()); // "+ 1", because setter method *is* called
        static::assertSame($data['float'], $struct->getFloat());
        static::assertSame($data['string'], $struct->getString());
        static::assertSame($data['bool'], $struct->getBool());
        static::assertSame($data['array'], $struct->getArray());
        static::assertInstanceOf(\stdClass::class, $struct->getStdClass());
        static::assertNull($struct->getStruct());
        static::assertInstanceOf(AssignTestStruct::class, $struct->getAssignTestStruct());
        static::assertSame('value', $struct->getAssignTestStruct()->getString());
        static::assertInstanceOf(AssignTestStruct::class, $struct->getMixedType());
        static::assertSame('other-value', $struct->getMixedType()->getString());
        static::assertNull($struct->getCollection());
        static::assertInstanceOf(AssignTestCollection::class, $struct->getAssignCollection());
        static::assertCount(2, $struct->getAssignCollection());
        static::assertSame('Hello World', $struct->getAssignCollection()->first()?->getString());
        static::assertSame(123.456, $struct->getAssignCollection()->last()?->getFloat());
        static::assertInstanceOf(AssignTestCollection::class, $struct->getDoubleTypeCollection());
        static::assertCount(2, $struct->getDoubleTypeCollection());
        static::assertSame('some-uuid-1', $struct->getDoubleTypeCollection()->first()?->getId());
        static::assertSame('some-uuid-2', $struct->getDoubleTypeCollection()->last()?->getId());
    }

    public function testMixedType(): void
    {
        $structString = (new AssignTestStruct([]))->assignRecursive(['mixedType' => 'string']);
        $structStdClass = (new AssignTestStruct([]))->assignRecursive(['mixedType' => new \stdClass()]);
        $structStruct = (new AssignTestStruct([]))->assignRecursive(['mixedType' => ['id' => 'some-uuid']]);

        static::assertSame('string', $structString->getMixedType());
        static::assertInstanceOf(\stdClass::class, $structStdClass->getMixedType());
        static::assertInstanceOf(AssignTestStruct::class, $structStruct->getMixedType());
        static::assertSame('some-uuid', $structStruct->getMixedType()->getId());
    }

    public function testAssignObject(): void
    {
        $class = new \stdClass();
        $class->test = 'value';

        $structString = (new AssignTestStruct([]))->assignRecursive(['stdClass' => $class]);

        static::assertInstanceOf(\stdClass::class, $structString->getStdClass());
        static::assertSame('value', $structString->getStdClass()->test);
    }

    public function testSetterCalled(): void
    {
        $structString = (new AssignTestStruct([]))->assignRecursive(['int' => 1]);

        // Setter will increase input by 1
        static::assertSame(2, $structString->getInt());
    }

    public function testAssignValueWithoutSetter(): void
    {
        $structString = (new AssignTestStruct([]))->assignRecursive(['bool' => true]);

        // Bool has no setter method defined
        static::assertTrue($structString->getBool());
    }

    public function testUnionType(): void
    {
        $structAssignByArray = (new AssignTestStruct([]))->assignRecursive(['doubleTypeCollection' => [['id' => Uuid::randomHex()]]]);
        $structAssign = (new AssignTestStruct([]))->assignRecursive(['doubleTypeCollection' => new AssignTestCollection()]);
        $structEntity = (new AssignTestStruct([]))->assignRecursive(['doubleTypeCollection' => new EntityCollection()]);
        $structNull = (new AssignTestStruct([]))->assignRecursive(['doubleTypeCollection' => null]);

        static::assertInstanceOf(AssignTestCollection::class, $structAssignByArray->getDoubleTypeCollection());
        static::assertInstanceOf(AssignTestCollection::class, $structAssign->getDoubleTypeCollection());
        static::assertInstanceOf(EntityCollection::class, $structEntity->getDoubleTypeCollection());
        static::assertNull($structNull->getDoubleTypeCollection());
    }

    public function testSetNoTypedValue(): void
    {
        $structScalar = (new AssignTestStruct([]))->assignRecursive(['noType' => 'some-value']);
        $structObject = (new AssignTestStruct([]))->assignRecursive(['noType' => new \stdClass()]);

        static::assertSame('some-value', $structScalar->getNoType());
        static::assertInstanceOf(\stdClass::class, $structObject->getNoType());
    }

    public function testAssignDifferentCollectionTypes(): void
    {
        $data = [
            ['id' => 'first-id'],
            (new AssignTestStruct([]))->assignRecursive(['id' => 'second-id']),
            new \stdClass(),
            null,
            [],
            'some-value',
        ];

        $collection = (new AssignTestStruct([]))->assignRecursive(['assignCollection' => $data])->getAssignCollection();

        static::assertNotNull($collection);
        static::assertCount(3, $collection);

        $array = $collection->get(0);
        $struct = $collection->get(1);
        $empty = $collection->get(2);

        static::assertInstanceOf(AssignTestStruct::class, $array);
        static::assertInstanceOf(AssignTestStruct::class, $struct);
        static::assertInstanceOf(AssignTestStruct::class, $empty);

        static::assertSame('first-id', $array->getId());
        static::assertSame('second-id', $struct->getId());
        static::assertArrayNotHasKey('id', $empty->getVars());
        static::assertArrayNotHasKey('_uniqueIdentifier', $empty->getVars());
    }

    #[DisabledFeatures(['v6.9.0.0'])]
    public function testAssignWithWrongTypeDeprecated(): void
    {
        $struct = (new AssignTestStruct([]))->assignRecursive(['int' => 'im-a-string']);

        static::assertNull($struct->getInt());
    }

    public function testAssignWithWrongType(): void
    {
        Feature::registerFeature('v6.9.0.0', ['default' => true]); // @deprecated tag:v6.8.0 - Remove feature registration

        $this->expectExceptionObject(StructException::assignTypeError(new \TypeError('Cannot assign string to property Shopware\Tests\Unit\Core\Framework\Struct\Fixture\AssignTestStruct::$int of type ?int')));
        (new AssignTestStruct([]))->assignRecursive(['int' => 'im-a-string']);
    }

    public function testIntersectionType(): void
    {
        $class = (new class extends Struct implements \JsonSerializable, \Countable {
            /**
             * @var array<mixed>
             */
            protected array $property;

            public function count(): int
            {
                return \count($this->property);
            }

            public function jsonSerialize(): array
            {
                return $this->property;
            }
        });

        $structWithInstance = (new AssignTestStruct([]))->assignRecursive(['intersectionType' => new $class()]);

        static::assertInstanceOf($class::class, $structWithInstance->getIntersectionType());
    }

    public function testSetEmptyValue(): void
    {
        $struct = new AssignTestStruct([]);
        $struct->setArray(['some' => 'value']);
        $struct->setString('some string');

        static::assertSame(['some' => 'value'], $struct->getArray());
        static::assertSame('some string', $struct->getString());

        $updatedStruct = $struct->assignRecursive(['array' => [], 'string' => null]);

        static::assertSame([], $updatedStruct->getArray());
        static::assertNull($updatedStruct->getString());
    }

    public function testSetEmptyObject(): void
    {
        $struct = (new AssignTestStruct([]))->assignRecursive(['assignTestStruct' => []]);

        static::assertInstanceOf(AssignTestStruct::class, $struct->getAssignTestStruct());
        static::assertCount(0, array_filter($struct->getAssignTestStruct()->getVars()));
    }

    public function testRandomArrayProperty(): void
    {
        $values = (new AssignTestStruct([]))->assignRecursive([
            'randomStringProperty' => 'some-value',
            'randomArrayProperty' => ['some' => 'value'],
        ])->getVars();

        static::assertArrayHasKey('randomStringProperty', $values);
        static::assertArrayHasKey('randomArrayProperty', $values);

        static::assertSame('some-value', $values['randomStringProperty']);
        static::assertSame(['some' => 'value'], $values['randomArrayProperty']);
    }

    public function testInconsistentNullableSetter(): void
    {
        $struct = new AssignTestStruct([]);
        $struct->setStdClass(new \stdClass());

        static::assertInstanceOf(\stdClass::class, $struct->getStdClass());

        $struct->assignRecursive(['stdClass' => null]);

        static::assertNull($struct->getStdClass());
    }

    #[DisabledFeatures(['v6.9.0.0'])]
    public function testAssignWithDifferentTypeDeprecated(): void
    {
        $struct = (new AssignTestStruct([]))->assignRecursive(['stdClass' => new AssignTestStruct([])]);

        static::assertNull($struct->getStdClass());
    }

    public function testAssignWithDifferentType(): void
    {
        Feature::registerFeature('v6.9.0.0', ['default' => true]); // @deprecated tag:v6.8.0 - Remove feature registration

        $this->expectExceptionObject(StructException::assignTypeError(new \TypeError('Cannot assign Shopware\Tests\Unit\Core\Framework\Struct\Fixture\AssignTestStruct to property Shopware\Tests\Unit\Core\Framework\Struct\Fixture\AssignTestStruct::$stdClass of type ?stdClass')));
        (new AssignTestStruct([]))->assignRecursive(['stdClass' => new AssignTestStruct([])]);
    }

    #[DisabledFeatures(['v6.9.0.0'])]
    public function testAssignNotNullablePropertyDeprecated(): void
    {
        $struct = (new AssignTestStruct([]))->assignRecursive(['notNullableString' => 'some-string']);

        static::assertSame('some-string', $struct->getNotNullableString());

        $struct->assignRecursive(['notNullableString' => null]);

        static::assertSame('some-string', $struct->getNotNullableString());
    }

    public function testAssignNotNullableProperty(): void
    {
        Feature::registerFeature('v6.9.0.0', ['default' => true]); // @deprecated tag:v6.8.0 - Remove feature registration

        $struct = (new AssignTestStruct([]))->assignRecursive(['notNullableString' => 'some-string']);

        static::assertSame('some-string', $struct->getNotNullableString());

        $this->expectExceptionObject(StructException::assignTypeError(new \TypeError('Cannot assign null to property Shopware\Tests\Unit\Core\Framework\Struct\Fixture\AssignTestStruct::$notNullableString of type string')));
        $struct->assignRecursive(['notNullableString' => null]);
    }
}
