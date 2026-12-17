<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Struct;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Tests\Unit\Core\Framework\Struct\Fixture\TestCollection;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Collection::class)]
class CollectionTest extends TestCase
{
    public function testConstructor(): void
    {
        $elements = ['a', 'b'];
        $collection = new TestCollection($elements);

        static::assertSame($elements, $collection->getElements());
    }

    public function testConstructorKeepingKeys(): void
    {
        $elements = ['z' => 'a', 'y' => 'b'];
        $collection = new TestCollection($elements);

        static::assertSame($elements, $collection->getElements());
    }

    public function testClear(): void
    {
        $collection = new TestCollection();
        $collection->add('a');
        $collection->add('b');

        $collection->clear();
        static::assertCount(0, $collection->getElements());
    }

    public function testCount(): void
    {
        $collection = new TestCollection();
        static::assertCount(0, $collection);

        $collection->add('a');
        $collection->add('b');
        static::assertCount(2, $collection);
    }

    public function testIsEmpty(): void
    {
        $collection = new TestCollection();
        static::assertTrue($collection->isEmpty());

        $collection->add('a');
        static::assertFalse($collection->isEmpty());

        $collection->clear();
        static::assertTrue($collection->isEmpty());
    }

    public function testGetNumericKeys(): void
    {
        $collection = new TestCollection();
        static::assertSame([], $collection->getKeys());

        $collection->add('a');
        $collection->add('b');
        static::assertSame([0, 1], $collection->getKeys());
    }

    public function testHasWithNumericKey(): void
    {
        $collection = new TestCollection();
        static::assertFalse($collection->has(0));

        $collection->add('a');
        $collection->add('b');
        static::assertTrue($collection->has(0));
        static::assertTrue($collection->has(1));
    }

    public function testANullKeyIsAMissingElement(): void
    {
        $collection = new TestCollection(['element']);

        /** @phpstan-ignore argument.type (a null key was treated as '' and stays accepted) */
        static::assertFalse($collection->has(null));
        /** @phpstan-ignore argument.type (a null key was treated as '' and stays accepted) */
        static::assertNull($collection->get(null));
    }

    public function testMap(): void
    {
        $collection = new TestCollection();
        $collection->map(static function (): void {
            static::fail('map should not be called for empty collection');
        });

        $collection->add('a');
        $collection->add('b');
        $result = $collection->map(static fn ($element): string => $element . '_test');
        static::assertSame(['a_test', 'b_test'], $result);
    }

    public function testFmap(): void
    {
        /** @var TestCollection<string> $collection */
        $collection = new TestCollection();
        $collection->fmap(static function (): void {
            static::fail('fmap should not be called for empty collection');
        });

        $collection->add('a');
        $collection->add('b');
        $filtered = $collection->fmap(static fn ($element): bool|string => $element === 'a' ? false : $element . '_test');
        static::assertSame([1 => 'b_test'], $filtered);
    }

    public function testSort(): void
    {
        /** @var TestCollection<string> $collection */
        $collection = new TestCollection();

        $collection->sort(static function (): void {
            static::fail('sort should not be called for empty collection');
        });

        $collection->add('b');
        $collection->add('c');
        $collection->add('a');

        $collection->sort(static fn ($a, $b): int => strcmp($a, $b));

        static::assertSame([2 => 'a', 0 => 'b', 1 => 'c'], $collection->getElements());
    }

    /**
     * @param array<array-key, array{value: scalar|null}> $elements
     * @param list<array-key> $expectedKeys
     */
    #[DataProvider('computedSortCases')]
    public function testSortByPreservesKeysAndComputesValuesAtMostOnce(array $elements, int $flags, array $expectedKeys): void
    {
        $collection = new TestCollection($elements);
        $calls = 0;
        $collection->sortBy(static function (array $element) use (&$calls): string|int|float|bool|null {
            ++$calls;

            return $element['value'];
        }, $flags);

        static::assertSame(\count($elements), $calls);
        static::assertSame($expectedKeys, $collection->getKeys());
        foreach ($elements as $key => $element) {
            static::assertSame($element, $collection->get($key));
        }
    }

    /**
     * @return iterable<string, array{array<array-key, array{value: scalar|null}>, int, list<array-key>}>
     */
    public static function computedSortCases(): iterable
    {
        yield 'scalar natural sorting preserves stable ties and mixed keys' => [
            [7 => ['value' => 'Shoes 10'], 'z' => ['value' => 'shoes 2'], -3 => ['value' => 'SHOES 2']],
            \SORT_NATURAL | \SORT_FLAG_CASE,
            ['z', -3, 7],
        ];
        yield 'regular scalar sorting retains numeric string comparison and ties' => [
            ['z' => ['value' => '10'], 5 => ['value' => '02'], 'a' => ['value' => 2]],
            \SORT_REGULAR,
            [5, 'a', 'z'],
        ];
        yield 'string sorting compares numeric names lexically' => [
            ['z' => ['value' => '2'], 9 => ['value' => '10']],
            \SORT_STRING,
            [9, 'z'],
        ];
        yield 'null and empty strings retain their order' => [
            ['z' => ['value' => null], 9 => ['value' => ''], 'a' => ['value' => 'Alpha']],
            \SORT_REGULAR,
            ['z', 9, 'a'],
        ];
    }

