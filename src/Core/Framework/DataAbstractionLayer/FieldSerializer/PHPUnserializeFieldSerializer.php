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
 *
 * The first decode creates a pristine template and returns an independent hydration
 * copy. Later decodes reuse the template while earlier copies still own callbacks
 * bound to its entry. Returning independent wrappers preserves mutation isolation;
 * sharing array storage through PHP's copy-on-write handling avoids eager deep copies.
 *
 * The lookup stores payload hashes, byte lengths and weak entries rather than full
 * serialized strings or strong template references. Entries remove themselves when
 * their last owning callback is discarded, avoiding entry limits, lazy pruning and
 * request-reset state. Values that do not opt in, or decline copying, are unserialized
 * normally. A lookup hit whose copy is declined must also return a fresh value.
 */
#[Package('framework')]
class PHPUnserializeFieldSerializer extends AbstractFieldSerializer
{
    /**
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
            return $entry->copy() ?? $this->unserialize($value);
        }

        $decoded = $this->unserialize($value);
        if (!$decoded instanceof HydrationCopyInterface) {
            return $decoded;
        }

        $entry = new HydrationCacheEntry($decoded, $bytes, $this->memoized, $key);

        return $entry->copy() ?? $decoded;
    }

    private function unserialize(mixed $value): mixed
    {
        /** @phpstan-ignore shopware.unserializeUsage */
        return \unserialize($value);
    }
}
