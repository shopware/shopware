<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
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
    public function testFallbackSortsIntegerPredecessorsWithRootsFirst(): void
    {
        $root = new FallbackSortStruct(id: 1);
        $child = new FallbackSortStruct(id: 2, afterId: 1);
        $grandchild = new FallbackSortStruct(id: 3, afterId: 2);
        $otherRoot = new FallbackSortStruct(id: 4);

        static::assertSame(
            [1 => $root, 2 => $child, 3 => $grandchild, 4 => $otherRoot],
            AfterSort::sort([$grandchild, $root, $otherRoot, $child]),
        );
    }

    public function testFallbackRestartsBrokenChainsWithStrictPredecessorMatching(): void
    {
        $root = new FallbackSortStruct(id: 'root');
        $orphan = new FallbackSortStruct(id: '1', afterId: 99);
        $strictMismatch = new FallbackSortStruct(id: 'mismatch', afterId: 1);
        $child = new FallbackSortStruct(id: 'child', afterId: '1');

        static::assertSame(
            ['root' => $root, 1 => $orphan, 'child' => $child, 'mismatch' => $strictMismatch],
            AfterSort::sort([$orphan, $strictMismatch, $root, $child]),
        );
    }

    public function testFallbackWithoutAnIdentifierPreservesTheRemainingElements(): void
    {
        $withoutId = new class extends Struct {
            public ?string $afterId = null;
        };
        $child = new FallbackSortStruct(id: 'child', afterId: 'missing');

        static::assertSame([$child], AfterSort::sort([$withoutId, $child]));
    }

    public function testFallbackSkipsElementsWithoutAnIdentifierInTheChain(): void
    {
        $root = new FallbackSortStruct(id: 1);
        $withoutId = new class extends Struct {
            public int $afterId = 1;
        };
        $child = new FallbackSortStruct(id: 2, afterId: 1);

        static::assertSame([1 => $root, 2 => $child], AfterSort::sort([$root, $withoutId, $child]));
    }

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
class FallbackSortStruct extends Struct
{
    public function __construct(
        private readonly string|int $id,
        public readonly string|int|null $afterId = null,
    ) {
    }

    public function getId(): string|int
    {
        return $this->id;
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
