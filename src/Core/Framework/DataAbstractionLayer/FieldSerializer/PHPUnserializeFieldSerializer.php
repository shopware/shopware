<?php
declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer;

use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 *
 * Objects implementing HydrationCopyInterface can share weakly cached pristine templates.
 * Every decode returns an independent copy; other values are deserialized normally.
 * Templates are retained only by unmodified copies, and the index is cleared on kernel reset.
 */
#[Package('framework')]
class PHPUnserializeFieldSerializer extends AbstractFieldSerializer implements ResetInterface
{
    /**
     * @var array<string, array{value: \WeakReference<HydrationCopyInterface>, bytes: int}>
     */
    private array $memoized = [];

    /**
     * @var \WeakMap<HydrationCopyInterface, HydrationCopyInterface>
     */
    private \WeakMap $sources;

    /**
     * @var \Closure(HydrationCopyInterface): void
     */
    private \Closure $releaseHydrationSource;

    /**
     * @internal
     */
    public function __construct()
    {
        $this->reset();
    }

    public function encode(Field $field, EntityExistence $existence, KeyValuePair $data, WriteParameterBag $parameters): \Generator
    {
        throw DataAbstractionLayerException::serializedFieldRequiresIndexer();
    }

    public function decode(Field $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (!\is_string($value)) {
            return $this->unserialize($value);
        }

        // Every live template has at least one wrapper. Sweep only when stale entries must exist.
        if (\count($this->memoized) > \count($this->sources)) {
            foreach ($this->memoized as $memoKey => $memoEntry) {
                if ($memoEntry['value']->get() === null) {
                    unset($this->memoized[$memoKey]);
                }
            }
        }

        $bytes = \strlen($value);
        $key = Hasher::hash($value);

        $entry = $this->memoized[$key] ?? null;
        if ($entry !== null && $entry['bytes'] === $bytes) {
            $source = $entry['value']->get();
            if ($source !== null) {
                return $this->copyForHydration($source) ?? $this->unserialize($value);
            }
        }

        $decoded = $this->unserialize($value);
        if (!$decoded instanceof HydrationCopyInterface) {
            return $decoded;
        }

        $copy = $this->copyForHydration($decoded);
        if ($copy === null) {
            return $decoded;
        }

        // A hash collision with a different length is treated as a miss and replaced
        unset($this->memoized[$key]);

        $this->memoized[$key] = ['value' => \WeakReference::create($decoded), 'bytes' => $bytes];

        return $copy;
    }

    public function reset(): void
    {
        $this->memoized = [];
        $sources = $this->sources = new \WeakMap();
        $this->releaseHydrationSource = static function (HydrationCopyInterface $container) use ($sources): void {
            unset($sources[$container]);
        };
    }

    private function copyForHydration(HydrationCopyInterface $source): ?HydrationCopyInterface
    {
        $copy = $source->copyForHydration($this->releaseHydrationSource);
        if ($copy !== null) {
            $this->sources[$copy] = $source;
        }

        return $copy;
    }

    private function unserialize(mixed $value): mixed
    {
        /** @phpstan-ignore shopware.unserializeUsage */
        return \unserialize($value);
    }
}
