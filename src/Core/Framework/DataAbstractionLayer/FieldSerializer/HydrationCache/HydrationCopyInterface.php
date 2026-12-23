<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Opts a deserialized object into reuse as an untouched hydration template.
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
     * The copy must hold the cache entry to keep its untouched template alive.
     * Clear that reference before mutation; the last owner releases the entry and template.
     * Exclude the entry from serialization; normal deep clones must clear only their own reference.
     * Return null if this instance cannot safely fulfill the contract.
     */
    public function copyForHydration(HydrationCacheEntry $entry): ?self;
}
