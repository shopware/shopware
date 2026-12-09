<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Owns a pristine template for as long as hydrated copies need it.
 * Copy ownership drives template lifetime and immediate lookup cleanup.
 */
#[Package('framework')]
final class HydrationCacheEntry
{
    /**
     * Retain the lookup array by reference rather than the serializer service, so
     * copies can outlive that service without retaining it. Entries are weakly held
     * by this array, avoiding a strong reference cycle back to this entry.
     *
     * @var array<string, \WeakReference<self>>
     */
    private array $memoized;

    /**
     * @var \WeakReference<self>
     */
    private readonly \WeakReference $reference;

    /**
     * @param array<string, \WeakReference<self>> $memoized
     */
    public function __construct(
        private readonly HydrationCopyInterface $source,
        public readonly int $bytes,
        array &$memoized,
        private readonly string $key,
    ) {
        $this->memoized = &$memoized;
        $this->reference = \WeakReference::create($this);
        $this->memoized[$this->key] = $this->reference;
    }

    public function __destruct()
    {
        // An older entry must not remove a replacement stored under the same key.
        if (($this->memoized[$this->key] ?? null) === $this->reference) {
            unset($this->memoized[$this->key]);
        }
    }

    public function copy(): ?HydrationCopyInterface
    {
        // Each bound callback strongly owns this entry and its template. Discarding
        // the final callback destroys the entry without GC, pruning or request resets.
        return $this->source->copyForHydration($this->release(...));
    }

    /**
     * Intentionally empty: the bound method's Closure owns this entry. The copy
     * must discard that Closure to release ownership; invoking it alone is insufficient.
     */
    private function release(HydrationCopyInterface $copy): void
    {
    }
}
