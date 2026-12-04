<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\Framework\DataAbstractionLayer\Util\AfterSort;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AfterSort::class)]
class AfterSortTest extends TestCase
{
    public function testSortingAfterIdWithoutData(): void
    {
        $collection = new AfterSortCollection();
        $collection->sortByAfter();

        static::assertCount(0, $collection->getElements());
    }

    public function testSortingWithSingleElement(): void
    {
        $entity1 = new TestEntity();
        $entity1->setId(Uuid::randomHex());
        $entity1->setName('Root #1');

        $afterSortCollection = new AfterSortCollection([$entity1]);
        $afterSortCollection->sortByAfter();
        $first = $afterSortCollection->first();
        static::assertInstanceOf(TestEntity::class, $first);
        static::assertSame($entity1->getId(), $first->getId());
    }

    public function testSortingByAfterId(): void
    {
        $entity1 = new TestEntity();
        $entity1->setId(Uuid::randomHex());
        $entity1->setName('Root #1');

        $entity2 = new TestEntity();
        $entity2->setId(Uuid::randomHex());
        $entity2->setAfterId($entity1->getId());
        $entity2->setName('Root #2');

        $entity3 = new TestEntity();
        $entity3->setId(Uuid::randomHex());
        $entity3->setAfterId($entity2->getId());
        $entity3->setName('Root #3 (invalid)');

        $entity4 = new TestEntity();
        $entity4->setId(Uuid::randomHex());
        $entity4->setAfterId($entity3->getId());
        $entity4->setName('Root #4');

        $afterSortCollection = new AfterSortCollection([$entity1, $entity2, $entity3, $entity4]);
        $afterSortCollection->sortByAfter();

        $expectedNames = [
            $entity1->getName(),
            $entity2->getName(),
            $entity3->getName(),
            $entity4->getName(),
        ];

        $actualNames = array_map(static fn (TestEntity $entity) => $entity->getName(), $afterSortCollection->getElements());

        static::assertSame($expectedNames, \array_values($actualNames));
    }

    public function testSortingInconsistentDataWithHole(): void
    {
        $entity1 = new TestEntity();
        $entity1->setId(Uuid::randomHex());
        $entity1->setName('Root #1');

        $entity2 = new TestEntity();
        $entity2->setId(Uuid::randomHex());
        $entity2->setAfterId($entity1->getId());
        $entity2->setName('Root #2');

        $entity3 = new TestEntity();
        $entity3->setId(Uuid::randomHex());
        $entity3->setAfterId(Uuid::randomHex());
        $entity3->setName('Root #3 (invalid)');

        $entity4 = new TestEntity();
        $entity4->setId(Uuid::randomHex());
        $entity4->setAfterId($entity3->getId());
        $entity4->setName('Root #4');

        $entities = new AfterSortCollection([$entity1, $entity2, $entity3, $entity4]);
        $entities->sortByAfter();

        $expectedNames = [
            $entity1->getName(),
            $entity2->getName(),
            $entity3->getName(),
            $entity4->getName(),
        ];

        $actualNames = array_map(static fn (TestEntity $entity) => $entity->getName(), $entities->getElements());

        static::assertSame($expectedNames, \array_values($actualNames));
    }

    public function testSortingInconsistentData(): void
    {
        $entity1 = new TestEntity();
        $entity1->setId(Uuid::randomHex());
        $entity1->setName('Root #1');

        $entity2 = new TestEntity();
        $entity2->setId(Uuid::randomHex());
        $entity2->setAfterId($entity1->getId());
        $entity2->setName('Root #2');

        $entity3 = new TestEntity();
        $entity3->setId(Uuid::randomHex());
        $entity3->setAfterId(Uuid::randomHex());
        $entity3->setName('Root #3 (invalid)');

        $entity4 = new TestEntity();
        $entity4->setId(Uuid::randomHex());
        $entity4->setAfterId($entity2->getId());
        $entity4->setName('Root #4');

        $entities = new AfterSortCollection([$entity1, $entity4, $entity2, $entity3]);
        $entities->sortByAfter();

        $expectedNames = [
            $entity1->getName(),
            $entity2->getName(),
            $entity4->getName(),
            $entity3->getName(),
        ];

        $actualNames = array_map(static fn (TestEntity $entity) => $entity->getName(), $entities->getElements());

        static::assertSame($expectedNames, \array_values($actualNames));
    }

