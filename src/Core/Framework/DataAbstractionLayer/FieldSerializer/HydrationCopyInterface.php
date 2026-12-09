<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Opts a serialized object into weakly cached hydration templates.
 */
#[Package('framework')]
interface HydrationCopyInterface
{
    /**
     * Return an independent mutable copy, preserving its concrete type and visible state.
     * Shared data must be immutable or use copy-on-write, and the source must remain unchanged.
     * Invoke the callback with the copy before mutation, then discard the callback.
     * Exclude the callback from serialization; clones must release only their own ownership.
     * Return null if this instance cannot safely fulfill the contract.
     *
     * @param \Closure(self): void $releaseHydrationSource
     */
    public function copyForHydration(\Closure $releaseHydrationSource): ?self;
}
