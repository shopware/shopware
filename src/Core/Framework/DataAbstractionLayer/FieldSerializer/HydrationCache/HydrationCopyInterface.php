<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Opts a deserialized object into reuse as a pristine hydration template.
 * Each decode receives an independent mutable object while safely sharing its underlying data.
 */
#[Package('framework')]
interface HydrationCopyInterface
{
    /**
     * Return an independent mutable copy, preserving its concrete type and visible state.
     * Shared data must be immutable or use copy-on-write, and the source must remain unchanged.
     * Objects and explicit references inside shared arrays remain shared and need separate handling.
     *
     * The serializer supplies a callback bound to the cache entry, keeping its template alive.
     * Invoke the callback with the copy before mutation, then discard the callback.
     * Discarding the last owning callback releases the entry and template.
     * Exclude the callback from serialization; clones must release only their own ownership.
     * A normal deep clone can discard its callback without invoking the original copy's callback.
     * Return null if this instance cannot safely fulfill the contract.
     *
     * @param \Closure(self): void $releaseHydrationSource
     */
    public function copyForHydration(\Closure $releaseHydrationSource): ?self;
}
