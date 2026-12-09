<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer\CheapestPrice;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceField;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCacheEntry;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCopyInterface;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\PHPUnserializeFieldSerializer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Test\Assert\Serialization;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CheapestPriceContainer::class)]
class CheapestPriceContainerHydrationTest extends TestCase
{
    public function testFilteringOneReadDoesNotContaminateSiblingsOrLaterReads(): void
    {
        $serializer = new PHPUnserializeFieldSerializer();
        $field = new CheapestPriceField('cheapest_price', 'cheapestPrice');
        $values = [];
        for ($i = 1; $i <= 200; ++$i) {
            $id = \sprintf('%032x', $i);
            $values[$id] = ['default' => [
                'parent_id' => str_repeat('a', 32),
                'variant_id' => $id,
                'rule_id' => null,
                'is_ranged' => false,
                'purchase_unit' => 1.0,
                'reference_unit' => 1.0,
                'unit_id' => null,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => (float) $i, 'net' => $i / 1.19, 'linked' => true]],
            ]];
        }
        $payload = serialize(new CheapestPriceContainer($values));
        static::assertGreaterThan(65536, \strlen($payload));
        $first = $serializer->decode($field, $payload);
        $sibling = $serializer->decode($field, $payload);
        static::assertInstanceOf(CheapestPriceContainer::class, $first);
        static::assertInstanceOf(CheapestPriceContainer::class, $sibling);

        $filtered = $first->getValue();
        unset($filtered[\sprintf('%032x', 1)]);
        $first->assign(['value' => $filtered]);

        static::assertArrayHasKey(\sprintf('%032x', 1), $sibling->getValue());
        $later = $serializer->decode($field, $payload);
        static::assertInstanceOf(CheapestPriceContainer::class, $later);
        static::assertArrayHasKey(\sprintf('%032x', 1), $later->getValue());
    }

    /**
     * @param \Closure(CheapestPriceContainer): void $assign
     */
    #[DataProvider('provideAssignments')]
    public function testAssignmentsReleaseTheSourceOnce(\Closure $assign): void
    {
        $released = [];
        $copy = (new CheapestPriceContainer([]))->copyForHydration(static function (HydrationCopyInterface $container) use (&$released): void {
            $released[] = $container;
        });
        static::assertNotNull($copy);

        $assign($copy);

        static::assertSame([$copy], $released);
    }

    /**
     * @return iterable<string, array{\Closure(CheapestPriceContainer): void}>
     */
    public static function provideAssignments(): iterable
    {
        yield 'shallow assignment' => [static function (CheapestPriceContainer $copy): void {
            $copy->assign([]);
            $copy->assign(['value' => []]);
        }];
        yield 'recursive assignment' => [static function (CheapestPriceContainer $copy): void {
            $copy->assignRecursive([]);
            $copy->assignRecursive(['value' => []]);
        }];
    }

    public function testCopiesPreserveSerializedStateAndKeepExtensionsIndependent(): void
    {
        $source = new CheapestPriceContainer([
            'default' => ['rule_id' => 'default'],
            'variant' => ['rule' => ['rule_id' => 'rule']],
            'sales_channel_ids' => ['parent' => ['sales-channel'], 'variants' => []],
        ]);
        $source->getRuleIds();
        $source->addExtension('plugin', new ArrayStruct(['amount' => 10]));
        $sources = new \WeakMap();
        $copy = $source->copyForHydration(static function (HydrationCopyInterface $container) use ($sources): void {
            unset($sources[$container]);
        });
        static::assertNotNull($copy);
        $sources[$copy] = $source;

        static::assertSame(serialize($source), serialize($copy));
        $restored = Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, serialize($copy));
        static::assertSame($source->getValue(), $restored->getValue());
        static::assertSame($source->getDefault(), $restored->getDefault());
        static::assertSame($source->getRuleIds(), $restored->getRuleIds());
        static::assertEquals($source->jsonSerialize(), $restored->jsonSerialize());
        $restored->assign([]);

        $clone = clone $copy;
        $clone->assign([]);
        static::assertTrue(isset($sources[$copy]));
        $copy->assign([]);
        static::assertFalse(isset($sources[$copy]));
        $extension = $copy->getExtension('plugin');
        static::assertInstanceOf(ArrayStruct::class, $extension);
        $extension->set('amount', 20);
        $sourceExtension = $source->getExtension('plugin');
        static::assertInstanceOf(ArrayStruct::class, $sourceExtension);
        static::assertSame(10, $sourceExtension->get('amount'));
    }

    public function testSubclassesInheritIndependentCopiesWithTheirOwnPrivateState(): void
    {
        $serializer = new PHPUnserializeFieldSerializer();
        $field = new CheapestPriceField('cheapest_price', 'cheapestPrice');
        $payload = serialize(new ExtendedPriceContainer(['variant' => []], 'preserved'));
        $decoded = $serializer->decode($field, $payload);

        static::assertInstanceOf(ExtendedPriceContainer::class, $decoded);
        static::assertSame('preserved', $decoded->getMarker());
        static::assertSame(['variant' => []], $decoded->getValue());
        $copy = $decoded->copyForHydration(static function (): void {});
        static::assertInstanceOf(ExtendedPriceContainer::class, $copy);
        static::assertNotSame($decoded, $copy);
        static::assertSame('preserved', $copy->getMarker());
        $copy->assign(['value' => ['changed' => []]]);
        static::assertSame(['variant' => []], $decoded->getValue());
    }

    public function testACloneDoesNotKeepThePristineTemplateAlive(): void
    {
        $memoized = [];
        $values = ['variant' => ['default' => ['gross' => 10]]];
        $entry = new HydrationCacheEntry(new CheapestPriceContainer($values), 100, $memoized, 'family');
        $copy = $entry->copy();
        static::assertInstanceOf(CheapestPriceContainer::class, $copy);
        $clone = clone $copy;

        unset($entry, $copy);

        static::assertCount(0, $memoized);
        static::assertSame($values, $clone->getValue());
    }
}

/**
 * @internal
 */
class ExtendedPriceContainer extends CheapestPriceContainer
{
    /**
     * @param array<mixed> $values
     */
    public function __construct(array $values, private string $marker)
    {
        parent::__construct($values);
    }

    public function getMarker(): string
    {
        return $this->marker;
    }
}
