<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Opts a deserialized object into reuse as a pristine hydration template.
 *
 * PHPUnserializeFieldSerializer may decode identical payloads for several entities.
 * Returning the same mutable object would let a change to one entity affect its
 * siblings. Implementations return independent objects instead, sharing only
 * immutable data or PHP arrays whose mutations are isolated by copy-on-write.
 * Objects stored inside shared arrays remain shared objects and need separate handling.
 * Explicit references inside arrays retain their shared referents as well.
 *
 * Each copy owns a callback bound to its cache entry, keeping the pristine template
 * alive without a strong reference from the serializer. Discarding the last callback
 * frees the entry and template; implementations must not retain it after releasing ownership.
 */
#[Package('framework')]
interface HydrationCopyInterface
{
    /**
     * Return an independent mutable copy, preserving its concrete type and visible state.
     * Shared data must be immutable or use copy-on-write, and the source must remain unchanged.
     * Invoke the callback with the copy before mutation, then discard the callback.
     * Exclude the callback from serialization; clones must release only their own ownership.
     * A normal deep clone can discard its callback without invoking the original copy's callback.
     * Return null if this instance cannot safely fulfill the contract.
     *
     * @param \Closure(self): void $releaseHydrationSource
     */
    public function copyForHydration(\Closure $releaseHydrationSource): ?self;
}
