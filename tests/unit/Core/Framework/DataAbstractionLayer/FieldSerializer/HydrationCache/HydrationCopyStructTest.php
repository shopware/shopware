<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCacheEntry;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCopyStruct;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Test\Assert\Serialization;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HydrationCopyStruct::class)]
class HydrationCopyStructTest extends TestCase
{
    public function testHydrationCopiesBypassCloneHooksWhileNormalClonesStillCallThem(): void
    {
        CloneAwareStruct::$clones = 0;
        $memoized = [];
        $entry = new HydrationCacheEntry(new CloneAwareStruct([], 'private value'), 100, $memoized, 'family');

        $copy = $entry->copy();

        static::assertInstanceOf(CloneAwareStruct::class, $copy);
        static::assertSame(0, CloneAwareStruct::$clones);
        static::assertSame('private value', $copy->getMarker());

        $clone = clone $copy;

        static::assertSame(1, CloneAwareStruct::$clones);
        static::assertNotSame($copy, $clone);
    }

    public function testCopiesPreservePrivateAndReadonlyStateWithoutCallingTheConstructor(): void
    {
        $source = new CopyableStruct(['nested' => ['amount' => 10]], 'private value');
        $source->addExtension('plugin', new ArrayStruct(['amount' => 10]));

        $memoized = [];
        $entry = new HydrationCacheEntry($source, 100, $memoized, 'family');
        $copy = $entry->copy();

        static::assertInstanceOf(CopyableStruct::class, $copy);
        static::assertNotSame($source, $copy);
        static::assertSame('private value', $copy->getMarker());
        static::assertSame(serialize($source), serialize($copy));

        $copy->values['nested']['amount'] = 20;
        static::assertSame(10, $source->values['nested']['amount']);
        $extension = $copy->getExtension('plugin');
        static::assertInstanceOf(ArrayStruct::class, $extension);
        $extension->set('amount', 20);
        static::assertNotSame($source->getExtension('plugin'), $extension);
        static::assertEquals(new ArrayStruct(['amount' => 10]), $source->getExtension('plugin'));
    }

    /**
     * @param \Closure(CopyableStruct): void $assign
     */
    #[DataProvider('provideAssignments')]
    public function testAssignmentsReleaseOnlyTheirOwnSource(\Closure $assign): void
    {
        $memoized = [];
        $source = new CopyableStruct([], 'source');
        $reference = \WeakReference::create($source);
        $entry = new HydrationCacheEntry($source, 100, $memoized, 'family');
        $first = $entry->copy();
        $second = $entry->copy();
        static::assertInstanceOf(CopyableStruct::class, $first);
        static::assertInstanceOf(CopyableStruct::class, $second);
        unset($source, $entry);

        $assign($first);
        $assign($first);
        static::assertNotNull($reference->get());
        static::assertArrayHasKey('family', $memoized);
        $assign($second);
        static::assertNull($reference->get());
        static::assertCount(0, $memoized);
    }

    /**
     * @return iterable<string, array{\Closure(CopyableStruct): void}>
     */
    public static function provideAssignments(): iterable
    {
        yield 'shallow assignment' => [static function (CopyableStruct $copy): void {
            $copy->assign([]);
        }];
        yield 'recursive assignment' => [static function (CopyableStruct $copy): void {
            $copy->assignRecursive([]);
        }];
    }

    public function testClonesAndSerializationDoNotRetainTheEntryOrReleaseTheOriginal(): void
    {
        $memoized = [];
        $source = new CopyableStruct([], 'private value');
        $source->addExtension('plugin', new ArrayStruct(['amount' => 10]));
        $entry = new HydrationCacheEntry($source, 100, $memoized, 'family');
        $reference = \WeakReference::create($entry);
        $copy = $entry->copy();
        static::assertInstanceOf(CopyableStruct::class, $copy);
        unset($entry);

        $clone = clone $copy;
        $restored = Serialization::assertUnserializedInstanceOf(CopyableStruct::class, serialize($copy));
        static::assertSame('private value', $restored->getMarker());
        static::assertSame(json_encode($source, \JSON_THROW_ON_ERROR), json_encode($copy, \JSON_THROW_ON_ERROR));
        static::assertNotSame($copy->getExtension('plugin'), $clone->getExtension('plugin'));
        $clone->assign([]);
        $restored->assign([]);
        static::assertNotNull($reference->get());
        $copy->assign([]);
        static::assertNull($reference->get());
        static::assertCount(0, $memoized);
        static::assertSame('private value', $clone->getMarker());
    }