    public function testSortingByAfterIdWithMultipleNullValues(): void
    {
        $root0 = new TestEntity();
        $root0->setId(Uuid::randomHex());
        $root0->setName('Root #0');

        $root1 = new TestEntity();
        $root1->setId(Uuid::randomHex());
        $root1->setName('Root #1');

        $root2 = new TestEntity();
        $root2->setId(Uuid::randomHex());
        $root2->setName('Root #2');
        $root2->setAfterId($root1->getId());

        $root3 = new TestEntity();
        $root3->setId(Uuid::randomHex());
        $root3->setName('Root #3');
        $root3->setAfterId($root2->getId());

        $root4 = new TestEntity();
        $root4->setId(Uuid::randomHex());
        $root4->setName('Root #4');
        $root4->setAfterId($root3->getId());

        $root5 = new TestEntity();
        $root5->setId(Uuid::randomHex());
        $root5->setName('Root #5');

        // The order of the elements is deliberately wrong
        $afterSortCollection = new AfterSortCollection([$root0, $root1, $root3, $root2, $root4, $root5]);

        $afterSortCollection->sortByAfter();

        $expectedNames = array_values($afterSortCollection->map(static fn (TestEntity $entity) => $entity->getName()));
        sort($expectedNames);

        $actualNames = array_values(array_map(static fn (TestEntity $entity) => $entity->getName(), $afterSortCollection->getElements()));

        static::assertSame($expectedNames, $actualNames);
    }

    #[DataProvider('provideWideLists')]
    public function testWideListsDoNotRepeatedlyReadPredecessors(bool $linked): void
    {
        $elements = [];
        for ($i = 0; $i < 200; ++$i) {
            $entity = new CountingAfterSortEntity();
            $entity->setId('category-' . $i);
            if ($linked && $i > 0) {
                $entity->setAfterId('category-' . ($i - 1));
            }
            $elements[$entity->getId()] = $entity;
        }

        $sorted = AfterSort::sort(array_reverse($elements, true));

        static::assertSame($linked ? $elements : array_reverse($elements, true), $sorted);
        static::assertLessThanOrEqual(2 * \count($elements), array_sum(array_map(static fn (CountingAfterSortEntity $entity) => $entity->predecessorReads, $elements)));
    }

    public static function provideWideLists(): \Generator
    {
        yield 'reversed sibling chain' => [true];
        yield 'unlinked siblings' => [false];
    }

    /**
     * @param array<array-key, array{string, ?string}> $links
     * @param list<array-key> $expectedIds
     */
    #[DataProvider('provideLinkedLists')]
    public function testPreservesOrderingForIncompleteAndAmbiguousChains(array $links, array $expectedIds): void
    {
        $elements = [];
        foreach ($links as $key => [$id, $afterId]) {
            $entity = new TestEntity();
            $entity->setId($id);
            if ($afterId !== null) {
                $entity->setAfterId($afterId);
            }
            $elements[$key] = $entity;
        }

        static::assertSame($expectedIds, array_keys(AfterSort::sort($elements)));
    }

