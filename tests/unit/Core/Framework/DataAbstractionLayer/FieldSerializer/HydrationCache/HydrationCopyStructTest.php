<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCopyInterface;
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
    public function testCopiesPreservePrivateAndReadonlyStateWithoutCallingTheConstructor(): void
    {
        $source = new CopyableStruct(['nested' => ['amount' => 10]], 'private value');
        $source->addExtension('plugin', new ArrayStruct(['amount' => 10]));

        $copy = $source->copyForHydration(static function (): void {});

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
    public function testAssignmentsReleaseOnlyTheirOwnSourceOnce(\Closure $assign): void
    {
        $released = new \ArrayObject();
        $source = new CopyableStruct([], 'source');
        $release = static function (HydrationCopyInterface $copy) use ($released): void {
            $released->append($copy);
        };
        $first = $source->copyForHydration($release);
        $second = $source->copyForHydration($release);
        static::assertNotNull($first);
        static::assertNotNull($second);

        $assign($first);
        $assign($first);
        static::assertSame([$first], $released->getArrayCopy());
        $assign($second);
        static::assertSame([$first, $second], $released->getArrayCopy());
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

    public function testClonesAndSerializationDiscardOnlyTheCopiesCallback(): void
    {
        $released = new \ArrayObject();
        $source = new CopyableStruct([], 'private value');
        $source->addExtension('plugin', new ArrayStruct(['amount' => 10]));
        $copy = $source->copyForHydration(static function (HydrationCopyInterface $copy) use ($released): void {
            $released->append($copy);
        });
        static::assertNotNull($copy);

        $clone = clone $copy;
        $restored = Serialization::assertUnserializedInstanceOf(CopyableStruct::class, serialize($copy));
        static::assertSame('private value', $restored->getMarker());
        static::assertSame(json_encode($source, \JSON_THROW_ON_ERROR), json_encode($copy, \JSON_THROW_ON_ERROR));
        static::assertNotSame($copy->getExtension('plugin'), $clone->getExtension('plugin'));
        $clone->assign([]);
        $restored->assign([]);
        static::assertSame([], $released->getArrayCopy());
        $copy->assign([]);
        static::assertSame([$copy], $released->getArrayCopy());
    }

    public function testDescendantsInheritCopyingAndPreservePrivateStateFromEveryLevel(): void
    {
        $source = new DescendantStruct([], 'private value');
        $source->setDescendantMarker('changed value');
        $copy = $source->copyForHydration(static function (): void {});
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

        static::assertNull($source->copyForHydration(static function (): void {}));
    }

    public function testObjectStateDeclinesCopyingInsteadOfSharingMutableObjects(): void
    {
        $source = new ObjectStateStruct(new ArrayStruct(['amount' => 10]));

        static::assertNull($source->copyForHydration(static function (): void {}));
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
class DecliningDescendantStruct extends CopyableStruct
{
    public function copyForHydration(\Closure $releaseHydrationSource): ?static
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