    public function testDescendantsInheritCopyingAndPreservePrivateStateFromEveryLevel(): void
    {
        $source = new DescendantStruct([], 'private value');
        $source->setDescendantMarker('changed value');
        $memoized = [];
        $entry = new HydrationCacheEntry($source, 100, $memoized, 'family');
        $copy = $entry->copy();
        static::assertInstanceOf(DescendantStruct::class, $copy);
        static::assertNotSame($source, $copy);
        static::assertSame('private value', $copy->getMarker());
        static::assertSame('changed value', $copy->getDescendantMarker());
        static::assertSame(serialize($source), serialize($copy));

        $restored = Serialization::assertUnserializedInstanceOf(DescendantStruct::class, serialize($copy));
        static::assertSame('private value', $restored->getMarker());
        static::assertSame('changed value', $restored->getDescendantMarker());
        $copy->setDescendantMarker('copy value');
        static::assertSame('changed value', $source->getDescendantMarker());
    }

    public function testDescendantsCanExplicitlyDeclineCopying(): void
    {
        $source = new DecliningDescendantStruct([], 'private value');

        $memoized = [];
        $entry = new HydrationCacheEntry($source, 100, $memoized, 'family');
        static::assertNull($entry->copy());
    }

    public function testObjectStateDeclinesCopyingInsteadOfSharingMutableObjects(): void
    {
        $source = new ObjectStateStruct(new ArrayStruct(['amount' => 10]));

        $memoized = [];
        $entry = new HydrationCacheEntry($source, 100, $memoized, 'family');
        static::assertNull($entry->copy());
    }

    public function testCopyingAHydratedCopyDoesNotTreatItsRuntimeEntryAsUserState(): void
    {
        $memoized = [];
        $entry = new HydrationCacheEntry(new CopyableStruct([], 'private value'), 100, $memoized, 'first');
        $copy = $entry->copy();
        static::assertInstanceOf(CopyableStruct::class, $copy);
        $secondEntry = new HydrationCacheEntry($copy, 100, $memoized, 'second');
        $second = $secondEntry->copy();
        static::assertInstanceOf(CopyableStruct::class, $second);
        static::assertNotSame($copy, $second);
        static::assertSame(serialize($copy), serialize($second));
        unset($entry, $copy, $secondEntry);
        static::assertCount(2, $memoized);

        $second->assign([]);

        static::assertCount(0, $memoized);
    }
}

/**
 * @internal
 */
class CopyableStruct extends HydrationCopyStruct
{
    /**
     * @param array<string, array<string, int>> $values
     */
    public function __construct(public array $values, private readonly string $marker)
    {
    }

    public function getMarker(): string
    {
        return $this->marker;
    }
}

/**
 * @internal
 */
class DescendantStruct extends CopyableStruct
{
    private string $descendantMarker = 'descendant value';

    public function getDescendantMarker(): string
    {
        return $this->descendantMarker;
    }

    public function setDescendantMarker(string $marker): void
    {
        $this->releaseHydrationSource();
        $this->descendantMarker = $marker;
    }
}

/**
 * @internal
 */
class CloneAwareStruct extends CopyableStruct
{
    public static int $clones = 0;

    public function __clone()
    {
        ++self::$clones;
        parent::__clone();
    }
}

/**
 * @internal
 */
class DecliningDescendantStruct extends CopyableStruct
{
    public function copyForHydration(HydrationCacheEntry $entry): ?static
    {
        return null;
    }
}

/**
 * @internal
 */
class ObjectStateStruct extends HydrationCopyStruct
{
    public function __construct(public ArrayStruct $state)
    {
    }
}
