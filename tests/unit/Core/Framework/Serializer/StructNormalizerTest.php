<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Serializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\Framework\Struct\Serializer\StructNormalizer;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StructNormalizer::class)]
class StructNormalizerTest extends TestCase
{
    private StructNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new StructNormalizer();
    }

    public function testSupportFormat(): void
    {
        static::assertTrue($this->normalizer->supportsNormalization(new TestStruct()));
        static::assertFalse($this->normalizer->supportsNormalization('string'));
        static::assertFalse($this->normalizer->supportsNormalization(1));
        static::assertFalse($this->normalizer->supportsNormalization(null));
        static::assertFalse($this->normalizer->supportsNormalization(false));
        static::assertFalse($this->normalizer->supportsNormalization(['array']));
        static::assertFalse($this->normalizer->supportsNormalization(new \stdClass()));
    }

    public function testNormalizationOfSimpleStruct(): void
    {
        $struct = new TestStruct();
        $struct->setFoo('bar');

        $expected = [
            'extensions' => [],
            'foo' => 'bar',
        ];

        static::assertSame(
            $expected,
            $this->normalizer->normalize($struct)
        );
    }

    public function testNormalizationOfCollections(): void
    {
        $struct = new TestStruct();
        $struct->setFoo('bar');

        $collection = new TestStructCollection([$struct]);

        $expected = [
            ['extensions' => [], 'foo' => 'bar'],
        ];

        static::assertSame(
            $expected,
            $this->normalizer->normalize($collection)
        );
    }

    public function testDenormalizationSupport(): void
    {
        static::assertTrue(
            $this->normalizer->supportsDenormalization([
                '_class' => TestStruct::class,
                'foo' => 'bar',
            ], 'array')
        );
        static::assertTrue(
            $this->normalizer->supportsDenormalization([
                '_class' => TestStruct::class,
                'foo' => 'bar',
            ], Struct::class)
        );
        static::assertTrue(
            $this->normalizer->supportsDenormalization([
                '_class' => AdvancedTestStruct::class,
                'foo' => 'bar',
            ], TestStruct::class)
        );
        static::assertTrue($this->normalizer->supportsDenormalization(['_class' => InterfaceTestStruct::class], TestStructInterface::class));

        static::assertFalse($this->normalizer->supportsDenormalization('string', 'array'));
        static::assertFalse($this->normalizer->supportsDenormalization(1, 'array'));
        static::assertFalse($this->normalizer->supportsDenormalization(null, 'array'));
        static::assertFalse($this->normalizer->supportsDenormalization(false, 'array'));
        static::assertFalse($this->normalizer->supportsDenormalization(['array'], 'array'));
        static::assertFalse($this->normalizer->supportsDenormalization(new \stdClass(), 'array'));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => TestStruct::class], \stdClass::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => TestStruct::class], ConstructorStruct::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => TestStruct::class], TestStructInterface::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => NonStructInterfaceImplementation::class], TestStructInterface::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => TestStructInterface::class], TestStructInterface::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => \stdClass::class], \stdClass::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => \stdClass::class], 'array'));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => \stdClass::class], Struct::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => AbstractTestStruct::class], Struct::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => AbstractTestStruct::class], AbstractTestStruct::class));
        static::assertFalse($this->normalizer->supportsDenormalization(['_class' => 123], Struct::class));
    }

    public function testDenormalizeDate(): void
    {
        $date = date_create_from_format('Y-m-d H:i:s', date('Y-m-d H:i:s'));
        static::assertInstanceOf(\DateTime::class, $date);

        static::assertEquals(
            $date,
            $this->normalizer->denormalize($date->format(\DateTime::ATOM))
        );
    }

    /**
     * @return iterable<list<mixed>>
     */
    public static function denormalizeShouldReturnNonArraysProvider(): iterable
    {
        yield 'string input is returned unchanged' => ['string'];
        yield 'integer input is returned unchanged' => [1];
        yield 'null input is returned unchanged' => [null];
        yield 'false input is returned unchanged' => [false];
        yield 'object input is returned unchanged' => [new \stdClass()];
    }

    #[DataProvider('denormalizeShouldReturnNonArraysProvider')]
    public function testDenormalizeShouldReturnNonArrays(mixed $input): void
    {
        static::assertSame($input, $this->normalizer->denormalize($input));
    }

    public function testDenormalizeShouldThrowIfNonStructGiven(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Unable to unserialize a non-struct class: stdClass'));

        $this->normalizer->denormalize(['_class' => 'stdClass']);
    }

    public function testDenormalizeWithConstructorParameters(): void
    {
        $structNormalized = [
            '_class' => ConstructorStruct::class,
            'name' => 'Peter',
        ];

        $struct = new ConstructorStruct('Peter');

        static::assertEquals($struct, $this->normalizer->denormalize($structNormalized));
    }

    public function testDenormalizeShouldThrowWithNonProvidedConstructorParameters(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Required constructor parameter missing: "$name". Please check if the property is protected and not private.'));

        $this->normalizer->denormalize(['_class' => ConstructorStruct::class]);
    }

    public function testDenormalizeShouldRecreateInstance(): void
    {
        $structNormalized = [
            '_class' => TestStruct::class,
            'foo' => 'bar',
        ];

        $struct = new TestStruct();
        $struct->setFoo('bar');

        static::assertEquals($struct, $this->normalizer->denormalize($structNormalized));
    }

    public function testDenormalizeWithSubobjects(): void
    {
        $structNormalized = [
            '_class' => AdvancedTestStruct::class,
            'foo' => 'bar',
            'subClasses' => [
                ['_class' => TestStruct::class, 'foo' => 'wusel'],
                ['_class' => TestStruct::class, 'foo' => 'gusel'],
            ],
            'meta' => [
                'keyA' => 'valueA',
                'keyB' => 'valueB',
            ],
        ];

        $subStruct = new TestStruct();
        $subStruct->setFoo('wusel');

        $subStruct2 = new TestStruct();
        $subStruct2->setFoo('gusel');

        $struct = new AdvancedTestStruct();
        $struct->setFoo('bar');
        $struct->setSubClasses([$subStruct, $subStruct2]);
        $struct->setMeta(['keyA' => 'valueA', 'keyB' => 'valueB']);

        static::assertEquals($struct, $this->normalizer->denormalize($structNormalized));
    }

    public function testDenormalizeWithNonExistingClass(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Class "ThisClass\DoesNot\Exists" does not exist'));

        $this->normalizer->denormalize(['_class' => 'ThisClass\DoesNot\Exists']);
    }

    public function testDenormalizeDoesNotInstantiateNonStructClass(): void
    {
        DestructSpyNonStruct::$destroyed = false;

        try {
            $this->normalizer->denormalize(['_class' => DestructSpyNonStruct::class]);
            static::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            static::assertSame(
                \sprintf('Unable to unserialize a non-struct class: %s', DestructSpyNonStruct::class),
                $exception->getMessage()
            );
        }

        static::assertFalse(DestructSpyNonStruct::$destroyed);
    }

    public function testDenormalizeRejectsAbstractStruct(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException(\sprintf('Unable to unserialize an abstract class: %s', AbstractTestStruct::class)));

        $this->normalizer->denormalize(['_class' => AbstractTestStruct::class]);
    }

    public function testDenormalizeRejectsTypeMismatch(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException(\sprintf(
            'Unable to unserialize class "%s" into expected type "%s".',
            TestStruct::class,
            ConstructorStruct::class
        )));

        $this->normalizer->denormalize(['_class' => TestStruct::class, 'foo' => 'bar'], ConstructorStruct::class);
    }

    public function testDenormalizeRejectsNonStringClass(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The "_class" property must be a string.'));

        $this->normalizer->denormalize(['_class' => 123]);
    }

    public function testDenormalizePassesThroughNullClassKey(): void
    {
        $data = ['nested' => ['_class' => null, 'foo' => 'bar']];

        static::assertSame($data, $this->normalizer->denormalize($data));
    }

    public function testDenormalizeAllowsMaxDepthAndRejectsExcessiveNestingDepth(): void
    {
        $atLimit = 'leaf';
        for ($i = 0; $i < 64; ++$i) {
            $atLimit = ['child' => $atLimit];
        }

        static::assertSame($atLimit, $this->normalizer->denormalize($atLimit));

        $overLimit = ['child' => $atLimit];

        $this->expectExceptionObject(new InvalidArgumentException('Maximum denormalization depth exceeded.'));

        $this->normalizer->denormalize($overLimit);
    }

    public function testSerializerIgnoresClassKeyForNonStructTargetType(): void
    {
        static::assertSame(['object' => false, 'array' => false], $this->normalizer->getSupportedTypes(null));

        $serializer = new Serializer([new StructNormalizer(), new ObjectNormalizer()], [new JsonEncoder()]);

        $result = $serializer->deserialize(
            (string) json_encode(['_class' => TestStruct::class, 'foo' => 'bar']),
            PlainDto::class,
            'json'
        );

        static::assertInstanceOf(PlainDto::class, $result);
        static::assertSame('bar', $result->foo);
    }

    public function testSerializerCreatesStructForInterfaceTargetType(): void
    {
        $serializer = new Serializer([new StructNormalizer(), new ObjectNormalizer()], [new JsonEncoder()]);

        $result = $serializer->deserialize(
            (string) json_encode(['_class' => InterfaceTestStruct::class, 'foo' => 'bar']),
            TestStructInterface::class,
            'json'
        );

        static::assertInstanceOf(InterfaceTestStruct::class, $result);
        static::assertSame('bar', $result->getFoo());
    }
}

