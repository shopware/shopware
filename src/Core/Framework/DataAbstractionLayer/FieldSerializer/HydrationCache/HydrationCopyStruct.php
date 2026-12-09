<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\VarExporter\Hydrator;

/**
 * @internal
 *
 * Creates independent struct wrappers around a pristine hydration template.
 * Assigning array properties to a new wrapper shares their storage through PHP's
 * copy-on-write handling: writing to one wrapper separates the affected arrays,
 * while read-only wrappers continue sharing their underlying data.
 * Using Struct's normal deep clone here would eagerly copy those arrays instead.
 *
 * This contract requires scalar, enum or array state. PHP does not copy mutable
 * objects nested inside arrays on write, so those arrays must not contain mutable
 * objects. The standard Struct extensions are the exception: they are deep-cloned
 * for each wrapper. Other object-valued properties cause copying to be declined.
 * Explicit references to mutable values inside arrays also bypass copy-on-write
 * isolation and must not be used by implementations of this contract.
 * Nested arrays are not scanned on every copy; their contents are part of the opt-in contract.
 *
 * The callback keeps the cache entry and its pristine template alive while copies
 * use their data. Every assign()/assignRecursive() discards that ownership before
 * mutation, allowing the last modified copy to free the pristine template instead
 * of retaining both its old data and its modified data for the rest of its lifetime.
 * Custom mutators must call releaseHydrationSource() before changing state too.
 *
 * Copying bypasses constructors, setters and clone hooks, while preserving concrete
 * types and private/readonly properties. Descendants inherit this contract and can
 * override copyForHydration() to return null when their state needs different handling.
 */
#[Package('framework')]
abstract class HydrationCopyStruct extends Struct implements HydrationCopyInterface
{
    /**
     * @var \Closure(HydrationCopyInterface): void|null
     */
    private ?\Closure $releaseHydrationSource = null;

    /**
     * Normal clones retain Struct's deep-clone behavior and no longer need the
     * pristine template. Discard only the clone's callback; the original keeps its ownership.
     */
    public function __clone()
    {
        $this->releaseHydrationSource = null;
        parent::__clone();
    }

    /**
     * Keep PHP's native property names, including visibility prefixes and private
     * descendant state. Only the runtime callback is omitted; serializing a live
     * wrapper must not release its ownership or try to serialize a Closure.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $properties = (array) $this;
        unset($properties["\0" . self::class . "\0releaseHydrationSource"]);

        return $properties;
    }

    /**
     * Copy native property state rather than a subclass's custom serialized format.
     * Hydration preserves private and readonly properties without constructors or
     * the deep-clone hooks that would defeat array sharing.
     */
    public function copyForHydration(\Closure $releaseHydrationSource): ?static
    {
        $properties = self::__serialize();
        foreach ($properties as $value) {
            if (\is_object($value) && !$value instanceof \UnitEnum) {
                return null;
            }
        }

        $copy = (new \ReflectionClass($this))->newInstanceWithoutConstructor();
        Hydrator::hydrate($copy, $properties);
        foreach ($this->extensions as $name => $extension) {
            $copy->extensions[$name] = clone $extension;
        }
        $copy->releaseHydrationSource = $releaseHydrationSource;

        return $copy;
    }

    public function assign(array $options)
    {
        $this->releaseHydrationSource();

        return parent::assign($options);
    }

    public function assignRecursive(array $options): static
    {
        $this->releaseHydrationSource();

        return parent::assignRecursive($options);
    }

    /**
     * Clear ownership before invoking user code, making release idempotent even
     * when a callback re-enters a mutator on this copy.
     */
    protected function releaseHydrationSource(): void
    {
        $release = $this->releaseHydrationSource;
        $this->releaseHydrationSource = null;
        $release?->__invoke($this);
    }
}