    public static function provideLinkedLists(): \Generator
    {
        yield 'duplicate successors follow input order and fallback to the first remaining item' => [
            [['root', null], ['left', 'root'], ['tail', 'right'], ['right', 'root']],
            ['root', 'left', 'tail', 'right'],
        ];
        yield 'cycles terminate after consuming every item' => [
            [['b', 'a'], ['a', 'b'], ['c', 'a']],
            ['b', 'a', 'c'],
        ];
        yield 'missing predecessor starts a new chain in input order' => [
            [['tail', 'orphan'], ['root', null], ['orphan', 'missing']],
            ['root', 'tail', 'orphan'],
        ];
        yield 'null roots retain input order while their linked children are followed' => [
            [['second', null], ['child', 'first'], ['first', null]],
            ['second', 'first', 'child'],
        ];
        yield 'self references retain the remaining input order' => [
            [['root', null], ['self', 'self'], ['child', 'self']],
            ['root', 'self', 'child'],
        ];
        yield 'empty and numeric-looking string ids keep strict predecessor matching' => [
            [['01', '1'], ['', null], ['1', '0'], ['0', '']],
            ['', 0, 1, '01'],
        ];
        yield 'input array keys do not determine the returned category keys' => [
            ['last' => ['child', 'root'], 10 => ['root', null]],
            ['root', 'child'],
        ];
    }

    public function testDuplicateIdsKeepTheLastConsumedEntity(): void
    {
        $first = new TestEntity();
        $first->setId('duplicate');
        $second = new TestEntity();
        $second->setId('duplicate');
        $second->setAfterId('duplicate');

        static::assertSame(['duplicate' => $second], AfterSort::sort([$first, $second]));
    }

    public function testSupportsCategoryPredecessorProperty(): void
    {
        $root = new CategoryEntity();
        $root->setId('root');
        $child = new CategoryEntity();
        $child->setId('child');
        $child->setAfterCategoryId('root');

        static::assertSame(['root' => $root, 'child' => $child], AfterSort::sort([$child, $root], 'afterCategoryId'));
    }

    public function testSupportsNumericIdentifiersAndPredecessors(): void
    {
        $root = new MixedIdentifierSortStruct(1, null);
        $child = new MixedIdentifierSortStruct(2, 1);

        static::assertSame([1 => $root, 2 => $child], AfterSort::sort([$child, $root]));
    }

    public function testNumericPredecessorsDoNotMatchStringIdentifiers(): void
    {
        $root = new MixedIdentifierSortStruct('1', null);
        $numericPredecessor = new MixedIdentifierSortStruct('2', 1);
        $stringPredecessor = new MixedIdentifierSortStruct('3', '1');

        static::assertSame([1 => $root, 3 => $stringPredecessor, 2 => $numericPredecessor], AfterSort::sort([$root, $numericPredecessor, $stringPredecessor]));
    }

    public function testRetainsFallbackForStructsWithoutAnIdentifier(): void
    {
        $withoutId = new class extends Struct {
            public ?string $afterId = null;
        };
        $entity = new TestEntity();
        $entity->setId('entity');

        static::assertSame(['preserved' => $entity], AfterSort::sort(['dropped' => $withoutId, 'preserved' => $entity]));
    }
}

/**
 * @internal
 *
 * @extends EntityCollection<TestEntity>
 */
class AfterSortCollection extends EntityCollection
{
    public function sortByAfter(): self
    {
        $this->elements = AfterSort::sort($this->elements);

        return $this;
    }

    protected function getExpectedClass(): string
    {
        return TestEntity::class;
    }
}

/**
 * @internal
 */
class TestEntity extends Entity
{
    use EntityIdTrait;

    protected ?string $afterId = null;

    protected string $name;

    public function getAfterId(): ?string
    {
        return $this->afterId;
    }

    public function setAfterId(string $afterId): void
    {
        $this->afterId = $afterId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}

/**
 * @internal
 */
class CountingAfterSortEntity extends TestEntity
{
    public int $predecessorReads = 0;

    /**
     * @param string $name
     */
    public function __get($name): mixed
    {
        if ($name === 'afterId') {
            ++$this->predecessorReads;
        }

        return parent::__get($name);
    }
}

/**
 * @internal
 */
class MixedIdentifierSortStruct extends Struct
{
    public function __construct(private readonly string|int $id, public string|int|null $afterId)
    {
    }

    public function getId(): string|int
    {
        return $this->id;
    }
}