/**
 * @internal
 */
class TestStruct extends Struct
{
    protected string $foo;

    public function getFoo(): string
    {
        return $this->foo;
    }

    public function setFoo(string $foo): void
    {
        $this->foo = $foo;
    }
}

/**
 * @internal
 *
 * @extends Collection<TestStruct>
 */
class TestStructCollection extends Collection
{
    protected function getExpectedClass(): ?string
    {
        return TestStruct::class;
    }
}

/**
 * @internal
 */
class AdvancedTestStruct extends TestStruct
{
    /**
     * @var list<TestStruct>
     */
    protected array $subClasses = [];

    /**
     * @var array<string>
     */
    protected array $meta = [];

    /**
     * @return list<TestStruct>
     */
    public function getSubClasses(): array
    {
        return $this->subClasses;
    }

    /**
     * @param list<TestStruct> $subClasses
     */
    public function setSubClasses(array $subClasses): void
    {
        $this->subClasses = $subClasses;
    }

    /**
     * @return array<string>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * @param array<string> $meta
     */
    public function setMeta(array $meta): void
    {
        $this->meta = $meta;
    }
}

/**
 * @internal
 */
class ConstructorStruct extends Struct
{
    protected string $name;

    public function __construct(string $name)
    {
        $this->name = $name;
    }
}

/**
 * @internal
 */
abstract class AbstractTestStruct extends Struct
{
}

/**
 * @internal
 */
interface TestStructInterface
{
}

/**
 * @internal
 */
class InterfaceTestStruct extends TestStruct implements TestStructInterface
{
}

/**
 * @internal
 */
class NonStructInterfaceImplementation implements TestStructInterface
{
}

/**
 * @internal
 */
class DestructSpyNonStruct
{
    public static bool $destroyed = false;

    public function __destruct()
    {
        self::$destroyed = true;
    }
}

/**
 * @internal
 */
class PlainDto
{
    public string $foo = '';
}