    public function testSortByAcceptsEmptyAndSingleCollections(): void
    {
        $empty = new TestCollection();
        $empty->sortBy(static fn (array $element): string => $element['value']);
        static::assertSame([], $empty->getElements());

        $single = new TestCollection([9 => ['value' => 'Only']]);
        $single->sortBy(static fn (array $element): string => $element['value']);
        static::assertSame([9 => ['value' => 'Only']], $single->getElements());
    }

    public function testFilterInstance(): void
    {
        $productStruct = new ProductEntity();
        $categoryStruct = new CategoryEntity();
        $collection = new TestCollection();
        static::assertCount(0, $collection->filterInstance(ProductEntity::class));

        $collection->add('a');
        $collection->add($productStruct);
        $collection->add($categoryStruct);

        $filtered = $collection->filterInstance(Struct::class);
        static::assertSame([$productStruct, $categoryStruct], array_values($filtered->getElements()));
    }

    public function testFilter(): void
    {
        /** @var TestCollection<string> $collection */
        $collection = new TestCollection();
        $collection->filter(static function (): void {
            static::fail('filter should not be called for empty collection');
        });

        $collection->add('a');
        $collection->add('b');
        $collection->add('c');

        $filtered = $collection->filter(static fn ($element): bool => $element !== 'b');
        static::assertSame(['a', 'c'], array_values($filtered->getElements()));
    }

    public function testSlice(): void
    {
        $collection = new TestCollection();
        static::assertCount(0, $collection->slice(0)->getElements());

        $collection->add('a');
        $collection->add('b');
        $collection->add('c');

        static::assertSame(['b', 'c'], array_values($collection->slice(1)->getElements()));
        static::assertSame(['b'], array_values($collection->slice(1, 1)->getElements()));
    }

    public function testGetElements(): void
    {
        $elements = ['a', 'b'];
        $collection = new TestCollection();
        static::assertSame([], $collection->getElements());

        $collection->add('a');
        $collection->add('b');

        static::assertSame($elements, $collection->getElements());
    }

    public function testJsonSerialize(): void
    {
        $elements = ['a', 'b'];
        $collection = new TestCollection();
        static::assertSame(
            [],
            $collection->jsonSerialize()
        );

        $collection->add('a');
        $collection->add('b');

        static::assertSame(
            $elements,
            $collection->jsonSerialize()
        );
    }

    public function testFirst(): void
    {
        $collection = new TestCollection();
        static::assertNull($collection->first());

        $collection->add('a');
        $collection->add('b');

        static::assertSame('a', $collection->first());
    }

    public function testLast(): void
    {
        $collection = new TestCollection();
        static::assertNull($collection->last());

        $collection->add('a');
        $collection->add('b');

        static::assertSame('b', $collection->last());
    }

    public function testGetAt(): void
    {
        $collection = new TestCollection();
        static::assertFalse($collection->has(0));

        $collection->add('a');
        $collection->add('b');
        static::assertSame('a', $collection->getAt(0));
        static::assertSame('b', $collection->getAt(1));
    }

    public function testFirstWhereWithEmptyCollectionWillReturnNull(): void
    {
        $collection = new TestCollection();
        static::assertNull($collection->firstWhere(static fn ($element): bool => $element === 'a'));
    }

    public function testFirstWhereWithMatchingElementWillReturnFirstElement(): void
    {
        $collection = new TestCollection();
        $collection->add('a1');
        $collection->add('a2');
        $collection->add('a3');
        static::assertSame('a1', $collection->firstWhere(static fn ($element): bool => str_starts_with($element, 'a')));
    }

    public function testFromAssociative(): void
    {
        $data = [
            null,
            0,
            'some-string',
            new \stdClass(),
            ['some' => 'value'],
        ];

        $collection = (new TestCollection())->assignRecursive($data);

        static::assertCount(5, $collection);

        static::assertSame($data[0], $collection->get(0));
        static::assertSame($data[1], $collection->get(1));
        static::assertSame($data[2], $collection->get(2));
        static::assertSame($data[3], $collection->get(3));
        static::assertSame($data[4], $collection->get(4));
    }

    public function testFromAssociativeWithExpectedClass(): void
    {
        $data = [
            'some-string',
            new \stdClass(),
            ['versionId' => Uuid::randomHex()],
            ['_uniqueIdentifier' => Uuid::randomHex(), 'versionId' => Uuid::randomHex()],
        ];

        $collection = (new EntityCollection())->assignRecursive($data);

        static::assertCount(1, $collection);
        static::assertInstanceOf(Entity::class, $collection->first());
        static::assertNotNull($collection->first()->getVersionId());
    }
}
