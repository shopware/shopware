<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWithJson;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader\EntityLoaderConfig;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader\EntityLoaderConfigSerializer;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\StubLoaderConfig;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntityLoaderConfigSerializer::class)]
class EntityLoaderConfigSerializerTest extends TestCase
{
    private EntityLoaderConfigSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new EntityLoaderConfigSerializer(new RootAssociationPathRule());
    }

    #[TestDox('returns entity source identifier')]
    public function testGetSourceReturnsEntityString(): void
    {
        static::assertSame('entity', EntityLoaderConfigSerializer::getSource());
    }

    #[TestDox('decodes valid config array with entity and property into EntityLoaderConfig')]
    public function testDecodeValidConfigReturnsEntityLoaderConfig(): void
    {
        $result = $this->serializer->decode([
            'entity' => 'product',
            'property' => 'productId',
        ]);

        static::assertInstanceOf(EntityLoaderConfig::class, $result);
        static::assertSame('product', $result->entity);
        static::assertSame('productId', $result->property);
        static::assertSame([], $result->associations);
    }

    #[TestDox('decodes config with associations list into EntityLoaderConfig')]
    public function testDecodeWithAssociationsReturnsEntityLoaderConfigWithAssociations(): void
    {
        $result = $this->serializer->decode([
            'entity' => 'product',
            'property' => 'productId',
            'associations' => ['manufacturer.media', 'cover'],
        ]);

        static::assertInstanceOf(EntityLoaderConfig::class, $result);
        static::assertSame(['manufacturer.media', 'cover'], $result->associations);
    }

    #[DataProvider('malformedAssociationsProvider')]
    #[TestDox('rejects $_dataName as the associations value')]
    public function testDecodeRejectsMalformedAssociations(mixed $associations, string $field, string $expectedType, string $actualType): void
    {
        $this->expectExceptionObject(
            ContentSystemException::invalidFieldValueType($field, $expectedType, $actualType)
        );

        $this->serializer->decode([
            'entity' => 'product',
            'property' => 'productId',
            'associations' => $associations,
        ]);
    }

    /**
     * @return iterable<string, array{mixed, string, string, string}>
     */
    public static function malformedAssociationsProvider(): iterable
    {
        yield 'null' => [null, 'associations', 'list of association paths', 'null'];
        yield 'a string' => ['manufacturer', 'associations', 'list of association paths', 'string'];
        yield 'a string-keyed map' => [['first' => 'manufacturer'], 'associations', 'list of association paths', 'array'];
        yield 'a list with an integer entry' => [[42], 'associations.0', 'association path', 'int'];
        yield 'a list with an empty entry' => [[''], 'associations.0', 'association path', '\'\''];
        yield 'a list with an empty segment' => [['manufacturer..media'], 'associations.0', 'association path', '\'manufacturer..media\''];
        yield 'a list with a trailing dot' => [['manufacturer.'], 'associations.0', 'association path', '\'manufacturer.\''];
        yield 'a list whose second entry is malformed' => [['manufacturer', 'cover.'], 'associations.1', 'association path', '\'cover.\''];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[TestWithJson('[{"property": "productId"}, "NULL"]', 'missing entity key')]
    #[TestWithJson('[{"entity": "", "property": "productId"}, "string"]', 'entity is empty string')]
    #[TestWithJson('[{"entity": 42, "property": "productId"}, "integer"]', 'entity is non-string type')]
    #[TestDox('throws exception when entity key is missing or invalid')]
    public function testDecodeMissingOrInvalidEntityThrowsException(array $data, string $actualType): void
    {
        $this->expectExceptionObject(
            ContentSystemException::invalidFieldValueType('entity', 'non-empty string', $actualType)
        );

        $this->serializer->decode($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[TestWithJson('[{"entity": "product"}, "NULL"]', 'missing property key')]
    #[TestWithJson('[{"entity": "product", "property": ""}, "string"]', 'property is empty string')]
    #[TestWithJson('[{"entity": "product", "property": 42}, "integer"]', 'property is non-string type')]
    #[TestDox('throws exception when property key is missing or invalid')]
    public function testDecodeMissingOrInvalidPropertyThrowsException(array $data, string $actualType): void
    {
        $this->expectExceptionObject(
            ContentSystemException::invalidFieldValueType('property', 'non-empty string', $actualType)
        );

        $this->serializer->decode($data);
    }

    #[TestDox('encodes EntityLoaderConfig without associations into array without associations key')]
    public function testEncodeWithoutAssociationsOmitsAssociationsKey(): void
    {
        $config = new EntityLoaderConfig('product', 'productId', []);

        $result = $this->serializer->encode($config);

        static::assertSame(['entity' => 'product', 'property' => 'productId'], $result);
    }

    #[TestDox('encodes EntityLoaderConfig with associations into array including associations key')]
    public function testEncodeWithAssociationsIncludesAssociationsKey(): void
    {
        $config = new EntityLoaderConfig('product', 'productId', ['manufacturer', 'cover']);

        $result = $this->serializer->encode($config);

        static::assertSame([
            'entity' => 'product',
            'property' => 'productId',
            'associations' => ['manufacturer', 'cover'],
        ], $result);
    }

    #[TestDox('throws exception when encoding a non-EntityLoaderConfig config instance')]
    public function testEncodeWithWrongConfigTypeThrowsException(): void
    {
        $this->expectExceptionObject(
            ContentSystemException::invalidFieldValueType('config', EntityLoaderConfig::class, StubLoaderConfig::class)
        );

        $this->serializer->encode(new StubLoaderConfig());
    }

    #[TestDox('decode and encode are inverse operations for a valid config')]
    public function testDecodeAndEncodeAreInverse(): void
    {
        $original = [
            'entity' => 'product',
            'property' => 'productId',
            'associations' => ['manufacturer', 'cover'],
        ];

        $config = $this->serializer->decode($original);
        $encoded = $this->serializer->encode($config);

        static::assertSame($original, $encoded);
    }

    #[TestDox('decode and encode are inverse for config without associations')]
    public function testDecodeAndEncodeAreInverseWithoutAssociations(): void
    {
        $original = [
            'entity' => 'product',
            'property' => 'productId',
        ];

        $config = $this->serializer->decode($original);
        $encoded = $this->serializer->encode($config);

        static::assertSame($original, $encoded);
    }
}
