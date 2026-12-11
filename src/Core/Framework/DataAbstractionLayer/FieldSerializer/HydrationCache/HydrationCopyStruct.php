<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\VarExporter\Hydrator;

/**
 * @internal
 *
 * Creates independent hydration wrappers that share array data through PHP's copy-on-write handling.
 * Owns the lifecycle hooks that release pristine templates when copies no longer need them.
 */
#[Package('framework')]
abstract class HydrationCopyStruct extends Struct implements HydrationCopyInterface
{
    /**
     * The reference keeps the cache entry and pristine template alive while
     * this copy uses shared data; the serializer's lookup itself is weak.
     *
     * @phpstan-ignore property.onlyWritten (Ownership alone keeps the template alive; its value is not read.)
     */
    private ?HydrationCacheEntry $hydrationCacheEntry = null;

    /**
     * Normal clones retain Struct's deep-clone behavior and no longer need the
     * pristine template. Clear only the clone's reference; the original keeps its ownership.
     */
    public function __clone()
    {
        $this->hydrationCacheEntry = null;
        parent::__clone();
    }

    /**
     * @internal
     *
     * Keep PHP's native property names, including visibility prefixes and private
     * descendant state. Only the runtime cache entry is omitted; serializing a live
     * wrapper must not release its ownership or serialize the template and weak lookup.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $properties = (array) $this;
        unset($properties["\0" . self::class . "\0hydrationCacheEntry"]);

        return $properties;
    }

    /**
     * @internal
     *
     * Requires scalar, enum or array state, with Struct extensions handled separately.
     * Descendants inherit this contract and can return null if their state needs different handling.
     */
    public function copyForHydration(HydrationCacheEntry $entry): ?static
    {
        // Use native property state, not a descendant's custom serialized representation.
        $properties = self::__serialize();
        // Sharing object-valued properties would share mutations; enums are immutable.
        // Nested arrays must also avoid mutable objects/references by contract, rather than a scan on every copy.
        foreach ($properties as $value) {
            if (\is_object($value) && !$value instanceof \UnitEnum) {
                return null;
            }
        }

        // Bypass constructors and deep-clone hooks, while preserving private/readonly state.
        // Property assignment shares array storage until a write separates the affected arrays.
        $copy = (new \ReflectionClass($this))->newInstanceWithoutConstructor();
        Hydrator::hydrate($copy, $properties);
        // Extensions contain mutable objects, so they need Struct's normal deep-clone behavior.
        foreach ($this->extensions as $name => $extension) {
            $copy->extensions[$name] = clone $extension;
        }
        $copy->hydrationCacheEntry = $entry;

        return $copy;
    }

    public function assign(array $options)
    {
        // Any assignment may replace shared data. Release ownership so the last copy
        // can free the pristine template instead of retaining both old and modified state.
        $this->releaseHydrationSource();

        return parent::assign($options);
    }

    public function assignRecursive(array $options): static
    {
        // Nested writes can detach shared arrays too. Release ownership before assignment
        // so the last copy does not keep the pristine template beside its modified state.
        $this->releaseHydrationSource();

        return parent::assignRecursive($options);
    }

    /**
     * @internal
     *
     * Custom mutators must call this before changing state, just like assign()/assignRecursive().
     */
    protected function releaseHydrationSource(): void
    {
        $this->hydrationCacheEntry = null;
    }
}
