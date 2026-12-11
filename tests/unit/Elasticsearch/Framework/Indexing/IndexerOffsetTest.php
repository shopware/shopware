<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\Indexing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\Indexing\IndexerOffset;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(IndexerOffset::class)]
class IndexerOffsetTest extends TestCase
{
    public function testItConvertsDefinitionsToSerializableNamesAndCanDoAnDefinitionRoundTrip(): void
    {
        $timestamp = (new \DateTime())->getTimestamp();
        $offset = new IndexerOffset(
            ['product', 'product_manufacturer'],
            $timestamp
        );

        static::assertSame(ProductDefinition::ENTITY_NAME, $offset->getDefinition());
        static::assertTrue($offset->hasNextDefinition());
        static::assertSame($timestamp, $offset->getTimestamp());
        static::assertNull($offset->getLastId());

        $offset->selectNextDefinition();

        static::assertSame(ProductManufacturerDefinition::ENTITY_NAME, $offset->getDefinition());
        static::assertCount(0, $offset->getDefinitions());
        static::assertFalse($offset->hasNextDefinition());

        $offset->resetDefinitions();

        static::assertSame(ProductDefinition::ENTITY_NAME, $offset->getDefinition());
        static::assertSame(
            [
                ProductManufacturerDefinition::ENTITY_NAME,
            ],
            $offset->getDefinitions()
        );

        $offset->setLastId(['offset' => 42]);
        static::assertSame(['offset' => 42], $offset->getLastId());
    }

    /**
     * @param array{offset: int|string|null}|null $lastId
     */
    #[DataProvider('cursorProvider')]
    public function testSerialize(?array $lastId): void
    {
        $serialize = new Serializer(
            [
                new ObjectNormalizer(),
            ],
            [
                new JsonEncoder(null),
            ]
        );

        $before = new IndexerOffset(
            ['product', 'product_manufacturer'],
            (new \DateTime())->getTimestamp(),
            // @phpstan-ignore argument.type (v6.8.0: exercise UUID cursor serialization while retaining the public integer PHPDoc.)
            $lastId
        );
        $data = $serialize->serialize(
            $before,
            'json'
        );

        $after = $serialize->deserialize($data, IndexerOffset::class, 'json', [
            AbstractNormalizer::DEFAULT_CONSTRUCTOR_ARGUMENTS => [
                IndexerOffset::class => ['mappingDefinitions' => []],
            ],
        ]);

        static::assertEquals($before, $after);
    }

    /**
     * @return iterable<string, array{array{offset: int|string|null}|null}>
     */
    public static function cursorProvider(): iterable
    {
        yield 'initial' => [null];
        yield 'numeric' => [['offset' => 42]];
        yield 'uuid' => [['offset' => '31323334353637383930313233343536']];
    }
}
