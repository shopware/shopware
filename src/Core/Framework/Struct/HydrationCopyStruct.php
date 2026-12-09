<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Struct;

use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCopyInterface;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\VarExporter\Hydrator;

/**
 * @internal
 *
 * Opt-in for structs with scalar and copy-on-write array state.
 * Arrays must not contain mutable objects, except for the standard Struct extensions.
 * Additional mutators must release the hydration source before changing state.
 * Descendants inherit this contract and can override copyForHydration() to decline copying.
 */
#[Package('framework')]
abstract class HydrationCopyStruct extends Struct implements HydrationCopyInterface
{
    /**
     * @var \Closure(HydrationCopyInterface): void|null
     */
    private ?\Closure $releaseHydrationSource = null;

    public function __clone()
    {
        $this->releaseHydrationSource = null;
        parent::__clone();
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $properties = (array) $this;
        unset($properties["\0" . self::class . "\0releaseHydrationSource"]);

        return $properties;
    }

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

    protected function releaseHydrationSource(): void
    {
        $release = $this->releaseHydrationSource;
        $this->releaseHydrationSource = null;
        $release?->__invoke($this);
    }
}
