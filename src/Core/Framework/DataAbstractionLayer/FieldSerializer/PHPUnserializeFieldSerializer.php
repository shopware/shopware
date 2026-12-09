<?php
declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer;

use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCacheEntry;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCopyInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;

/**
 * @internal
 *
 * Avoids repeatedly unserializing identical opted-in payloads within entity reads.
 * Returns independent wrappers whose template lifetime is driven by hydrated copies.
 */
#[Package('framework')]
class PHPUnserializeFieldSerializer extends AbstractFieldSerializer
{
    /**
     * Payload hashes avoid retaining full serialized strings as keys. Weak entries
     * remove themselves when their final owning callback is discarded, avoiding
     * entry limits, periodic pruning and request-reset state.
     *
     * @var array<string, \WeakReference<HydrationCacheEntry>>
     */
    private array $memoized = [];

    public function __construct()
    {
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

        $bytes = \strlen($value);
        $key = Hasher::hash($value);

        $entry = ($this->memoized[$key] ?? null)?->get();
        if ($entry !== null && $entry->bytes === $bytes) {
            // A declined copy must fall back to a fresh value, never the mutable template.
            return $entry->copy() ?? $this->unserialize($value);
        }

        $decoded = $this->unserialize($value);
        if (!$decoded instanceof HydrationCopyInterface) {
            return $decoded;
        }

        // Keep the first decoded object pristine; independent wrappers can share its array
        // storage through copy-on-write while earlier copies still own the entry's callbacks.
        $entry = new HydrationCacheEntry($decoded, $bytes, $this->memoized, $key);

        return $entry->copy() ?? $decoded;
    }

    private function unserialize(mixed $value): mixed
    {
        /** @phpstan-ignore shopware.unserializeUsage */
        return \unserialize($value);
    }
}
