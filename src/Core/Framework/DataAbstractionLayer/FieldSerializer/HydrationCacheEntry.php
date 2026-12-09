<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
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

    private function release(HydrationCopyInterface $copy): void
    {
        // The bound callback keeps this entry alive until the container discards it.
    }
}
