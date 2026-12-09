<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCacheEntry;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCopyInterface;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HydrationCacheEntry::class)]
class HydrationCacheEntryTest extends TestCase
{
    public function testTheLastAssignmentReleasesTheTemplateAndLookupEntry(): void
    {
        $memoized = [];
        $source = new EntryCopyStub(['amount' => 10]);
        $sourceReference = \WeakReference::create($source);
        $entry = new HydrationCacheEntry($source, 100, $memoized, 'family');
        $first = $entry->copy();
        $second = $entry->copy();
        static::assertInstanceOf(EntryCopyStub::class, $first);
        static::assertInstanceOf(EntryCopyStub::class, $second);
        static::assertNotSame($first, $second);
        unset($source, $entry);

        $first->assign([]);
        static::assertSame(['amount' => 10], $second->data);
        static::assertNotNull($sourceReference->get());
        static::assertArrayHasKey('family', $memoized);
        $second->assign([]);
        static::assertNull($sourceReference->get());
        static::assertCount(0, $memoized);
    }

    public function testDiscardingTheFinalCopyRemovesItsLookupWithoutAnotherRead(): void
    {
        $memoized = [];
        $entry = new HydrationCacheEntry(new EntryCopyStub([]), 100, $memoized, 'family');
        $copy = $entry->copy();
        unset($entry);
        static::assertArrayHasKey('family', $memoized);

        unset($copy);

        static::assertCount(0, $memoized);
    }

    public function testDestroyingAnOlderEntryDoesNotRemoveItsReplacement(): void
    {
        $memoized = [];
        $older = new HydrationCacheEntry(new EntryCopyStub(['amount' => 10]), 100, $memoized, 'family');
        $replacement = new HydrationCacheEntry(new EntryCopyStub(['amount' => 20]), 200, $memoized, 'family');

        unset($older);

        static::assertSame($replacement, $memoized['family']->get());
        static::assertSame(200, $replacement->bytes);
        unset($replacement);
        static::assertCount(0, $memoized);
    }

    public function testACloneRetainsItsEntryUntilItsOwnCallbackIsDiscarded(): void
    {
        $memoized = [];
        $entry = new HydrationCacheEntry(new EntryCopyStub([]), 100, $memoized, 'family');
        $copy = $entry->copy();
        static::assertInstanceOf(EntryCopyStub::class, $copy);
        $clone = clone $copy;
        unset($entry);
        $clone->assign([]);
        static::assertArrayHasKey('family', $memoized);
        unset($copy);
        static::assertCount(0, $memoized);
    }
}

/**
 * @internal
 */
final class EntryCopyStub implements HydrationCopyInterface
{
    /**
     * @var \Closure(HydrationCopyInterface): void|null
     */
    private ?\Closure $release = null;

    /**
     * @param array<string, int> $data
     */
    public function __construct(public array $data)
    {
    }

    public function copyForHydration(\Closure $releaseHydrationSource): self
    {
        $copy = new self($this->data);
        $copy->release = $releaseHydrationSource;

        return $copy;
    }

    /**
     * @param array<string, int> $data
     */
    public function assign(array $data): void
    {
        $release = $this->release;
        $this->release = null;
        $release?->__invoke($this);
        $this->data = $data;
    }
}
