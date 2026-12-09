<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Owns one pristine template for as long as hydrated copies still need it.
 *
 * The serializer's lookup contains only WeakReferences to entries. Each copy owns
 * a callback bound to this entry, which strongly owns the deserialized source.
 * When the final copy releases or destroys its callback, this entry is destroyed
 * and removes its lookup slot immediately. There is no strong reference cycle,
 * so cleanup does not need garbage collection, periodic pruning or request resets.
 *
 * The lookup array is retained by reference, not the serializer service itself;
 * copies may outlive that service without retaining it. Destructor cleanup checks
 * the exact WeakReference identity so an older entry cannot remove a newer entry
 * that has replaced it under the same key.
 */
#[Package('framework')]
final class HydrationCacheEntry
{
    /**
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
        if (($this->memoized[$this->key] ?? null) === $this->reference) {
            unset($this->memoized[$this->key]);
        }
    }

    public function copy(): ?HydrationCopyInterface
    {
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
